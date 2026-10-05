<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Services\StockAuditService;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\Settings;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

final class CreateCountTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_a_location_count_is_a_started_core_audit_with_one_line_per_product_in_the_bin(): void
    {
        $count = $this->locationCount($this->binA);

        $audit = StockAudit::findOrFail($count->stock_audit_id);
        $this->assertSame('in_progress', $audit->status, 'started through core, so system quantities are snapshotted');
        $this->assertSame('cycle', $audit->audit_type);
        $this->assertSame($this->binA->id, $audit->warehouse_location_id);
        $this->assertEqualsCanonicalizing([$this->bolt->id, $this->nut->id], StockAuditItem::where('stock_audit_id', $audit->id)->pluck('product_id')->all());

        $bolt = $this->line($count, $this->bolt);
        $this->assertSame($this->binA->id, $bolt->location_id);
        $this->assertTrue($bolt->binned);
        $this->assertSame(51137, $bolt->expected_quantity, 'expected is the bin quantity, not the product total');
        $this->assertSame(64093, $this->line($count, $this->nut)->expected_quantity);
        $this->assertSame(CycleCount::COUNTING, $count->status);
        $this->assertSame(2, CountLine::where('count_id', $count->id)->count());
    }

    public function test_a_sku_count_has_a_line_for_every_bin_holding_the_product(): void
    {
        $count = $this->skuCount([$this->bolt]);

        $lines = CountLine::where('count_id', $count->id)->orderBy('position')->get();
        $this->assertCount(2, $lines);
        $this->assertEqualsCanonicalizing([$this->binA->id, $this->binB->id], $lines->pluck('location_id')->all());
        $this->assertSame(73918, $lines->sum('expected_quantity'));
        $this->assertNull(StockAudit::find($count->stock_audit_id)->warehouse_location_id);
    }

    public function test_an_unbinned_product_is_counted_as_a_whole(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [], unbinnedStock: 37, home: $this->binB);

        $count = $this->locationCount($this->binB);
        $line = $this->line($count, $washer);

        $this->assertFalse($line->binned);
        $this->assertSame(37, $line->expected_quantity);
    }

    public function test_a_draft_core_audit_can_be_counted_here(): void
    {
        $this->actingAs($this->admin);
        $draft = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Scheduled count', 'audit_type' => 'cycle', 'product_ids' => [$this->nut->id],
        ]);

        $count = $this->createCount(['kind' => 'audit', 'stock_audit_id' => $draft->id]);

        $this->assertSame($draft->id, $count->stock_audit_id);
        $this->assertSame('in_progress', $draft->fresh()->status);
        $this->assertSame(64093, $this->line($count, $this->nut)->expected_quantity);

        $this->act($this->manager, '/p/cycle-counts/actions/counts', ['kind' => 'audit', 'stock_audit_id' => $draft->id])
            ->assertStatus(422);
    }

    public function test_new_counts_copy_the_organization_defaults(): void
    {
        Settings::for($this->organization->id)->put(['tolerance_percent' => 12.5, 'tolerance_value' => 40, 'require_second_counter' => false, 'max_recounts' => 2, 'blind_by_default' => false]);

        $this->act($this->manager, '/p/cycle-counts/actions/counts', ['kind' => 'location', 'location_id' => $this->binA->id])->assertCreated();

        $count = CycleCount::latest('id')->firstOrFail();
        $this->assertSame('12.50', $count->tolerance_percent);
        $this->assertSame('40.00', $count->tolerance_value);
        $this->assertFalse($count->require_second_counter);
        $this->assertSame(2, $count->max_recounts);
        $this->assertFalse($count->blind);
    }

    public function test_assignment_due_date_and_team(): void
    {
        $this->act($this->manager, '/p/cycle-counts/actions/counts', [
            'kind' => 'location', 'location_id' => $this->binA->id,
            'assignee_user_id' => $this->counter->id, 'due_on' => '2026-10-20',
        ])->assertCreated();

        $count = CycleCount::latest('id')->firstOrFail();
        $this->assertSame($this->counter->id, $count->assignee_user_id);
        $this->assertSame('2026-10-20', $count->due_on->toDateString());

        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/assign", ['assignee_user_id' => $this->counter2->id])->assertOk();
        $this->assertSame($this->counter2->id, $count->fresh()->assignee_user_id);

        $outsider = $this->makeUser($this->makeOrganization('Other'), 'member');
        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/assign", ['assignee_user_id' => $outsider->id])->assertStatus(422);
    }

    public function test_creating_needs_the_manage_permission_and_core_create_stock_audits(): void
    {
        $payload = ['kind' => 'location', 'location_id' => $this->binA->id];

        $this->act($this->counter, '/p/cycle-counts/actions/counts', $payload)->assertForbidden();
        $this->act($this->worker([Permissions::MANAGE]), '/p/cycle-counts/actions/counts', $payload)->assertForbidden();
        $this->act($this->manager, '/p/cycle-counts/actions/counts', $payload)->assertCreated();
    }

    public function test_a_restricted_manager_counts_only_their_warehouses(): void
    {
        $manager = $this->restrictTo($this->worker([Permissions::MANAGE, 'create_stock_audits']), $this->annex);

        $this->act($manager, '/p/cycle-counts/actions/counts', ['kind' => 'location', 'location_id' => $this->binA->id])->assertForbidden();
        $this->act($manager, '/p/cycle-counts/actions/counts', ['kind' => 'sku', 'product_ids' => [$this->bolt->id]])->assertForbidden();
        $this->assertSame(0, StockAudit::count(), 'a refused count leaves no core audit behind');
    }

    public function test_another_organizations_location_or_products_are_refused(): void
    {
        $other = $this->makeOrganization('Other');
        $theirBin = $this->location('Z-01', null, $other);
        $theirProduct = $this->product('THEIRS', 'Theirs', [[$theirBin, 3]], organization: $other);

        $this->act($this->manager, '/p/cycle-counts/actions/counts', ['kind' => 'location', 'location_id' => $theirBin->id])->assertStatus(422);
        $this->act($this->manager, '/p/cycle-counts/actions/counts', ['kind' => 'sku', 'product_ids' => [$theirProduct->id]])->assertStatus(422);
        $this->assertSame(0, CycleCount::count());
    }

    public function test_an_empty_bin_is_refused(): void
    {
        $empty = $this->location('E-01', $this->main);

        $this->act($this->manager, '/p/cycle-counts/actions/counts', ['kind' => 'location', 'location_id' => $empty->id])->assertStatus(422);
        $this->assertSame(0, StockAudit::count());
    }

    public function test_cancelling_closes_the_core_audit_without_booking_anything(): void
    {
        $count = $this->locationCount();
        $this->enter($this->counter, $count, $this->line($count, $this->bolt), 1)->assertOk();

        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/cancel")->assertOk();

        $this->assertSame(CycleCount::CANCELLED, $count->fresh()->status);
        $this->assertSame('completed', StockAudit::find($count->stock_audit_id)->status);
        $this->assertSame(0, \App\Models\Inventory\StockAdjustment::count());
        $this->assertSame(73918, (int) $this->bolt->fresh()->stock);
        $this->assertSame(51137, $this->binQuantity($this->bolt, $this->binA));
    }
}
