<?php

namespace App\Http\Middleware;

use Illuminate\Support\Facades\Auth;
use Closure;
use App\Models\User;
use App\Services\AuthService;
use App\Services\CaptchaService;
use Laravel\Sanctum\PersonalAccessToken;

class Admin
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        /** @var User|null $user */
        $user = Auth::guard('sanctum')->user();
        
        if (!$user || $user->banned) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        
        if (!$user->is_admin) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        // Legacy and user-side tokens have no proof of administrator CAPTCHA.
        // Inspect the explicit ability rather than tokenCan(), which accepts wildcard tokens.
        if (app(CaptchaService::class)->isScopeEnabled('admin_login')) {
            $token = $user->currentAccessToken();
            if (!$token instanceof PersonalAccessToken
                || !in_array(AuthService::ADMIN_CAPTCHA_ABILITY, $token->abilities ?? [], true)) {
                return response()->json([
                    'message' => 'Unauthorized',
                    'reason' => 'ADMIN_CAPTCHA_REQUIRED',
                ], 403);
            }
        }
        return $next($request);
    }
}
