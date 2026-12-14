<?php

namespace InventoryApp\Infrastructure\Http\Middleware;

use Closure;
use InventoryApp\Infrastructure\Identity\ApiTokenService;
use InventoryApp\Infrastructure\Http\Response;

/**
 * Validates the Bearer token on every protected API request.
 *
 * On success, sets two request attributes that downstream controllers
 * and use cases can read:
 *   - `auth.user_id`   : string
 *   - `auth.tenant_id` : string
 *
 * Usage (generic PSR-7 style, adapt as needed for your HTTP stack):
 *
 *   // In your routes or kernel, attach this before any protected route:
 *   Route::middleware([AuthMiddleware::class])->group(function () { ... });
 */
class AuthMiddleware
{
    private ApiTokenService $tokenService;

    public function __construct(ApiTokenService $tokenService)
    {
        $this->tokenService = $tokenService;
    }

    public function handle($request, Closure $next)
    {
        $authHeader = $request->header('Authorization', '');
        $token      = $this->extractBearerToken($authHeader);

        if ($token === null) {
            return new Response(['error' => 'Missing or malformed Authorization header'], 401);
        }

        $tokenData = $this->tokenService->validate($token);

        if ($tokenData === null) {
            return new Response(['error' => 'Invalid or expired token'], 401);
        }

        // A token must carry its tenant. Never fall back to a default/system tenant.
        if (!is_string($tokenData->tenant_id ?? null) || trim($tokenData->tenant_id) === '') {
            return new Response(['error' => 'Token has no tenant'], 401);
        }

        $user = \InventoryApp\Infrastructure\ServiceContainer::userRepo()->findById($tokenData->user_id);
        if ($user) {
            $roles = [];
            $perms = [];
            foreach ($user->getRoles() as $r) {
                $roles[] = $r->getId();
                foreach ($r->getPermissions() as $p) {
                    $perms[] = $p;
                }
            }
            $tokenData->roles = array_unique($roles);
            $tokenData->permissions = array_unique($perms);
        }

        // Expose the identity on the request for use by controllers
        if (isset($request->attributes)) {
            $request->attributes->set('auth.user_id',    $tokenData->user_id);
            $request->attributes->set('auth.tenant_id',  $tokenData->tenant_id);
            $request->attributes->set('auth.roles',      $tokenData->roles ?? []);
            $request->attributes->set('auth.permissions', $tokenData->permissions ?? []);
        }

        // Laravel-style: merge into request for easy access via $request->user_id etc.
        if (method_exists($request, 'merge')) {
            $request->merge([
                '_auth_user_id'     => $tokenData->user_id,
                '_auth_tenant_id'   => $tokenData->tenant_id,
                '_auth_roles'       => $tokenData->roles ?? [],
                '_auth_permissions' => $tokenData->permissions ?? [],
            ]);
        }

        return $next($request);
    }

    private function extractBearerToken(string $header): ?string
    {
        if (str_starts_with($header, 'Bearer ')) {
            $token = trim(substr($header, 7));
            return $token !== '' ? $token : null;
        }
        return null;
    }
}
