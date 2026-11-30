<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Http\Controllers;

use App\Models\Inventory\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Services\CountAccess;
use Inventoros\Plugins\CycleCounts\Services\CountingService;
use Inventoros\Plugins\CycleCounts\Services\CountPlanner;
use Inventoros\Plugins\CycleCounts\Services\CountRefusal;
use Inventoros\Plugins\CycleCounts\Services\CountView;
use Inventoros\Plugins\CycleCounts\Services\ReviewService;
use Inventoros\Plugins\CycleCounts\Support\Permissions;

/**
 * The write routes under /cycle-counts/actions. Every rule lives in the
 * services; this only validates input and picks the response.
 */
final class CountsController extends Controller
{
    use Responds;

    public function store(Request $request, CountPlanner $planner): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(CycleCount::KINDS)],
            'name' => ['nullable', 'string', 'max:255'],
            'location_id' => ['nullable', 'integer', 'required_if:kind,location'],
            'product_ids' => ['nullable', 'array', 'max:500', 'required_if:kind,sku'],
            'product_ids.*' => ['integer'],
            'stock_audit_id' => ['nullable', 'integer', 'required_if:kind,audit'],
            'blind' => ['nullable', 'boolean'],
            'assignee_user_id' => ['nullable', 'integer'],
            'assignee_team_id' => ['nullable', 'integer'],
            'due_on' => ['nullable', 'date'],
            'tolerance_percent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'tolerance_value' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'require_second_counter' => ['nullable', 'boolean'],
            'max_recounts' => ['nullable', 'integer', 'min:0', 'max:5'],
        ]);

        return $this->attempt($request, function () use ($request, $planner, $validated) {
            $count = $planner->create($request->user(), $validated);

            $skipped = $planner->skippedVariants;
            $notice = $skipped === [] ? null : __('cycle-counts::messages.variants_skipped', [
                'skus' => implode(', ', array_slice($skipped, 0, 5)).(count($skipped) > 5 ? ', ...' : ''),
            ]);

            if ($request->expectsJson()) {
                return response()->json(['count' => app(CountView::class)->summary($count)] + ($notice === null ? [] : ['notice' => $notice]), 201);
            }

            $redirect = redirect()->route('plg.cycle-counts.show', $count->id)->with('success', __('cycle-counts::messages.created'));

            return $notice === null ? $redirect : $redirect->with('warning', $notice);
        });
    }

    /**
     * Product search for the "SKUs" picker.
     */
    public function products(Request $request): JsonResponse
    {
        abort_unless(Permissions::allows($request->user(), Permissions::MANAGE), 403);

        $term = trim((string) $request->query('search', ''));

        $products = Product::query()
            ->where('organization_id', $request->user()->organization_id)
            ->where('is_active', true)
            ->when($term !== '', function ($q) use ($term) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
                $q->where(fn ($w) => $w->where('sku', 'like', $like)->orWhere('name', 'like', $like)->orWhere('barcode', 'like', $like));
            })
            ->orderBy('sku')
            ->limit(25)
            ->get(['id', 'sku', 'name']);

        return response()->json(['products' => $products]);
    }

    public function entry(Request $request, int $count, int $line, CountAccess $access, CountingService $counting, CountView $view): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:10000000'],
            'client_id' => ['required', 'string', 'max:64'],
        ]);

        return $this->attempt($request, function () use ($request, $count, $line, $access, $counting, $view, $validated) {
            $user = $request->user();
            if (! Permissions::allows($user, Permissions::COUNT) && ! Permissions::allows($user, Permissions::MANAGE)) {
                throw CountRefusal::forbidden('You may not count stock.');
            }

            $cycleCount = $access->find($user, $count);
            $result = $counting->submit($user, $cycleCount, $line, (int) $validated['quantity'], (string) $validated['client_id']);
            $cycleCount->refresh();

            return response()->json([
                'line' => $view->counterLine($user, $cycleCount, $result['line']->fresh()),
                'replayed' => $result['replayed'],
                'count' => $view->summary($cycleCount),
            ]);
        });
    }

    public function recount(Request $request, int $count, int $line, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['assigned_to' => ['nullable', 'integer']]);

        return $this->attempt($request, function () use ($request, $count, $line, $access, $review, $validated) {
            $review->requestRecount($request->user(), $access->find($request->user(), $count), $line, $validated['assigned_to'] ?? null);

            return back()->with('success', __('cycle-counts::messages.recount_requested'));
        });
    }

    public function assignRecount(Request $request, int $count, int $line, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['assigned_to' => ['nullable', 'integer']]);

        return $this->attempt($request, function () use ($request, $count, $line, $access, $review, $validated) {
            $review->assignRecount($request->user(), $access->find($request->user(), $count), $line, $validated['assigned_to'] ?? null);

            return back()->with('success', __('cycle-counts::messages.saved'));
        });
    }

    public function reason(Request $request, int $count, int $line, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'reason_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->attempt($request, function () use ($request, $count, $line, $access, $review, $validated) {
            $review->setReason($request->user(), $access->find($request->user(), $count), $line, $validated['reason_id'] ?? null, $validated['note'] ?? null);

            return back()->with('success', __('cycle-counts::messages.saved'));
        });
    }

    public function submit(Request $request, int $count, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        return $this->attempt($request, function () use ($request, $count, $access, $review) {
            $review->submit($request->user(), $access->find($request->user(), $count));

            return back()->with('success', __('cycle-counts::messages.submitted'));
        });
    }

    public function approve(Request $request, int $count, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        return $this->attempt($request, function () use ($request, $count, $access, $review, $validated) {
            $approved = $review->approve($request->user(), $access->find($request->user(), $count), $validated['note'] ?? null);

            if ($request->expectsJson()) {
                return response()->json(['status' => $approved->status, 'adjustments_posted' => $approved->adjustments_posted]);
            }

            return back()->with('success', trans_choice('cycle-counts::messages.approved', $approved->adjustments_posted, ['count' => $approved->adjustments_posted]));
        });
    }

    public function reject(Request $request, int $count, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:1000']]);

        return $this->attempt($request, function () use ($request, $count, $access, $review, $validated) {
            $review->reject($request->user(), $access->find($request->user(), $count), $validated['note']);

            return back()->with('success', __('cycle-counts::messages.rejected'));
        });
    }

    public function assign(Request $request, int $count, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'assignee_user_id' => ['nullable', 'integer'],
            'assignee_team_id' => ['nullable', 'integer'],
            'due_on' => ['nullable', 'date'],
        ]);

        return $this->attempt($request, function () use ($request, $count, $access, $review, $validated) {
            $review->assign($request->user(), $access->find($request->user(), $count), $validated['assignee_user_id'] ?? null, $validated['assignee_team_id'] ?? null, $validated['due_on'] ?? null);

            return back()->with('success', __('cycle-counts::messages.saved'));
        });
    }

    public function cancel(Request $request, int $count, CountAccess $access, ReviewService $review): JsonResponse|RedirectResponse
    {
        return $this->attempt($request, function () use ($request, $count, $access, $review) {
            $review->cancel($request->user(), $access->find($request->user(), $count));

            return redirect()->route('plg.cycle-counts.queue')->with('success', __('cycle-counts::messages.cancelled'));
        });
    }
}
