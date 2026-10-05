<?php

/**
 * Seeds the browser tests and screenshots: run from the Inventoros root after
 * `php artisan db:seed --class=E2ETestSeeder` and activating the plugin.
 *
 *     php plugins/cycle-counts/e2e/seed.php
 *
 * Adds a warehouse with three bins, a few products, two counters, a reviewer
 * and an approver to the E2E organization, then counts in every state: one to
 * count, one in review with a recount, one awaiting approval and two
 * completed (for the history). Prints the codes the tests scan as JSON. Safe
 * to run again: it clears the plugin's own counts first.
 */

declare(strict_types=1);

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Reason;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Services\CountingService;
use Inventoros\Plugins\CycleCounts\Services\CountPlanner;
use Inventoros\Plugins\CycleCounts\Services\ReviewService;

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

App\Models\System\SystemSetting::set('installed', true, 'boolean');

$admin = User::where('email', 'e2e-test@inventoros.test')->firstOrFail();
$organization = Organization::findOrFail($admin->organization_id);
auth()->login($admin);

DB::table('plg_cycle_counts_counts')->where('organization_id', $organization->id)->delete();
DB::table('plg_cycle_counts_teams')->where('organization_id', $organization->id)->delete();

$warehouse = Warehouse::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => 'CC-MAIN'],
    ['name' => 'Main warehouse', 'is_active' => true],
);

$bin = static fn (string $code, string $name) => ProductLocation::updateOrCreate(
    ['organization_id' => $organization->id, 'code' => $code],
    ['name' => $name, 'warehouse_id' => $warehouse->id, 'is_active' => true],
);
$binA = $bin('A-01-1', 'Aisle A, rack 1, shelf 1');
$binB = $bin('A-01-2', 'Aisle A, rack 1, shelf 2');
$binC = $bin('B-02-1', 'Aisle B, rack 2, shelf 1');

$product = static function (string $sku, string $name, string $barcode, float $cost, array $bins) use ($organization): Product {
    $total = array_sum(array_column($bins, 1));
    $product = Product::withTrashed()->updateOrCreate(
        ['organization_id' => $organization->id, 'sku' => $sku],
        ['name' => $name, 'barcode' => $barcode, 'price' => $cost * 2.4, 'purchase_price' => $cost, 'currency' => 'USD',
            'stock' => $total, 'min_stock' => 5, 'is_active' => true, 'location_id' => $bins[0][0]->id, 'deleted_at' => null],
    );
    ProductLocationStock::where('product_id', $product->id)->delete();
    foreach ($bins as [$location, $quantity]) {
        ProductLocationStock::create(['organization_id' => $organization->id, 'product_id' => $product->id, 'location_id' => $location->id, 'quantity' => $quantity]);
    }

    return $product->fresh();
};

$bolt = $product('CC-BOLT-M10', 'Hex bolt M10 x 40', '4006381334013', 0.42, [[$binA, 240], [$binC, 60]]);
$nut = $product('CC-NUT-M10', 'Hex nut M10', '4006381334020', 0.08, [[$binA, 500]]);
$washer = $product('CC-WSH-M10', 'Flat washer M10', '4006381334037', 0.05, [[$binB, 800]]);
$anchor = $product('CC-ANC-12', 'Wedge anchor 12 mm', '4006381334044', 1.35, [[$binB, 96]]);
$bracket = $product('CC-BRK-90', 'Angle bracket 90 x 90', '4006381334051', 2.10, [[$binC, 48]]);

$person = static function (string $email, string $name, array $permissions) use ($organization): User {
    $user = User::updateOrCreate(
        ['email' => $email],
        ['name' => $name, 'password' => bcrypt('E2ETestPassword123!'), 'organization_id' => $organization->id, 'role' => 'member'],
    );
    $role = Role::updateOrCreate(
        ['slug' => 'cc-'.md5($email), 'organization_id' => $organization->id],
        ['name' => $name.' role', 'is_system' => false, 'permissions' => [...$permissions, 'view_products']],
    );
    $user->roles()->sync([$role->id]);

    return $user->fresh();
};

$dana = $person('dana.counter@inventoros.test', 'Dana Ortiz', ['cycle-counts.count']);
$sam = $person('sam.counter@inventoros.test', 'Sam Lee', ['cycle-counts.count']);
$riley = $person('riley.review@inventoros.test', 'Riley Chen', ['cycle-counts.review']);

$team = Team::create(['organization_id' => $organization->id, 'name' => 'Day shift']);
$team->members()->attach([$dana->id => ['organization_id' => $organization->id], $sam->id => ['organization_id' => $organization->id]]);

$planner = app(CountPlanner::class);
$counting = app(CountingService::class);
$review = app(ReviewService::class);
$reasons = Reason::forOrganization($organization->id);

$enter = static function (User $user, CycleCount $count, Product $product, ProductLocation $location, int $quantity) use ($counting): void {
    $line = CountLine::where('count_id', $count->id)->where('product_id', $product->id)->where('location_id', $location->id)->firstOrFail();
    $counting->submit($user, $count->fresh(), $line->id, $quantity, 'seed-'.bin2hex(random_bytes(6)));
};

$reasonFor = static function (CycleCount $count, string $code) use ($review, $riley, $reasons): void {
    foreach (CountLine::where('count_id', $count->id)->get() as $line) {
        if ($line->status === CountLine::COUNTED && $line->counted_quantity !== $line->expected_quantity) {
            $review->setReason($riley, $count->fresh(), $line->id, $reasons->firstWhere('code', $code)->id, null);
        }
    }
};

$settings = ['tolerance_percent' => 2, 'tolerance_value' => 10, 'require_second_counter' => true, 'max_recounts' => 1, 'blind' => true];

// Two completed counts for the history.
foreach ([[240, 500], [238, 500]] as $i => [$boltCount, $nutCount]) {
    $done = $planner->create($admin, ['kind' => 'location', 'location_id' => $binA->id, 'name' => 'Aisle A weekly'] + $settings + ['max_recounts' => 0]);
    $enter($dana, $done, $bolt, $binA, $boltCount);
    $enter($dana, $done, $nut, $binA, $nutCount);
    $reasonFor($done, 'unrecorded_shipment');
    $review->submit($riley, $done->fresh());
    $review->approve($admin, $done->fresh());
}

// Awaiting approval: washers short, anchors over.
$pending = $planner->create($admin, ['kind' => 'location', 'location_id' => $binB->id, 'name' => 'Shelf A-01-2 spot check'] + $settings + ['max_recounts' => 0]);
$enter($sam, $pending, $washer, $binB, 790);
$enter($sam, $pending, $anchor, $binB, 97);
$reasonFor($pending, 'misplaced');
$review->submit($riley, $pending->fresh());

// In review, with one recount done by a second counter.
$inReview = $planner->create($admin, ['kind' => 'sku', 'product_ids' => [$bolt->id, $bracket->id], 'name' => 'Fasteners, all bins', 'assignee_team_id' => $team->id, 'due_on' => now()->addDays(2)->toDateString()] + $settings);
$enter($dana, $inReview, $bolt, $binA, 236);
$enter($dana, $inReview, $bolt, $binC, 60);
$enter($dana, $inReview, $bracket, $binC, 41);
$enter($sam, $inReview, $bracket, $binC, 42);

// To count: assigned to the e2e admin, due tomorrow.
$toCount = $planner->create($admin, ['kind' => 'location', 'location_id' => $binC->id, 'name' => 'Aisle B weekly', 'assignee_user_id' => $admin->id, 'due_on' => now()->addDay()->toDateString()] + $settings);
$overdue = $planner->create($admin, ['kind' => 'location', 'location_id' => $binA->id, 'name' => 'Aisle A monthly', 'assignee_team_id' => $team->id, 'due_on' => now()->subDays(2)->toDateString()] + $settings);

echo json_encode([
    'toCount' => $toCount->id,
    'inReview' => $inReview->id,
    'pending' => $pending->id,
    'binC' => $binC->code,
    'bolt' => $bolt->barcode,
    'bracket' => $bracket->barcode,
    'boltProduct' => $bolt->id,
], JSON_PRETTY_PRINT).PHP_EOL;
