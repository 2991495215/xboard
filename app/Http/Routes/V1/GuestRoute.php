<?php
namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\Guest\CommController;
use App\Http\Controllers\V1\Guest\PaymentController;
use App\Http\Controllers\V1\Guest\PlanController;
use App\Http\Controllers\V1\Guest\ServerController;
use App\Http\Controllers\V1\Guest\TelegramController;
use App\Http\Controllers\V1\User\KnowledgeController;
use App\Http\Controllers\V1\User\NoticeController;
use App\Http\Controllers\V1\Passport\AuthController;
use App\Http\Requests\Passport\AuthLogin;
use App\Services\CaptchaService;
use Illuminate\Contracts\Routing\Registrar;

class GuestRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'guest'
        ], function ($router) {
            $router->post('/auth/login', static function (AuthLogin $request, CaptchaService $captcha, AuthController $auth) {
                if (!$captcha->required('login')) {
                    return $auth->login($request);
                }
                $token = $request->input('turnstile_token');
                if (!is_string($token) || $token === '' || strlen($token) > 2048) {
                    return response()->json(['message' => __('Invalid code is incorrect')], 400);
                }
                if (admin_setting('captcha_type') !== 'turnstile') {
                    return response()->json(['message' => __('Invalid captcha type')], 503);
                }
                [$valid, $error] = $captcha->verify($request, 'login');
                if (!$valid) {
                    return response()->json(['message' => $error[1]], $error[0]);
                }
                return $auth->login($request);
            });
            // Plan
            $router->get('/plan/fetch', [PlanController::class, 'fetch']);
            // Public browsing
            $router->get('/server/fetch', [ServerController::class, 'fetch']);
            $router->get('/knowledge/fetch', [KnowledgeController::class, 'fetch']);
            $router->get('/notice/fetch', [NoticeController::class, 'fetch']);
            // Telegram
            $router->post('/telegram/webhook', [TelegramController::class, 'webhook']);
            // Payment
            $router->match(['get', 'post'], '/payment/notify/{method}/{uuid}', [PaymentController::class, 'notify']);
            // Comm
            $router->get('/healthz', static function () {
                try {
                    // Cache only successful checks, independently for each web container.
                    $ready = cache()->store('redis')->remember('zinc:ready:' . gethostname(), 5, static function () {
                        \Illuminate\Support\Facades\DB::select('SELECT 1');
                        return true;
                    });
                } catch (\Throwable) {
                    $ready = false;
                }
                return response()->json(['status' => $ready ? 'success' : 'error'], $ready ? 200 : 503)
                    ->header('Cache-Control', 'no-store');
            });
            $router->get('/comm/config', [CommController::class, 'config']);
        });
    }
}
