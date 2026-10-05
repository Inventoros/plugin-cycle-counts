<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts;

use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\CycleCounts\Http\Controllers\Api\CountsApiController;
use Inventoros\Plugins\CycleCounts\Http\Controllers\CountsController;
use Inventoros\Plugins\CycleCounts\Http\Controllers\PagesController;
use Inventoros\Plugins\CycleCounts\Http\Controllers\SettingsController;
use Inventoros\Plugins\CycleCounts\Support\CompletionGuard;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\PluginContract;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 *
 * Hooks this plugin fires (for other plugins, e.g. notifications):
 *   cycle_counts_recount_requested ($line, $count)
 *   cycle_counts_count_submitted   ($count, $reviewer)
 *   cycle_counts_count_completed   ($count, $approver)
 *
 * Filters this plugin answers (contract version 1, see PluginContract):
 *   cycle_counts_create_count  (null, $request)                    run a draft core audit as a count
 *   cycle_counts_count_results (null, $organizationId, $auditId)    per-bin lines of a completed count
 */
final class CycleCountsPlugin
{
    public const SLUG = 'cycle-counts';

    /**
     * Route-name prefix of the pages and actions: core reserves plg.{slug}.*
     * for plugins (and owns cycle-counts.*, its count schedules).
     */
    public const ROUTE = 'plg.cycle-counts';

    /**
     * URI prefix of the pages and actions: core reserves /p/{slug}/ for
     * plugins (and owns /cycle-counts, its count schedules).
     */
    public const URI = 'p/cycle-counts';

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $manifest,
        private readonly string $path,
    ) {}

    public function register(): void
    {
        $this->registerTranslations();
        $this->registerPermissions();
        $this->registerRoutes();
        $this->registerApiRoutes();
        $this->registerPages();
        $this->registerNavigation();
        $this->registerHooks();
    }

    /**
     * Refuse completing an open count's stock audit from anywhere but the
     * plugin's approval (core fires this filter since Inventoros#254; on
     * older cores it never runs).
     */
    private function registerHooks(): void
    {
        add_filter('stock_audit_completing', [CompletionGuard::class, 'filter']);

        // The contract other plugins use to hand counts over and read their
        // per-bin results (see PluginContract and the README).
        add_filter('cycle_counts_create_count', [PluginContract::class, 'createCount']);
        add_filter('cycle_counts_count_results', [PluginContract::class, 'results']);
    }

    /**
     * Server strings live in lang/{locale}/messages.php:
     * __('cycle-counts::messages.key').
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'Basic Cycle Counts');
        }
    }

    /**
     * Write routes, in the `web` group (session, CSRF, two-factor, locale),
     * under /p/cycle-counts/actions so they never share a URI with a page.
     * Each action checks its own permission in the services.
     */
    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'throttle:600,1'])
            ->prefix(self::URI.'/actions')
            ->name(self::ROUTE.'.actions.')
            ->group(function (): void {
                Route::post('counts', [CountsController::class, 'store'])->name('counts.store');
                Route::get('products', [CountsController::class, 'products'])->name('products');
                Route::post('counts/{count}/lines/{line}/entries', [CountsController::class, 'entry'])->whereNumber(['count', 'line'])->name('entries');
                Route::post('counts/{count}/lines/{line}/recount', [CountsController::class, 'recount'])->whereNumber(['count', 'line'])->name('recount');
                Route::post('counts/{count}/lines/{line}/recount/assign', [CountsController::class, 'assignRecount'])->whereNumber(['count', 'line'])->name('recount.assign');
                Route::post('counts/{count}/lines/{line}/reason', [CountsController::class, 'reason'])->whereNumber(['count', 'line'])->name('reason');
                Route::post('counts/{count}/submit', [CountsController::class, 'submit'])->whereNumber('count')->name('submit');
                Route::post('counts/{count}/approve', [CountsController::class, 'approve'])->whereNumber('count')->name('approve');
                Route::post('counts/{count}/reject', [CountsController::class, 'reject'])->whereNumber('count')->name('reject');
                Route::post('counts/{count}/assign', [CountsController::class, 'assign'])->whereNumber('count')->name('assign');
                Route::post('counts/{count}/cancel', [CountsController::class, 'cancel'])->whereNumber('count')->name('cancel');

                Route::post('settings', [SettingsController::class, 'update'])->name('settings');
                Route::post('reasons', [SettingsController::class, 'storeReason'])->name('reasons.store');
                Route::post('reasons/{reason}', [SettingsController::class, 'updateReason'])->whereNumber('reason')->name('reasons.update');
                Route::post('teams', [SettingsController::class, 'storeTeam'])->name('teams.store');
                Route::post('teams/{team}', [SettingsController::class, 'updateTeam'])->whereNumber('team')->name('teams.update');
                Route::post('teams/{team}/delete', [SettingsController::class, 'destroyTeam'])->whereNumber('team')->name('teams.destroy');
            });
    }

    /**
     * Counting over the REST API, for handhelds: Sanctum tokens, checked by
     * core's api.permission middleware (role AND token ability).
     */
    private function registerApiRoutes(): void
    {
        $ability = Permissions::canRegister() ? Permissions::COUNT.'|'.Permissions::MANAGE : Permissions::FALLBACK;

        Route::middleware(['api', 'throttle:api', 'auth:sanctum', 'api.permission:'.$ability])
            ->prefix('api/v1/plugins/'.self::SLUG)
            ->name(self::ROUTE.'.api.')
            ->group(function (): void {
                Route::get('counts', [CountsApiController::class, 'index'])->name('counts.index');
                Route::get('counts/{count}', [CountsApiController::class, 'show'])->whereNumber('count')->name('counts.show');
                Route::post('counts/{count}/lines/{line}/entries', [CountsApiController::class, 'entry'])->whereNumber(['count', 'line'])->name('entries');
            });
    }

    private function registerPages(): void
    {
        $everyone = Permissions::any(Permissions::all());
        $reviewers = Permissions::any([Permissions::REVIEW, Permissions::APPROVE, Permissions::MANAGE]);
        $counters = Permissions::any([Permissions::COUNT, Permissions::MANAGE]);

        $pages = [
            'queue' => ['Queue', '', 'Cycle counts', $everyone, fn ($request, $user) => PagesController::queue($user)],
            'create' => ['Create', '/new', 'New cycle count', Permissions::any([Permissions::MANAGE]), fn ($request, $user) => PagesController::create($user)],
            'history' => ['History', '/history', 'Count history', $reviewers, fn ($request, $user) => PagesController::history($request, $user)],
            'settings' => ['Settings', '/settings', 'Cycle count settings', Permissions::any([Permissions::MANAGE]), fn ($request, $user) => PagesController::settings($user)],
            'show' => ['Review', '/counts/{count}', 'Cycle count', $reviewers, fn ($request, $user) => PagesController::show($request, $user)],
            'count' => ['Count', '/counts/{count}/count', 'Count stock', $counters, fn ($request, $user) => PagesController::counting($request, $user)],
            'sheet' => ['Sheet', '/counts/{count}/sheet', 'Count sheet', $everyone, fn ($request, $user) => PagesController::sheet($request, $user)],
        ];

        foreach ($pages as $name => [$component, $uri, $title, $permission, $props]) {
            register_page(self::ROUTE.'.'.$name, 'Plugin::'.self::SLUG.'/'.$component, [
                'uri' => self::URI.$uri,
                'title' => $title,
                'permission' => $permission,
                'props' => $props,
            ]);
        }
    }

    private function registerNavigation(): void
    {
        register_menu_item([
            'label' => 'Cycle counts',
            'route' => self::ROUTE.'.queue',
            'permission' => Permissions::any(Permissions::all()),
            'position' => 265,
        ]);
    }
}
