<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductVariant;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Services\StockAuditService;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * Core audits with several lines for one product (a line per variant, or per
 * bin of a warehouse) cannot be counted here and are refused, instead of
 * booking a difference on every line.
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

    public function test_products_with_variants_are_refused(): void
    {
        $shirt = $this->shirt();

        $this->assertRefused(['kind' => 'sku', 'product_ids' => [$this->nut->id, $shirt->id]], 'variants', $shirt->sku);
        $this->assertRefused(['kind' => 'location', 'location_id' => $this->binA->id], 'variants', $shirt->sku);
        $this->assertSame(0, StockAudit::count(), 'no audit is left behind');

        $this->act($this->manager, '/p/cycle-counts/actions/counts', ['kind' => 'sku', 'product_ids' => [$this->nut->id]])->assertCreated();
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
