<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Support;

use App\Models\User;
use App\Services\PluginUIService;

/**
 * The plugin's four permissions, and the core permission each one also needs.
 *
 * A plugin permission decides who may use a cycle-count step; it can never
 * grant more than core already does. Creating a count creates a core stock
 * audit, so it also needs create_stock_audits; approving completes the core
 * audit (which books the adjustments), so it also needs manage_stock_audits.
 * Counting and reviewing touch no core record.
 *
 * On a core without register_permission() every step falls back to the core
 * permission that guards stock audits.
 */
final class Permissions
{
    public const COUNT = 'cycle-counts.count';

    public const REVIEW = 'cycle-counts.review';

    public const APPROVE = 'cycle-counts.approve';

    public const MANAGE = 'cycle-counts.manage';

    /**
     * Plugin permission => core permissions required alongside it.
     *
     * @var array<string, array<int, string>>
     */
    public const CORE = [
        self::COUNT => [],
        self::REVIEW => [],
        self::APPROVE => ['manage_stock_audits'],
        self::MANAGE => ['create_stock_audits'],
    ];

    /**
     * Used for every step on cores that cannot register plugin permissions.
     */
    public const FALLBACK = 'manage_stock_audits';

    public static function canRegister(): bool
    {
        return function_exists('register_permission');
    }

    /**
     * @return array<string, array{0: string, 1: string}> name => [label, description]
     */
    public static function definitions(): array
    {
        return [
            self::COUNT => ['Count stock', 'See assigned cycle counts in My counts and enter counted quantities (expected quantities stay hidden on blind counts)'],
            self::REVIEW => ['Review cycle counts', 'See expected and counted quantities, request recounts, give reason codes and submit counts for approval'],
            self::APPROVE => ['Approve cycle counts', 'Approve or reject a reviewed count; approval books the differences through the core stock audit (also needs Manage Stock Audits)'],
            self::MANAGE => ['Manage cycle counts', 'Create, assign and cancel counts, and edit tolerances, reason codes and teams (also needs Create Stock Audits)'],
        ];
    }

    /**
     * Whether the user holds a plugin permission and the core permissions
     * that go with it.
     */
    public static function allows(?User $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }

        if (! self::canRegister()) {
            return $user->hasPermission(self::FALLBACK);
        }

        if (! PluginUIService::allows($user, $permission)) {
            return false;
        }

        foreach (self::CORE[$permission] ?? [] as $core) {
            if (! $user->hasPermission($core)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The permission a page or menu item needs: any of the given plugin
     * permissions (each action checks again, with its core permission).
     *
     * @param  array<int, string>  $permissions
     * @return string|array<int, string>
     */
    public static function any(array $permissions): string|array
    {
        return self::canRegister() ? $permissions : self::FALLBACK;
    }

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::COUNT, self::REVIEW, self::APPROVE, self::MANAGE];
    }
}
