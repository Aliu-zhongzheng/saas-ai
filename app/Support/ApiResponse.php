<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/**
 * Wraps every API response into a uniform JSON envelope.
 *
 * All controllers and exception handlers MUST return ApiResponse::success /
 * ::error / ::paginated. NEVER hand-write response()->json(['error' => ...])
 * or die() inside business code — throw an exception and let the framework
 * render it via the withExceptions configuration in bootstrap/app.php.
 *
 * Response shape (field order is not significant but all fields are required):
 * {
 *   "code":         0|int,       // 0 = success, non-zero = error
 *   "message":      string,      // human-readable message
 *   "data":         mixed|null,  // payload or null on failure
 *   "request_id":   string,      // ULID/UUID from AssignRequestId middleware
 *   "timestamp":    "ISO-8601"   // with timezone, e.g. 2026-11-27T10:00:00+08:00
 * }
 */
final class ApiResponse
{
    private function __construct() {}

    /**
     * Assemble the common response envelope.
     *
     * @param  mixed  $data
     * @param  int  $code
     * @param  string  $message
     * @return array<string, mixed>
     */
    private static function envelope(mixed $data, int $code, string $message): array
    {
        return [
            'code' => $code,
            'message' => $message,
            'data' => $data,
            'request_id' => self::currentRequestId(),
            'timestamp' => Carbon::now(config('app.timezone'))->toIso8601String(),
        ];
    }

    /**
     * Read request_id from the current request attributes.
     * AssignRequestId middleware guarantees it is always set before this point.
     */
    private static function currentRequestId(): string
    {
        return (string) request()->attributes->get('request_id', '');
    }

    /**
     * Success response.
     *
     * @param  mixed  $data
     * @param  string  $message
     * @param  int  $httpStatus
     */
    public static function success(
        mixed $data = null,
        string $message = 'ok',
        int $httpStatus = 200,
    ): JsonResponse {
        return response()->json(
            self::envelope($data, ErrorCode::SUCCESS, $message),
            $httpStatus,
        );
    }

    /**
     * Failure response — the HTTP status MUST reflect the nature of the error.
     *
     * @param  mixed  $data
     * @param  int  $httpStatus
     */
    public static function error(
        int $code,
        string $message,
        mixed $data = null,
        int $httpStatus = 400,
    ): JsonResponse {
        return response()->json(
            self::envelope($data, $code, $message),
            $httpStatus,
        );
    }

    /**
     * Paginated list response with a fixed metadata contract.
     *
     * `data` always contains:
     *   items      — the current page of Eloquent / array records
     *   total      — total record count across all pages
     *   page       — current page number (1-indexed)
     *   per_page   — records per page
     *   last_page  — total page count
     */
    public static function paginated(
        LengthAwarePaginator $paginator,
        string $message = 'ok',
    ): JsonResponse {
        $data = [
            'items' => $paginator->items(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
        ];

        return self::success($data, $message, 200);
    }
}
