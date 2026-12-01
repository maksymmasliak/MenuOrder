<?php

declare(strict_types=1);

namespace Tests\Service;

use App\Repository\DiningTableRepository;
use App\Repository\DishRepository;
use App\Repository\OrderRepository;
use App\Service\OrderService;
use App\Service\OrderValidationException;
use App\Service\PlacedOrder;
use App\Service\TableUnavailableException;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseTestCase;
use Tests\Support\FrozenClock;

final class OrderServiceTest extends DatabaseTestCase
{
    private const string NOW = '2026-11-24 10:00:00';
    private const string IP_HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    // Copied from decisions.md, not from OrderService: the tests pin the agreed
    // texts, so a changed message in the service has to fail here.
    private const string MSG_ITEMS = 'Додайте від 1 до 30 різних страв';
    private const string MSG_ITEM = 'Некоректна позиція';
    private const string MSG_DISH_INVALID = 'Некоректна страва';
    private const string MSG_DISH_UNAVAILABLE = 'Страва недоступна';
    private const string MSG_QUANTITY = 'Кількість — від 1 до 20';
    private const string MSG_COMMENT = 'Коментар — до 200 символів без спецсимволів';

    private int $tableId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tableId = $this->insertDiningTable();
        $this->categoryId = $this->insertCategory();
    }

    // ---- Saving ----

    public function testPlacesOrderAndReturnsNumberAndTotal(): void
    {
        $burger = $this->dish(24500);
        $fries = $this->dish(7000);

        $placed = $this->place(['items' => [$this->item($burger, 2), $this->item($fries)]]);

        $row = $this->orderRow();
        self::assertSame($row['id'], $placed->number);
        self::assertSame(2 * 24500 + 7000, $placed->totalKopecks);
        self::assertSame($placed->totalKopecks, $row['total_kopecks']);
    }

    public function testTotalComesFromDatabaseNotFromRequest(): void
    {
        $burger = $this->dish(24500);

        $placed = $this->place([
            'items' => [['dishId' => $burger, 'quantity' => 2, 'price' => '0.01', 'priceKopecks' => 1]],
            'total' => '0.02',
        ]);

        self::assertSame(49000, $placed->totalKopecks);
        self::assertSame(49000, $this->orderRow()['total_kopecks']);
    }

    public function testSavesItemSnapshotsFromDatabase(): void
    {
        $burger = $this->dish(24500, 'Burger');
        $lemonade = $this->dish(6000, 'Lemonade');

        $this->place(['items' => [
            ['dishId' => $burger, 'quantity' => 1, 'name' => 'Free burger', 'price' => '0.01'],
            ['dishId' => $lemonade, 'quantity' => 3, 'name' => 'Free lemonade', 'price' => '0.01'],
        ]]);

        self::assertSame(
            [
                [
                    'dish_id' => $burger,
                    'name_snapshot' => 'Burger',
                    'price_snapshot_kopecks' => 24500,
                    'quantity' => 1,
                    'line_total_kopecks' => 24500,
                ],
                [
                    'dish_id' => $lemonade,
                    'name_snapshot' => 'Lemonade',
                    'price_snapshot_kopecks' => 6000,
                    'quantity' => 3,
                    'line_total_kopecks' => 18000,
                ],
            ],
            $this->itemRows(),
        );
    }

    public function testIgnoresTableIdInPayload(): void
    {
        $otherTable = $this->insertDiningTable();

        $this->place(['tableId' => $otherTable, 'items' => [$this->item($this->dish())]]);

        self::assertSame($this->tableId, $this->orderRow()['table_id']);
    }

    public function testUsesClockTimeAsCreatedAt(): void
    {
        $now = new DateTimeImmutable('2026-11-24 18:42:07', new DateTimeZone('UTC'));

        $this->service($now)->place($this->tableId, ['items' => [$this->item($this->dish())]], self::IP_HASH);

        self::assertSame('2026-11-24 18:42:07', $this->orderRow()['created_at']);
    }

    public function testStoresClientIpHashAsGiven(): void
    {
        $hash = hash('sha256', '203.0.113.7');

        $this->service()->place($this->tableId, ['items' => [$this->item($this->dish())]], $hash);

        self::assertSame($hash, $this->orderRow()['client_ip_hash']);
    }

    public function testKeepsItemsInOrderOfFirstAppearance(): void
    {
        [$a, $b, $c] = $this->dishes(3);

        $this->place(['items' => [$this->item($c), $this->item($a), $this->item($c), $this->item($b)]]);

        self::assertSame([$c, $a, $b], array_column($this->itemRows(), 'dish_id'));
    }

    // ---- Step 0: table ----

    public function testUnknownTableThrowsTableUnavailable(): void
    {
        $this->assertTableUnavailable($this->tableId + 1000, ['items' => [$this->item($this->dish())]]);
    }

    public function testInactiveTableThrowsTableUnavailable(): void
    {
        $inactiveTable = $this->insertDiningTable(isActive: false);

        $this->assertTableUnavailable($inactiveTable, ['items' => [$this->item($this->dish())]]);
    }

    public function testTableIsCheckedBeforePayload(): void
    {
        $inactiveTable = $this->insertDiningTable(isActive: false);

        // An OrderValidationException escapes assertTableUnavailable() and fails the test.
        $this->assertTableUnavailable($inactiveTable, ['items' => []]);
    }

    // ---- Step 1: items as a whole ----

    /**
     * @param array<mixed> $payload
     */
    #[DataProvider('missingEmptyOrNonListItems')]
    public function testRejectsMissingEmptyOrNonListItems(array $payload): void
    {
        $this->assertRejected(['items' => self::MSG_ITEMS], $payload);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function missingEmptyOrNonListItems(): iterable
    {
        $position = ['dishId' => 1, 'quantity' => 1];

        yield 'missing' => [[]];
        yield 'null' => [['items' => null]];
        yield 'string' => [['items' => 'burger']];
        yield 'object-like' => [['items' => ['first' => $position]]];
        yield 'list with a gap' => [['items' => [1 => $position]]];
        yield 'empty list' => [['items' => []]];
    }

    public function testRejectsMoreThan100RawItemsWithoutCheckingPositions(): void
    {
        $items = array_fill(0, 101, $this->item($this->dish()));
        $items[5] = ['dishId' => 0, 'quantity' => 0];
        $items[7] = 'broken';

        $this->assertRejected(['items' => self::MSG_ITEMS], ['items' => $items]);
    }

    public function testAccepts100RawItems(): void
    {
        $dishes = $this->dishes(5);
        $items = [];
        for ($i = 0; $i < 100; $i++) {
            $items[] = $this->item($dishes[$i % 5]);
        }

        $this->place(['items' => $items]);

        self::assertSame(array_fill(0, 5, 20), array_column($this->itemRows(), 'quantity'));
    }

    public function testRejectsMoreThan30DistinctDishes(): void
    {
        $items = array_map($this->item(...), $this->dishes(31));

        $this->assertRejected(['items' => self::MSG_ITEMS], ['items' => $items]);
    }

    public function testAccepts30DistinctDishesAfterMerging(): void
    {
        $items = array_map($this->item(...), $this->dishes(30));

        $this->place(['items' => [...$items, ...$items]]);

        self::assertSame(30, $this->countRows('order_items'));
    }

    // ---- Step 1: positions ----

    public function testRejectsPositionThatIsNotAnArray(): void
    {
        $item = $this->item($this->dish());

        $this->assertRejected(['items.1' => self::MSG_ITEM], ['items' => [$item, 5, $item]]);
    }

    /**
     * @param array<mixed> $dishIdField
     */
    #[DataProvider('invalidDishIds')]
    public function testRejectsInvalidDishId(array $dishIdField): void
    {
        $this->assertRejected(
            ['items.0.dishId' => self::MSG_DISH_INVALID],
            ['items' => [$dishIdField + ['quantity' => 1]]],
        );
    }

    /**
     * Each case is the dishId part of the position: empty means the key is absent.
     *
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidDishIds(): iterable
    {
        yield 'numeric string' => [['dishId' => '7']];
        yield 'float' => [['dishId' => 7.0]];
        yield 'zero' => [['dishId' => 0]];
        yield 'negative' => [['dishId' => -1]];
        yield 'bool' => [['dishId' => true]];
        yield 'null' => [['dishId' => null]];
        yield 'missing' => [[]];
    }

    /**
     * @param array<mixed> $quantityField
     */
    #[DataProvider('invalidQuantities')]
    public function testRejectsInvalidQuantity(array $quantityField): void
    {
        $this->assertRejected(
            ['items.0.quantity' => self::MSG_QUANTITY],
            ['items' => [['dishId' => $this->dish()] + $quantityField]],
        );
    }

    /**
     * Each case is the quantity part of the position: empty means the key is absent.
     *
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidQuantities(): iterable
    {
        yield 'zero' => [['quantity' => 0]];
        yield 'above 20' => [['quantity' => 21]];
        yield 'negative' => [['quantity' => -1]];
        yield 'numeric string' => [['quantity' => '2']];
        yield 'float' => [['quantity' => 2.0]];
        yield 'bool' => [['quantity' => true]];
        yield 'huge' => [['quantity' => PHP_INT_MAX]];
        yield 'null' => [['quantity' => null]];
        yield 'missing' => [[]];
    }

    public function testAcceptsQuantityBoundaries(): void
    {
        [$a, $b] = $this->dishes(2);

        $this->place(['items' => [$this->item($a, 1), $this->item($b, 20)]]);

        self::assertSame([1, 20], array_column($this->itemRows(), 'quantity'));
    }

    public function testReportsDishIdAndQuantityErrorsOfOnePosition(): void
    {
        // assertEquals: the order of the two keys is not part of the agreed behaviour.
        self::assertEquals(
            ['items.0.dishId' => self::MSG_DISH_INVALID, 'items.0.quantity' => self::MSG_QUANTITY],
            $this->rejectionErrors(['items' => [['dishId' => 'x', 'quantity' => 0]]]),
        );
    }

    public function testCollectsErrorsFromAllPositions(): void
    {
        [$a, $b] = $this->dishes(2);

        self::assertEquals(
            [
                'items.1' => self::MSG_ITEM,
                'items.3.dishId' => self::MSG_DISH_INVALID,
                'items.5.quantity' => self::MSG_QUANTITY,
            ],
            $this->rejectionErrors(['items' => [
                $this->item($a),
                'broken',
                $this->item($a),
                ['dishId' => 0, 'quantity' => 1],
                $this->item($b),
                ['dishId' => $b, 'quantity' => 21],
            ]]),
        );
    }

    public function testChecksQuantityPerPositionBeforeMerging(): void
    {
        $dish = $this->dish();

        $this->assertRejected(
            ['items.0.quantity' => self::MSG_QUANTITY],
            ['items' => [['dishId' => $dish, 'quantity' => -3], $this->item($dish, 10)]],
        );
    }

    // ---- Step 1: merging duplicates ----

    public function testMergesDuplicateDishIds(): void
    {
        $burger = $this->dish(24500, 'Burger');
        $lemonade = $this->dish(6000, 'Lemonade');

        $placed = $this->place(['items' => [
            $this->item($burger, 2),
            $this->item($lemonade, 1),
            $this->item($burger, 3),
        ]]);

        self::assertSame(
            [
                [
                    'dish_id' => $burger,
                    'name_snapshot' => 'Burger',
                    'price_snapshot_kopecks' => 24500,
                    'quantity' => 5,
                    'line_total_kopecks' => 122500,
                ],
                [
                    'dish_id' => $lemonade,
                    'name_snapshot' => 'Lemonade',
                    'price_snapshot_kopecks' => 6000,
                    'quantity' => 1,
                    'line_total_kopecks' => 6000,
                ],
            ],
            $this->itemRows(),
        );
        self::assertSame(128500, $placed->totalKopecks);
        self::assertSame(128500, $this->orderRow()['total_kopecks']);
    }

    public function testRejectsMergedQuantityAbove20AtFirstAppearance(): void
    {
        [$other, $target, $third] = $this->dishes(3);

        $this->assertRejected(
            ['items.1.quantity' => self::MSG_QUANTITY],
            ['items' => [
                $this->item($other),
                $this->item($target, 15),
                $this->item($third),
                $this->item($target, 6),
            ]],
        );
    }

    public function testReportsMergedQuantityAtFirstValidAppearance(): void
    {
        $dish = $this->dish();

        // Index 0 has its own error and is not merged, so 15 + 10 is reported at index 1.
        self::assertEquals(
            ['items.0.quantity' => self::MSG_QUANTITY, 'items.1.quantity' => self::MSG_QUANTITY],
            $this->rejectionErrors(['items' => [
                ['dishId' => $dish, 'quantity' => 0],
                $this->item($dish, 15),
                $this->item($dish, 10),
            ]]),
        );
    }

    public function testAcceptsMergedQuantityOf20(): void
    {
        $dish = $this->dish();

        $this->place(['items' => [$this->item($dish, 12), $this->item($dish, 8)]]);

        self::assertSame([20], array_column($this->itemRows(), 'quantity'));
    }

    // ---- Step 1: comment ----

    /**
     * @param array<mixed> $commentField
     */
    #[DataProvider('missingOrNullComments')]
    public function testMissingOrNullCommentIsStoredAsNull(array $commentField): void
    {
        $this->place($commentField + ['items' => [$this->item($this->dish())]]);

        self::assertNull($this->orderRow()['comment']);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function missingOrNullComments(): iterable
    {
        yield 'missing' => [[]];
        yield 'null' => [['comment' => null]];
    }

    #[DataProvider('nonStringComments')]
    public function testRejectsNonStringComment(mixed $comment): void
    {
        $this->assertRejected(['comment' => self::MSG_COMMENT], $this->payloadWithComment($comment));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonStringComments(): iterable
    {
        yield 'int' => [5];
        yield 'array' => [['text']];
        yield 'bool' => [true];
    }

    public function testNormalisesLineEndingsAndTrimsComment(): void
    {
        $this->place($this->payloadWithComment("  line one\r\nline two  "));

        self::assertSame("line one\nline two", $this->orderRow()['comment']);
    }

    #[DataProvider('blankComments')]
    public function testBlankCommentIsStoredAsNull(string $comment): void
    {
        $this->place($this->payloadWithComment($comment));

        self::assertNull($this->orderRow()['comment']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankComments(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'line breaks and a space' => ["\r\n\n "];
    }

    public function testAcceptsCommentOf200Characters(): void
    {
        // 200 characters, 400 bytes: a byte-based check would reject it.
        $comment = str_repeat('я', 200);

        $this->place($this->payloadWithComment("   {$comment}   "));

        self::assertSame($comment, $this->orderRow()['comment']);
    }

    public function testCountsCrlfAsOneCharacterInCommentLength(): void
    {
        // 201 characters as sent, 200 after "\r\n" becomes "\n".
        $comment = str_repeat('я', 100) . "\r\n" . str_repeat('я', 99);

        $this->place($this->payloadWithComment($comment));

        self::assertSame(str_replace("\r\n", "\n", $comment), $this->orderRow()['comment']);
    }

    public function testStoresHtmlAndQuotesInCommentUnchanged(): void
    {
        // Escaping for Telegram is the formatter's job (R9), not the service's.
        $comment = "<b>Без</b> цибулі & соусу, 'гостро'";

        $this->place($this->payloadWithComment($comment));

        self::assertSame($comment, $this->orderRow()['comment']);
    }

    public function testRejectsCommentLongerThan200Characters(): void
    {
        $this->assertRejected(
            ['comment' => self::MSG_COMMENT],
            $this->payloadWithComment(str_repeat('я', 201)),
        );
    }

    public function testAllowsNewlineAndZeroWidthJoinerInComment(): void
    {
        $comment = "Без цибулі\nДля 👨\u{200D}👩\u{200D}👧";

        $this->place($this->payloadWithComment($comment));

        self::assertSame($comment, $this->orderRow()['comment']);
    }

    #[DataProvider('forbiddenCommentCharacters')]
    public function testRejectsControlAndFormatCharactersInComment(string $character): void
    {
        $this->assertRejected(
            ['comment' => self::MSG_COMMENT],
            $this->payloadWithComment("Без {$character}цибулі"),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenCommentCharacters(): iterable
    {
        yield 'tab' => ["\t"];
        yield 'lone carriage return' => ["\r"];
        yield 'null byte' => ["\0"];
        yield 'escape' => ["\x1B"];
        yield 'delete' => ["\x7F"];
        yield 'C1 next line' => ["\u{0085}"];
        yield 'C1 control sequence introducer' => ["\u{009B}"];
        yield 'line separator' => ["\u{2028}"];
        yield 'paragraph separator' => ["\u{2029}"];
        yield 'right-to-left override' => ["\u{202E}"];
        yield 'zero-width space' => ["\u{200B}"];
        yield 'byte order mark' => ["\u{FEFF}"];
    }

    public function testRejectsControlCharacterAtCommentEdge(): void
    {
        // trim() would drop a leading tab silently; it must be rejected instead.
        $this->assertRejected(['comment' => self::MSG_COMMENT], $this->payloadWithComment("\tБез цибулі"));
    }

    public function testRejectsInvalidUtf8Comment(): void
    {
        $this->assertRejected(['comment' => self::MSG_COMMENT], $this->payloadWithComment("a\xC3("));
    }

    public function testCollectsItemsAndCommentErrorsInOneException(): void
    {
        self::assertEquals(
            ['items.0.dishId' => self::MSG_DISH_INVALID, 'comment' => self::MSG_COMMENT],
            $this->rejectionErrors([
                'items' => [['dishId' => 0, 'quantity' => 1]],
                'comment' => "a\tb",
            ]),
        );
    }

    // ---- Step 2: availability ----

    public function testRejectsArchivedDishAndSavesNothing(): void
    {
        $available = $this->dish();
        $archived = $this->insertDish($this->categoryId, isArchived: true);

        // assertRejected() also checks that `orders` and `order_items` are empty.
        $this->assertRejected(
            ['items.1.dishId' => self::MSG_DISH_UNAVAILABLE],
            ['items' => [$this->item($available), $this->item($archived)]],
        );
    }

    public function testRejectsDishInInactiveCategory(): void
    {
        $hidden = $this->insertDish($this->insertCategory(isActive: false));

        $this->assertRejected(
            ['items.0.dishId' => self::MSG_DISH_UNAVAILABLE],
            ['items' => [$this->item($hidden)]],
        );
    }

    public function testRejectsNonexistentDish(): void
    {
        $missing = $this->dish() + 1000;

        $this->assertRejected(
            ['items.0.dishId' => self::MSG_DISH_UNAVAILABLE],
            ['items' => [$this->item($missing)]],
        );
    }

    public function testRejectsHugeDishIdAsUnavailable(): void
    {
        // Far beyond INT UNSIGNED: must be a validation error, not a database error.
        $this->assertRejected(
            ['items.0.dishId' => self::MSG_DISH_UNAVAILABLE],
            ['items' => [$this->item(PHP_INT_MAX)]],
        );
    }

    public function testReportsUnavailableDishAtEveryIndex(): void
    {
        $archived = $this->insertDish($this->categoryId, isArchived: true);
        $available = $this->dish();

        self::assertEquals(
            ['items.0.dishId' => self::MSG_DISH_UNAVAILABLE, 'items.2.dishId' => self::MSG_DISH_UNAVAILABLE],
            $this->rejectionErrors(['items' => [
                $this->item($archived),
                $this->item($available),
                $this->item($archived),
            ]]),
        );
    }

    public function testDoesNotCheckAvailabilityWhileShapeHasErrors(): void
    {
        $archived = $this->insertDish($this->categoryId, isArchived: true);

        $this->assertRejected(
            ['comment' => self::MSG_COMMENT],
            ['items' => [$this->item($archived)], 'comment' => "a\tb"],
        );
    }

    // ---- Helpers ----

    private function service(?DateTimeImmutable $now = null): OrderService
    {
        return new OrderService(
            new DishRepository($this->pdo),
            new OrderRepository($this->pdo),
            new DiningTableRepository($this->pdo),
            new FrozenClock($now ?? new DateTimeImmutable(self::NOW, new DateTimeZone('UTC'))),
        );
    }

    /**
     * Places an order from the active table created in setUp().
     *
     * @param array<mixed> $payload
     */
    private function place(array $payload): PlacedOrder
    {
        return $this->service()->place($this->tableId, $payload, self::IP_HASH);
    }

    private function dish(int $priceKopecks = 10000, string $name = 'Test dish'): int
    {
        return $this->insertDish($this->categoryId, $name, $priceKopecks);
    }

    /**
     * Distinct prices, so a mix-up between dishes changes the totals.
     *
     * @return list<int>
     */
    private function dishes(int $count): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = $this->dish(1000 + $i, "Dish {$i}");
        }

        return $ids;
    }

    /**
     * @return array{dishId: int, quantity: int}
     */
    private function item(int $dishId, int $quantity = 1): array
    {
        return ['dishId' => $dishId, 'quantity' => $quantity];
    }

    /**
     * @return array<mixed>
     */
    private function payloadWithComment(mixed $comment): array
    {
        return ['items' => [$this->item($this->dish())], 'comment' => $comment];
    }

    /**
     * The only order row: a test that saved more than one order fails here.
     *
     * @return array<mixed>
     */
    private function orderRow(): array
    {
        self::assertSame(1, $this->countRows('orders'));

        $row = $this->pdo->query(
            'SELECT id, table_id, total_kopecks, comment, client_ip_hash, created_at FROM orders',
        )->fetch();
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<mixed>
     */
    private function itemRows(): array
    {
        return $this->pdo->query(
            'SELECT dish_id, name_snapshot, price_snapshot_kopecks, quantity, line_total_kopecks
             FROM order_items
             ORDER BY id',
        )->fetchAll();
    }

    /**
     * Runs place() expecting a validation failure and checks that nothing was saved.
     * try/catch, not expectException(): code after the throw would never run, and
     * the "nothing saved" check would silently pass.
     *
     * @param array<mixed> $payload
     *
     * @return array<string, string>
     */
    private function rejectionErrors(array $payload): array
    {
        try {
            $this->place($payload);
        } catch (OrderValidationException $e) {
            $this->assertNothingSaved();

            return $e->errors;
        }

        self::fail('Expected OrderValidationException, but the order was placed.');
    }

    /**
     * @param array<string, string> $expected
     * @param array<mixed>          $payload
     */
    private function assertRejected(array $expected, array $payload): void
    {
        self::assertSame($expected, $this->rejectionErrors($payload));
    }

    /**
     * @param array<mixed> $payload
     */
    private function assertTableUnavailable(int $tableId, array $payload): void
    {
        try {
            $this->service()->place($tableId, $payload, self::IP_HASH);
        } catch (TableUnavailableException) {
            $this->assertNothingSaved();

            return;
        }

        self::fail('Expected TableUnavailableException, but the order was placed.');
    }

    private function assertNothingSaved(): void
    {
        self::assertSame(0, $this->countRows('orders'));
        self::assertSame(0, $this->countRows('order_items'));
    }
}
