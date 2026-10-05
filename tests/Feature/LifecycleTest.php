<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\PermissionSet;
use App\Models\Plugin;
use App\Models\Role;
use App\Services\PluginService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Support\Migrations;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\Settings;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

final class LifecycleTest extends TestCase
{
    use CountWorld;

    private const TABLES = [
        'plg_cycle_counts_settings', 'plg_cycle_counts_teams', 'plg_cycle_counts_team_members',
        'plg_cycle_counts_reasons', 'plg_cycle_counts_counts', 'plg_cycle_counts_lines',
        'plg_cycle_counts_entries', 'plg_cycle_counts_recounts',
    ];

    private const MIGRATIONS = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_activation_marks_the_plugin_active_and_creates_its_tables(): void
    {
        $this->assertTrue((bool) Plugin::where('slug', 'cycle-counts')->value('is_active'));

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist after activation");
        }
    }

    public function test_migrations_are_recorded_under_the_plugin_prefix(): void
    {
        $this->assertSame(self::MIGRATIONS, DB::table('migrations')->where('migration', 'like', '%_plg_cycle_counts_%')->count());
        $this->assertCount(self::MIGRATIONS, glob(Migrations::path().'/*_plg_cycle_counts_*.php'));
    }

    public function test_deactivating_keeps_the_data_and_reactivating_is_idempotent(): void
    {
        Settings::for($this->organization->id)->put(['tolerance_percent' => 7]);
        $count = $this->locationCount();

        $plugins = app(PluginService::class);
        $plugins->deactivatePlugin('cycle-counts');

        $this->assertFalse((bool) Plugin::where('slug', 'cycle-counts')->value('is_active'));
        $this->assertTrue(Schema::hasTable('plg_cycle_counts_counts'));

        $plugins->activatePlugin('cycle-counts');

        $this->assertSame(7, Settings::for($this->organization->id)->get('tolerance_percent'));
        $this->assertNotNull(CycleCount::find($count->id));
        $this->assertSame(self::MIGRATIONS, DB::table('migrations')->where('migration', 'like', '%_plg_cycle_counts_%')->count());
    }

    public function test_uninstall_removes_only_what_the_plugin_created(): void
    {
        $count = $this->locationCount();
        $this->countAll($count);
        $this->submit($count)->assertOk();
        $this->approve($count)->assertOk();

        $auditId = $count->stock_audit_id;
        $adjustments = StockAdjustment::count();

        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::MANAGE, Permissions::COUNT]]);
        $set = PermissionSet::create([
            'organization_id' => $this->organization->id, 'name' => 'Counters', 'slug' => 'counters-'.bin2hex(random_bytes(3)),
            'permissions' => ['manage_stock_audits', Permissions::REVIEW],
        ]);

        $coreMigrations = DB::table('migrations')->where('migration', 'not like', '%_plg_cycle_counts_%')->count();

        $this->runUninstallHook();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped on uninstall");
        }

        $this->assertSame($coreMigrations, DB::table('migrations')->count());
        $this->assertSame(['view_products'], $role->fresh()->permissions);
        $this->assertSame(['manage_stock_audits'], $set->fresh()->permissions);
        $this->assertNotNull(StockAudit::find($auditId), 'the core audit stays: it is the record of the count');
        $this->assertSame($adjustments, StockAdjustment::count(), 'the stock ledger is untouched');
        $this->assertSame(73918, (int) $this->bolt->fresh()->stock);
    }

    public function test_uninstall_is_safe_to_run_twice(): void
    {
        $this->runUninstallHook();
        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_cycle_counts_counts'));
    }

    public function test_the_previous_schema_upgrades_by_running_only_pending_migrations(): void
    {
        // Simulate an install that has the first migration only, then
        // activate: the rest run, the first is not run twice.
        $this->runUninstallHook();
        $migrator = app('migrator');
        $files = glob(Migrations::path().'/*.php');
        sort($files);
        $migrator->runPending([$files[0]]);
        $this->assertTrue(Schema::hasTable('plg_cycle_counts_settings'));
        $this->assertFalse(Schema::hasTable('plg_cycle_counts_counts'));

        Migrations::run();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertSame(self::MIGRATIONS, DB::table('migrations')->where('migration', 'like', '%_plg_cycle_counts_%')->count());
    }

    /**
     * Run hooks/uninstall.php the way PluginService::deletePlugin() does,
     * without deleting the plugin folder the test suite is running from.
     */
    private function runUninstallHook(): void
    {
        (static function (string $file): void {
            require $file;
        })(dirname(__DIR__, 2).'/hooks/uninstall.php');
    }
}
