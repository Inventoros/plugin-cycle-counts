<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inventoros\Plugins\CycleCounts\Models\Reason;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Support\Members;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\Settings;

/**
 * Defaults for new counts, reason codes and counting teams. Managers only.
 */
final class SettingsController extends Controller
{
    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $user = $this->manager($request);

        $validated = $request->validate([
            'tolerance_percent' => ['required', 'numeric', 'min:0', 'max:1000'],
            'tolerance_value' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'require_second_counter' => ['required', 'boolean'],
            'max_recounts' => ['required', 'integer', 'min:0', 'max:5'],
            'blind_by_default' => ['required', 'boolean'],
        ]);

        Settings::for((int) $user->organization_id)->put([
            'tolerance_percent' => round((float) $validated['tolerance_percent'], 2),
            'tolerance_value' => $validated['tolerance_value'] === null ? null : round((float) $validated['tolerance_value'], 2),
            'require_second_counter' => (bool) $validated['require_second_counter'],
            'max_recounts' => (int) $validated['max_recounts'],
            'blind_by_default' => (bool) $validated['blind_by_default'],
        ]);

        return $this->saved($request);
    }

    public function storeReason(Request $request): JsonResponse|RedirectResponse
    {
        $user = $this->manager($request);
        $organizationId = (int) $user->organization_id;

        $validated = $request->validate(['label' => ['required', 'string', 'max:120']]);

        Reason::forOrganization($organizationId);
        $code = Str::limit(Str::slug($validated['label'], '_'), 24, '') ?: 'reason';
        $base = $code;
        $n = 2;
        while (Reason::query()->where('organization_id', $organizationId)->where('code', $code)->exists()) {
            $code = $base.'_'.$n++;
        }

        Reason::create(['organization_id' => $organizationId, 'code' => $code, 'label' => $validated['label'], 'is_active' => true]);

        return $this->saved($request);
    }

    public function updateReason(Request $request, int $reason): JsonResponse|RedirectResponse
    {
        $user = $this->manager($request);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
        ]);

        $model = Reason::query()->where('organization_id', $user->organization_id)->whereKey($reason)->firstOrFail();
        $model->update($validated);

        return $this->saved($request);
    }

    public function storeTeam(Request $request): JsonResponse|RedirectResponse
    {
        $user = $this->manager($request);
        $organizationId = (int) $user->organization_id;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('plg_cycle_counts_teams', 'name')->where('organization_id', $organizationId)],
            'member_ids' => ['nullable', 'array', 'max:200'],
            'member_ids.*' => ['integer'],
        ]);

        DB::transaction(function () use ($organizationId, $validated) {
            $team = Team::create(['organization_id' => $organizationId, 'name' => $validated['name']]);
            $this->syncMembers($team, $validated['member_ids'] ?? []);
        });

        return $this->saved($request);
    }

    public function updateTeam(Request $request, int $team): JsonResponse|RedirectResponse
    {
        $user = $this->manager($request);
        $organizationId = (int) $user->organization_id;
        $model = Team::query()->where('organization_id', $organizationId)->whereKey($team)->firstOrFail();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('plg_cycle_counts_teams', 'name')->where('organization_id', $organizationId)->ignore($model->id)],
            'member_ids' => ['nullable', 'array', 'max:200'],
            'member_ids.*' => ['integer'],
        ]);

        DB::transaction(function () use ($model, $validated) {
            $model->update(['name' => $validated['name']]);
            $this->syncMembers($model, $validated['member_ids'] ?? []);
        });

        return $this->saved($request);
    }

    public function destroyTeam(Request $request, int $team): JsonResponse|RedirectResponse
    {
        $user = $this->manager($request);
        Team::query()->where('organization_id', $user->organization_id)->whereKey($team)->firstOrFail()->delete();

        return $this->saved($request);
    }

    /**
     * Members must belong to the team's organization; anyone else is ignored.
     *
     * @param  array<int, int>  $ids
     */
    private function syncMembers(Team $team, array $ids): void
    {
        $valid = Members::query((int) $team->organization_id)->whereIn('users.id', $ids)->pluck('users.id')->all();

        $team->members()->sync(array_fill_keys($valid, ['organization_id' => $team->organization_id]));
    }

    private function saved(Request $request): JsonResponse|RedirectResponse
    {
        $message = __('cycle-counts::messages.saved');

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('success', $message);
    }

    private function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);

        return $user;
    }
}
