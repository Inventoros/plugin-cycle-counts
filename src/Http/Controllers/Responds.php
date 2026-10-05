<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inventoros\Plugins\CycleCounts\Services\CountRefusal;

/**
 * One way to answer a refused action: JSON (fetch, the API) gets the status
 * and a machine-readable code; a page form gets the message as a flash.
 */
trait Responds
{
    /**
     * @param  Closure(): (JsonResponse|RedirectResponse)  $action
     */
    protected function attempt(Request $request, Closure $action): JsonResponse|RedirectResponse
    {
        try {
            $response = $action();

            if ($response instanceof RedirectResponse && $request->expectsJson()) {
                return response()->json(['message' => session('success')]);
            }

            return $response;
        } catch (CountRefusal $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage(), 'error' => $e->errorCode], $e->status);
            }

            if ($e->status === 404) {
                abort(404);
            }

            return back()->with('error', $e->getMessage());
        }
    }
}
