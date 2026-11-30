<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Services\LocationStockReconciliationService;
use App\Services\ProductLocationStockService;
use App\Services\StockAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * Core audits with several lines for one product (a line per variant, or per
 * bin of a warehouse) cannot be counted here and are refused, instead of
 * booking a difference on every line. A count of chosen products or of a
 * location leaves products with variants out.
 */
final class AuditLinesTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasColumn('stock_audits', 'warehouse_id')) {
            $this->markTestSkipped('This Inventoros audits products, not variants or warehouse bins.');
        }

        $this->setUpWorld();
    }

    private function shirt(): Product
    {
        $shirt = $this->product('SHIRT', 'Shirt', [], unbinnedStock: 30, home: $this->binA);
        $this->addVariants($shirt);

        return $shirt;
    }

    private function addVariants(Product $product): void
    {
        $product->forceFill(['has_variants' => true])->save();
        foreach (['S' => 10, 'M' => 20] as $size => $stock) {
            ProductVariant::create([
                'organization_id' => $this->organization->id, 'product_id' => $product->id, 'sku' => 'SH-'.$size.'-'.bin2hex(random_bytes(2)),
                'title' => $size, 'option_values' => ['Size' => $size], 'price' => 9, 'purchase_price' => 2, 'stock' => $stock, 'min_stock' => 0, 'is_active' => true,
            ]);
        }
    }

    private function assertRefused(array $data, string $code, string $sku): void
    {
        $response = $this->act($this->manager, '/p/cycle-counts/actions/counts', $data)->assertStatus(422)->assertJsonPath('error', $code);
        $this->assertStringContainsString($sku, $response->json('message'));
        $this->assertSame(0, CycleCount::count());
    }

    public function test_products_with_variants_are_left_out_with_a_notice(): void
    {
        $shirt = $this->shirt();
        $url = '/p/cycle-counts/actions/counts';

        foreach ([['kind' => 'sku', 'product_ids' => [$this->nut->id, $shirt->id]], ['kind' => 'location', 'location_id' => $this->binA->id]] as $data) {
            $response = $this->act($this->manager, $url, $data)->assertCreated();
            $this->assertStringContainsString($shirt->sku, (string) $response->json('notice'));
            $count = CycleCount::findOrFail($response->json('count.id'));
            $this->assertFalse($count->lines()->where('product_id', $shirt->id)->exists());
            $this->assertTrue($count->lines()->where('product_id', $this->nut->id)->exists());
            $this->assertFalse(StockAuditItem::where('stock_audit_id', $count->stock_audit_id)->where('product_id', $shirt->id)->exists());
        }

        $this->app['auth']->forgetGuards();
        $warning = $this->actingAs($this->manager)->post($url, ['kind' => 'sku', 'product_ids' => [$this->nut->id, $shirt->id]])
            ->assertRedirect()->assertSessionHas('success')->getSession()->get('warning');
        $this->assertStringContainsString($shirt->sku, (string) $warning);

        $this->assertNull($this->act($this->manager, $url, ['kind' => 'sku', 'product_ids' => [$this->nut->id]])->assertCreated()->json('notice'));
    }

    public function test_a_count_of_nothing_but_products_with_variants_is_refused(): void
    {
        $shirt = $this->shirt();

        $this->assertRefused(['kind' => 'sku', 'product_ids' => [$shirt->id]], 'variants', $shirt->sku);
        $this->assertSame(0, StockAudit::count(), 'no audit is left behind');
    }

    public function test_a_warehouse_audit_with_a_line_per_bin_is_refused(): void
    {
        $this->actingAs($this->admin);
        $audit = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Warehouse', 'audit_type' => 'cycle', 'warehouse_id' => $this->main->id, 'product_ids' => [$this->bolt->id],
        ]);

        $this->assertRefused(['kind' => 'audit', 'stock_audit_id' => $audit->id], 'audit_per_bin', $this->bolt->sku);
        $this->assertSame('draft', $audit->fresh()->status);
    }

    /**
     * A draft audit of the main warehouse, adopted as a count.
     */
    private function warehouseCount(Product $product): CycleCount
    {
        $this->actingAs($this->admin);
        $audit = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Warehouse', 'audit_type' => 'cycle', 'warehouse_id' => $this->main->id, 'product_ids' => [$product->id],
        ]);

        return $this->createCount(['kind' => 'audit', 'stock_audit_id' => $audit->id, 'max_recounts' => 0]);
    }

    /**
     * @param  array<int, int>  $quantities  line id => counted
     */
    private function submitted(CycleCount $count, array $quantities): CycleCount
    {
        $this->countAll($count, $quantities);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        return $count;
    }

    private function assertBinsAddUp(): void
    {
        $this->assertCount(0, app(LocationStockReconciliationService::class)->discrepancies($this->organization->id));
    }

    public function test_a_warehouse_audit_counts_only_the_bin_of_its_line(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [[$this->binA, 2], [$this->annexBin, 10]]);
        $count = $this->warehouseCount($washer);

        $this->assertSame([$this->binA->id], CountLine::where('count_id', $count->id)->pluck('location_id')->map(fn ($id) => (int) $id)->all());

        $this->submitted($count, [$this->line($count, $washer)->id => 1]);
        $this->approve($count)->assertOk();

        $this->assertSame(11, (int) $washer->fresh()->stock);
        $this->assertSame(1, $this->binQuantity($washer, $this->binA));
        $this->assertSame(10, $this->binQuantity($washer, $this->annexBin));
        $this->assertBinsAddUp();
    }

    public function test_the_difference_of_an_open_warehouse_count_with_bins_elsewhere_is_never_cut_short(): void
    {
        // A count created before its lines were limited to the warehouse.
        $washer = $this->product('WSH-1', 'Washer', [[$this->binA, 2], [$this->annexBin, 10]]);
        $count = $this->warehouseCount($washer);
        $other = CountLine::firstOrCreate(
            ['count_id' => $count->id, 'product_id' => $washer->id, 'location_id' => $this->annexBin->id],
            ['organization_id' => $this->organization->id, 'binned' => true, 'expected_quantity' => 10, 'status' => CountLine::PENDING, 'round' => 1, 'position' => 2],
        );
        $this->submitted($count, [$other->id => 5]);

        $this->approve($count)->assertStatus(409)->assertJsonPath('error', 'bin_moved');

        $this->assertSame(12, (int) $washer->fresh()->stock);
        $this->assertSame(2, $this->binQuantity($washer, $this->binA));
        $this->assertSame(10, $this->binQuantity($washer, $this->annexBin));
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_a_product_put_into_bins_after_a_warehouse_count_was_created_is_measured_in_its_bin(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [], unbinnedStock: 37, home: $this->binA);
        $count = $this->warehouseCount($washer);
        DB::transaction(function () use ($washer) {
            $locked = $washer->newQuery()->whereKey($washer->id)->lockForUpdate()->first();
            app(ProductLocationStockService::class)->move($locked, $this->binA->id, $this->annexBin->id, 7);
        });

        $this->submitted($count, [$this->line($count, $washer)->id => 28]); // 30 there, 2 short
        $this->approve($count)->assertOk();

        $this->assertSame(35, (int) $washer->fresh()->stock);
        $this->assertSame(28, $this->binQuantity($washer, $this->binA));
        $this->assertSame(7, $this->binQuantity($washer, $this->annexBin));
        $this->assertBinsAddUp();
    }

    public function test_an_open_count_of_such_an_audit_cannot_be_approved_but_can_be_cancelled(): void
    {
        // A count created before they were refused.
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->addVariants($this->nut);
        $item = StockAuditItem::where('stock_audit_id', $count->stock_audit_id)->sole();
        foreach (ProductVariant::where('product_id', $this->nut->id)->get() as $variant) {
            $copy = $item->replicate();
            $copy->forceFill(['product_variant_id' => $variant->id, 'system_quantity' => $variant->stock])->save();
        }
        $item->delete();
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64090]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count)->assertStatus(409)->assertJsonPath('error', 'variants');
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame([10, 20], ProductVariant::where('product_id', $this->nut->id)->orderBy('id')->pluck('stock')->map(fn ($s) => (int) $s)->all());

        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/cancel")->assertOk();
        $this->assertSame(0, StockAdjustment::count());
    }
}
