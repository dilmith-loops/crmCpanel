<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only lets the HR system in: "Authorization: Bearer <secret>" or "X-API-Secret: <secret>".
 */
class EnsureHrApiSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = trim((string) config('services.hr_api.secret'));
        if ($secret === '') {
            return response()->json(['success' => false, 'message' => 'The HR API is not configured.'], 503);
        }

        $provided = $request->bearerToken() ?: $request->header('X-API-Secret');
        if (!hash_equals($secret, (string) $provided)) {
            return response()->json(['success' => false, 'message' => 'Invalid API secret.'], 401);
        }

        return $next($request);
    }
}
