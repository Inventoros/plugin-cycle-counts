<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\CycleCounts\Services\CountAccess;
use Inventoros\Plugins\CycleCounts\Services\CountingService;
use Inventoros\Plugins\CycleCounts\Services\CountRefusal;
use Inventoros\Plugins\CycleCounts\Services\CountView;

/**
 * REST endpoints for handhelds and integrations, at
 * /api/v1/plugins/cycle-counts. Token-authenticated (Sanctum) and checked by
 * core's api.permission middleware against cycle-counts.count, so a scoped
 * token needs that ability. They return the counter's view only: on a blind
 * count no expected quantity is ever sent.
 */
final class CountsApiController extends Controller
{
    public function index(Request $request, CountAccess $access, CountView $view): JsonResponse
    {
        $data = $access->queueFor($request->user())->map(fn (array $row) => $view->summary($row['count']) + [
            'to_count' => $row['to_count'],
            'recounts' => $row['recounts'],
        ])->all();

        return response()->json(['data' => $data]);
    }

    public function show(Request $request, int $count, CountAccess $access, CountView $view): JsonResponse
    {
        return $this->guard(function () use ($request, $count, $access, $view) {
            $cycleCount = $access->find($request->user(), $count);

            return response()->json(['data' => $view->summary($cycleCount) + ['lines' => $view->counterLines($request->user(), $cycleCount)]]);
        });
    }

    public function entry(Request $request, int $count, int $line, CountAccess $access, CountingService $counting, CountView $view): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:10000000'],
            'client_id' => ['required', 'string', 'max:64'],
        ]);

        return $this->guard(function () use ($request, $count, $line, $access, $counting, $view, $validated) {
            $user = $request->user();
            $cycleCount = $access->find($user, $count);
            $result = $counting->submit($user, $cycleCount, $line, (int) $validated['quantity'], (string) $validated['client_id']);

            return response()->json([
                'data' => $view->counterLine($user, $cycleCount->refresh(), $result['line']->fresh()),
                'replayed' => $result['replayed'],
            ], $result['replayed'] ? 200 : 201);
        });
    }

    /**
     * @param  \Closure(): JsonResponse  $action
     */
    private function guard(\Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (CountRefusal $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], $e->status);
        }
    }
}
