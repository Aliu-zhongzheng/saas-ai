<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensure every request carries a traceable request_id.
 *
 * Rules:
 * 1. If the client sends X-Request-Id and it is a valid UUID or ULID, reuse
 *    it so frontend / client systems can correlate logs across services.
 * 2. Otherwise generate a new ULID (sortable, URL-safe, ~26 chars).
 * 3. Persist to request attributes, response header AND Log context so that
 *    downstream ApiResponse and all log lines share the same id.
 *
 * This middleware MUST run BEFORE Sanctum (auth) so that even unauthenticated
 * requests are still traceable — hence it is prepended to the api middleware
 * group in bootstrap/app.php.
 */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $this->resolveRequestId($request);

        $request->attributes->set('request_id', $id);
        Log::withContext(['request_id' => $id]);

        // Pure API project — every request must be treated as JSON by
        // framework middleware (Authenticate, AuthorizationException...).
        // Without this, a browser hitting /api/* without Bearer token would
        // follow the "web" branch in Authenticate::unauthenticated() and try
        // to redirect to a non-existent "login" route → 500.
        if (! $request->expectsJson()) {
            $request->headers->set('Accept', 'application/json');
        }

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }

    /**
     * Reuse a valid client-supplied id, else mint a fresh ULID.
     */
    private function resolveRequestId(Request $request): string
    {
        $raw = (string) $request->header('X-Request-Id', '');

        if ($raw !== '' && (Str::isUuid($raw) || Str::isUlid($raw))) {
            return $raw;
        }

        return (string) Str::ulid();
    }
}
