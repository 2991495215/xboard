<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\AuthorizationController;
use Illuminate\Contracts\Routing\Registrar;

class AuthorizationRoute
{
    public function map(Registrar $router): void
    {
        $router->group([
            'prefix' => admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/authorization',
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('list', [AuthorizationController::class, 'index']);
            $router->post('google', [AuthorizationController::class, 'update']);
            $router->post('telegram', [AuthorizationController::class, 'updateTelegram']);
        });
    }
}
