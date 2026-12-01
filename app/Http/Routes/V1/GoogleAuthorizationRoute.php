<?php

namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\Passport\GoogleController;
use Illuminate\Contracts\Routing\Registrar;

class GoogleAuthorizationRoute
{
    public function map(Registrar $router): void
    {
        $router->get('passport/google/status', [GoogleController::class, 'status']);
        $router->group(['prefix' => 'passport/google', 'middleware' => 'throttle:30,1,google-passport'], function ($router) {
            $router->post('start', [GoogleController::class, 'start']);
            $router->get('callback', [GoogleController::class, 'callback']);
            $router->post('finish', [GoogleController::class, 'finish']);
            $router->post('complete', [GoogleController::class, 'complete']);
        });

        $router->group(['prefix' => 'user/google', 'middleware' => ['user', 'throttle:10,1,google-account']], function ($router) {
            $router->get('status', [GoogleController::class, 'account']);
            $router->post('start', [GoogleController::class, 'bind']);
            $router->post('finish', [GoogleController::class, 'finishBind']);
            $router->post('unlink', [GoogleController::class, 'unlink']);
        });
    }
}
