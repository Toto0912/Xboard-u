<?php

namespace Tests\Feature\Compatibility;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteContractTest extends TestCase
{
    public function test_native_user_and_app_route_contract_remains_registered(): void
    {
        $routes = collect(Route::getRoutes())->map(function ($route): array {
            return [array_values(array_diff($route->methods(), ['HEAD'])), $route->uri(), $route->gatherMiddleware()];
        });

        // All 67 method/URI pairs from upstream/main faec55b in V1 Guest/Passport/User/Client
        // and V2 Passport/User. Keep this frozen baseline independent of live routes.
        $expected = [
            ['GET', 'api/v1/guest/comm/config'],
            ['GET', 'api/v1/guest/plan/fetch'],
            ['POST', 'api/v1/guest/telegram/webhook'],
            ['POST', 'api/v1/passport/auth/login'],
            ['POST', 'api/v1/passport/auth/register'],
            ['POST', 'api/v1/passport/auth/forget'],
            ['POST', 'api/v1/passport/auth/loginWithMailLink'],
            ['GET', 'api/v1/passport/auth/token2Login'],
            ['POST', 'api/v1/passport/auth/getQuickLoginUrl'],
            ['POST', 'api/v1/passport/comm/sendEmailVerify'],
            ['POST', 'api/v1/passport/comm/pv'],
            ['GET', 'api/v1/user/info'],
            ['GET', 'api/v1/user/getSubscribe'],
            ['GET', 'api/v1/user/getStat'],
            ['GET', 'api/v1/user/checkLogin'],
            ['GET', 'api/v1/user/getActiveSession'],
            ['GET', 'api/v1/user/resetSecurity'],
            ['POST', 'api/v1/user/changePassword'],
            ['POST', 'api/v1/user/update'],
            ['POST', 'api/v1/user/transfer'],
            ['POST', 'api/v1/user/getQuickLoginUrl'],
            ['POST', 'api/v1/user/removeActiveSession'],
            ['GET', 'api/v1/user/plan/fetch'],
            ['POST', 'api/v1/user/order/save'],
            ['POST', 'api/v1/user/order/checkout'],
            ['POST', 'api/v1/user/order/cancel'],
            ['GET', 'api/v1/user/order/fetch'],
            ['GET', 'api/v1/user/order/detail'],
            ['GET', 'api/v1/user/order/check'],
            ['GET', 'api/v1/user/order/getPaymentMethod'],
            ['GET', 'api/v1/user/server/fetch'],
            ['GET', 'api/v1/user/stat/getTrafficLog'],
            ['GET', 'api/v1/user/invite/save'],
            ['GET', 'api/v1/user/invite/fetch'],
            ['GET', 'api/v1/user/invite/details'],
            ['GET', 'api/v1/user/notice/fetch'],
            ['POST', 'api/v1/user/coupon/check'],
            ['POST', 'api/v1/user/gift-card/check'],
            ['POST', 'api/v1/user/gift-card/redeem'],
            ['GET', 'api/v1/user/gift-card/history'],
            ['GET', 'api/v1/user/gift-card/detail'],
            ['GET', 'api/v1/user/gift-card/types'],
            ['GET', 'api/v1/user/telegram/getBotInfo'],
            ['GET', 'api/v1/user/knowledge/fetch'],
            ['GET', 'api/v1/user/knowledge/getCategory'],
            ['GET', 'api/v1/user/ticket/fetch'],
            ['POST', 'api/v1/user/ticket/save'],
            ['POST', 'api/v1/user/ticket/reply'],
            ['POST', 'api/v1/user/ticket/close'],
            ['POST', 'api/v1/user/ticket/withdraw'],
            ['GET', 'api/v1/user/comm/config'],
            ['POST', 'api/v1/user/comm/getStripePublicKey'],
            ['GET', 'api/v1/client/subscribe'],
            ['GET', 'api/v1/client/app/getConfig'],
            ['GET', 'api/v1/client/app/getVersion'],
            ['GET', 'api/v1/guest/payment/notify/{method}/{uuid}'],
            ['POST', 'api/v1/guest/payment/notify/{method}/{uuid}'],
            ['POST', 'api/v2/passport/auth/login'],
            ['POST', 'api/v2/passport/auth/register'],
            ['POST', 'api/v2/passport/auth/forget'],
            ['GET', 'api/v2/passport/auth/token2Login'],
            ['POST', 'api/v2/passport/auth/getQuickLoginUrl'],
            ['POST', 'api/v2/passport/auth/loginWithMailLink'],
            ['POST', 'api/v2/passport/comm/sendEmailVerify'],
            ['POST', 'api/v2/passport/comm/pv'],
            ['GET', 'api/v2/user/info'],
            ['GET', 'api/v2/user/resetSecurity'],
        ];

        foreach ($expected as [$method, $uri]) {
            $found = $routes->first(function (array $route) use ($method, $uri): bool {
                return $route[1] === $uri && in_array($method, $route[0], true);
            });
            $this->assertNotNull($found, "Missing route {$method} {$uri}");
            if (preg_match('~^api/v[12]/user/~', $uri)) {
                $this->assertContains('user', $found[2], "Missing user authentication on {$uri}");
            } elseif (str_starts_with($uri, 'api/v1/client/')) {
                $this->assertContains('client', $found[2], "Missing client authentication on {$uri}");
            }
        }

        $public = collect(Route::getRoutes())->first(function ($route): bool {
            return str_ends_with($route->uri(), '/{token}')
                && in_array('GET', $route->methods(), true)
                && str_ends_with((string) $route->getActionName(), 'ClientController@subscribe');
        });
        $this->assertNotNull($public, 'Missing public subscription route');
        $this->assertContains('client', $public->gatherMiddleware());
    }
}
