<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restrict tokens carrying the dedicated China customer-read ability
 * to the approved customer-code export endpoint.
 *
 * Intended for GLOBAL registration after security tests.
 * No existing API route should be changed to add this individually.
 */
final class RestrictChinaCustomerToken
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            $token = PersonalAccessToken::findToken($bearer);

            if (
                $token instanceof PersonalAccessToken &&
                $request->path() === 'api/partner/china/customer-codes' &&
                !($token->tokenable instanceof \App\Models\User)
            ) {
                return response()->json(
                    ['message' => 'Forbidden'],
                    403
                )->header('Cache-Control', 'private, no-store');
            }

            if (
                $token instanceof PersonalAccessToken &&
                in_array(
                    'china:customers:read',
                    $token->abilities ?? [],
                    true
                )
            ) {
                // Global middleware runs before route resolution.
                // Match the exact permitted HTTP method and path.
                $allowed = (
                    $request->isMethod('GET') &&
                    $request->path() ===
                        'api/partner/china/customer-codes'
                );

                if (!$allowed) {
                    return response()->json(
                        ['message' => 'Forbidden'],
                        403
                    )->header(
                        'Cache-Control',
                        'private, no-store'
                    );
                }
            }
        }

        return $next($request);
    }
}
