<?php

declare(strict_types=1);

namespace Tests\Services\StockControl;

use Osmium\Services\StockControl\Models\StockAdjustment;
use Osmium\Services\StockControl\Models\StockCalculator;
use Osmium\Services\StockControl\Models\StockCsvImport;
use Osmium\Services\StockControl\Models\StockLevels;
use Tests\Helpers\ShopDatabaseTestCase;

require_once __DIR__ . '/../models/StockCalculator.php';
require_once __DIR__ . '/../models/StockLevels.php';
require_once __DIR__ . '/../models/StockMovements.php';
require_once __DIR__ . '/../models/StockStatusSync.php';
require_once __DIR__ . '/../models/StockAdjustment.php';
require_once __DIR__ . '/../models/StockCsv.php';
require_once __DIR__ . '/../models/StockCsvImport.php';

/**
 * Applying an uploaded stock spreadsheet: every figure goes through the same
 * code as the Set stock page, so each change is audited and the status follows.
 */
class StockCsvImportTest extends ShopDatabaseTestCase
{
    private StockLevels $levels;
    private int $inStock;
    private int $outOfStock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->levels = new StockLevels($this->db);
        $this->inStock = $this->statusId(available: true);
        $this->outOfStock = $this->statusId(available: false);
    }

    /** @return array<string, mixed> */
    private function import(string $csv): array
    {
        $adjustment = new StockAdjustment($this->db, new StockCalculator(), $this->outOfStock, $this->inStock);

        return (new StockCsvImport(levels: $this->levels, adjustment: $adjustment))->apply($csv);
    }

    private function product(): int
    {
        return $this->createTestProduct(['status_id' => $this->inStock]);
    }

    /** @return list<array<string, mixed>> */
    private function movements(int $productId): array
    {
        $prefix = $this->db->tablePrefix();

        return $this->db->prepare(
            sql: "SELECT change_qty, reason, note FROM {$prefix}stock_movements WHERE product_id = :id ORDER BY id",
            bindings: [':id' => $productId],
        )->resultset();
    }

    public function test_a_figure_for_an_untracked_product_starts_tracking_it(): void
    {
        $product = $this->product();

        $result = $this->import("ID,In stock\n{$product},8\n");

        $this->assertSame(8, $this->levels->get($product));
        $this->assertSame(1, $result['updated']);
        $this->assertSame([['change_qty' => 8, 'reason' => 'manual', 'note' => 'CSV import']], $this->movements($product));
    }

    public function test_a_changed_figure_is_updated(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $result = $this->import("ID,In stock\n{$product},4\n");

        $this->assertSame(4, $this->levels->get($product));
        $this->assertSame(1, $result['updated']);
    }

    public function test_the_same_figure_is_counted_as_unchanged_and_writes_nothing(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $result = $this->import("ID,In stock\n{$product},10\n");

        $this->assertSame(1, $result['unchanged']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame([], $this->movements($product));
    }

    public function test_a_blank_cell_leaves_the_product_alone(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $result = $this->import("ID,In stock\n{$product},\n");

        $this->assertSame(10, $this->levels->get($product));
        $this->assertSame(1, $result['skipped']);
    }

    public function test_a_blank_cell_does_not_start_tracking(): void
    {
        $product = $this->product();

        $this->import("ID,In stock\n{$product},\n");

        $this->assertNull($this->levels->get($product));
    }

    public function test_an_unknown_product_is_an_error_for_that_row_and_the_rest_still_apply(): void
    {
        $product = $this->product();

        $result = $this->import("ID,In stock\n999999,3\n{$product},5\n");

        $this->assertSame(5, $this->levels->get($product));
        $this->assertSame(['Row 2: Product ID 999999 not found'], $result['errors']);
        $this->assertSame(1, $result['updated']);
    }

    public function test_a_bad_figure_is_reported_with_its_row_and_nothing_is_changed_for_it(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $result = $this->import("ID,In stock\n{$product},lots\n");

        $this->assertSame(10, $this->levels->get($product));
        $this->assertSame(["Row 2: 'lots' is not a whole number, zero or more"], $result['errors']);
    }

    // ── reorder level ───────────────────────────────────────────────────────

    private function levelOf(int $productId): ?int
    {
        foreach ($this->levels->listProducts() as $row) {
            $isWanted = (int) $row['id'] === $productId;
            if ($isWanted) return $row['reorder_level'] === null ? null : (int) $row['reorder_level'];
        }

        return null;
    }

    public function test_a_reorder_level_is_set_for_a_tracked_product(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $result = $this->import("ID,In stock,Reorder at\n{$product},10,4\n");

        $this->assertSame(4, $this->levelOf($product));
        $this->assertSame(1, $result['updated']);
    }

    public function test_a_figure_and_a_level_together_start_tracking_with_both(): void
    {
        $product = $this->product();

        $this->import("ID,In stock,Reorder at\n{$product},6,2\n");

        $this->assertSame(6, $this->levels->get($product));
        $this->assertSame(2, $this->levelOf($product));
    }

    public function test_a_level_for_a_product_that_is_not_tracked_is_an_error_and_changes_nothing(): void
    {
        $product = $this->product();

        $result = $this->import("ID,In stock,Reorder at\n{$product},,5\n");

        $this->assertNull($this->levels->get($product));
        $this->assertSame(["Row 2: Product ID {$product} is not tracked yet: give it an In stock figure as well"], $result['errors']);
    }

    public function test_a_blank_level_leaves_an_existing_level_alone(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);
        $this->levels->setReorderLevel($product, 4);

        $this->import("ID,In stock,Reorder at\n{$product},7,\n");

        $this->assertSame(4, $this->levelOf($product));
        $this->assertSame(7, $this->levels->get($product));
    }

    public function test_the_same_figure_and_level_count_as_unchanged(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);
        $this->levels->setReorderLevel($product, 4);

        $result = $this->import("ID,In stock,Reorder at\n{$product},10,4\n");

        $this->assertSame([0, 1], [$result['updated'], $result['unchanged']]);
    }

    public function test_only_the_level_changing_counts_as_updated_and_writes_no_stock_movement(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $this->import("ID,In stock,Reorder at\n{$product},10,4\n");

        $this->assertSame([], $this->movements($product));
    }

    public function test_a_bad_level_leaves_the_row_untouched(): void
    {
        $product = $this->product();
        $this->levels->set($product, 10);

        $result = $this->import("ID,In stock,Reorder at\n{$product},3,lots\n");

        $this->assertSame(10, $this->levels->get($product));
        $this->assertCount(1, $result['errors']);
    }

    // ── on order ────────────────────────────────────────────────────────────

    /** @return array{int|null, mixed} */
    private function onOrderOf(int $productId): array
    {
        foreach ($this->levels->listProducts() as $row) {
            $isWanted = (int) $row['id'] === $productId;
            if ($isWanted) return [$row['on_order_qty'] === null ? null : (int) $row['on_order_qty'], $row['expected_at']];
        }

        return [null, null];
    }

    private function trackedProduct(int $quantity = 10): int
    {
        $product = $this->product();
        $this->levels->set($product, $quantity);

        return $product;
    }

    public function test_units_on_order_and_a_date_are_set(): void
    {
        $product = $this->trackedProduct();

        $result = $this->import("ID,In stock,On order,Expected date\n{$product},10,12,2026-11-12\n");

        $this->assertSame([12, '2026-11-12'], $this->onOrderOf($product));
        $this->assertSame(1, $result['updated']);
    }

    public function test_an_excel_style_uk_date_is_stored_as_a_real_date(): void
    {
        $product = $this->trackedProduct();

        $this->import("ID,In stock,On order,Expected date\n{$product},10,12,12/11/2026\n");

        $this->assertSame([12, '2026-11-12'], $this->onOrderOf($product));
    }

    public function test_units_without_a_date_leave_an_existing_date_alone(): void
    {
        $product = $this->trackedProduct();
        $this->levels->setOnOrder($product, 5, '2026-11-12');

        $this->import("ID,In stock,On order,Expected date\n{$product},10,9,\n");

        $this->assertSame([9, '2026-11-12'], $this->onOrderOf($product));
    }

    public function test_a_date_alone_moves_the_date_of_what_is_already_on_order(): void
    {
        $product = $this->trackedProduct();
        $this->levels->setOnOrder($product, 5, '2026-11-12');

        $this->import("ID,In stock,On order,Expected date\n{$product},10,,2026-12-01\n");

        $this->assertSame([5, '2026-12-01'], $this->onOrderOf($product));
    }

    public function test_a_date_with_nothing_on_order_is_an_error_and_changes_nothing(): void
    {
        $product = $this->trackedProduct();

        $result = $this->import("ID,In stock,On order,Expected date\n{$product},10,,2026-12-01\n");

        $this->assertSame([null, null], $this->onOrderOf($product));
        $this->assertSame(["Row 2: Product ID {$product} has nothing on order, so it cannot have an expected date"], $result['errors']);
    }

    public function test_zero_on_order_clears_what_was_on_order_and_its_date(): void
    {
        $product = $this->trackedProduct();
        $this->levels->setOnOrder($product, 5, '2026-11-12');

        $this->import("ID,In stock,On order\n{$product},10,0\n");

        $this->assertSame([null, null], $this->onOrderOf($product));
    }

    public function test_zero_on_order_when_nothing_is_on_order_is_unchanged(): void
    {
        $product = $this->trackedProduct();

        $result = $this->import("ID,In stock,On order\n{$product},10,0\n");

        $this->assertSame([0, 1], [$result['updated'], $result['unchanged']]);
    }

    public function test_blank_on_order_cells_leave_what_is_on_order_alone(): void
    {
        $product = $this->trackedProduct();
        $this->levels->setOnOrder($product, 5, '2026-11-12');

        $this->import("ID,In stock,On order,Expected date\n{$product},10,,\n");

        $this->assertSame([5, '2026-11-12'], $this->onOrderOf($product));
    }

    public function test_the_same_on_order_figures_count_as_unchanged(): void
    {
        $product = $this->trackedProduct();
        $this->levels->setOnOrder($product, 5, '2026-11-12');

        $result = $this->import("ID,In stock,On order,Expected date\n{$product},10,5,2026-11-12\n");

        $this->assertSame([0, 1], [$result['updated'], $result['unchanged']]);
    }

    public function test_on_order_for_a_product_that_is_not_tracked_is_an_error(): void
    {
        $product = $this->product();

        $result = $this->import("ID,In stock,On order\n{$product},,5\n");

        $this->assertNull($this->levels->get($product));
        $this->assertCount(1, $result['errors']);
    }

    public function test_a_figure_and_units_on_order_together_start_tracking_with_both(): void
    {
        $product = $this->product();

        $this->import("ID,In stock,On order,Expected date\n{$product},3,8,2026-11-12\n");

        $this->assertSame(3, $this->levels->get($product));
        $this->assertSame([8, '2026-11-12'], $this->onOrderOf($product));
    }

    public function test_a_bad_date_leaves_the_whole_row_untouched(): void
    {
        $product = $this->trackedProduct();

        $result = $this->import("ID,In stock,On order,Expected date\n{$product},99,8,soon\n");

        $this->assertSame(10, $this->levels->get($product));
        $this->assertCount(1, $result['errors']);
    }

    public function test_changing_only_on_order_writes_no_stock_movement(): void
    {
        $product = $this->trackedProduct();

        $this->import("ID,In stock,On order\n{$product},10,4\n");

        $this->assertSame([], $this->movements($product));
    }

    public function test_zero_moves_the_product_to_out_of_stock(): void
    {
        $product = $this->product();

        $this->import("ID,In stock\n{$product},0\n");

        $prefix = $this->db->tablePrefix();
        $row = $this->db->prepare(sql: "SELECT status_id FROM {$prefix}products WHERE id = :id", bindings: [':id' => $product])->single();
        $this->assertIsArray($row);
        $this->assertSame($this->outOfStock, (int) $row['status_id']);
    }

    public function test_a_file_that_cannot_be_read_returns_its_error_and_changes_nothing(): void
    {
        $result = $this->import("Name,Qty\nPanel,3\n");

        $this->assertNotNull($result['error']);
        $this->assertSame(0, $result['updated']);
    }

    public function test_a_mixed_file_gives_the_right_counts(): void
    {
        $a = $this->product();
        $b = $this->product();
        $c = $this->product();
        $this->levels->set($b, 2);

        $result = $this->import("ID,In stock\n{$a},1\n{$b},2\n{$c},\n999999,1\n");

        $this->assertSame([1, 1, 1, 1], [$result['updated'], $result['unchanged'], $result['skipped'], \count($result['errors'])]);
    }
}
