<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The contracts/api.md error envelope: {"error": "...", "code": "MACHINE_CODE"}
 * for JSON endpoints (Inertia page flows keep the shared errors bag).
 */
final class ErrorEnvelope
{
    /**
     * @param  array<string, string>  $headers
     */
    public static function render(Request $request, int $status, string $code, string $message, array $headers = []): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null; // fall through to the framework's HTML error page
        }

        return new JsonResponse(
            ['error' => $message, 'code' => $code],
            $status,
            $headers,
        );
    }
}
