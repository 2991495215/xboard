<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Plugin\ZincTelegramNotify\Plugin;

Route::post('api/v1/user/telegram/subscription-link', fn (Request $request) => Plugin::link($request))->middleware('user');
Route::post('api/v1/guest/telegram/subscription-webhook', fn (Request $request) => Plugin::webhook($request));
Route::get('api/v1/passport/telegram/status', fn () => Plugin::loginStatus())->middleware('throttle:60,1');
Route::post('api/v1/passport/telegram/login', fn (Request $request) => Plugin::login($request))->middleware('throttle:10,1');

Route::post('api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/telegram/service-binding', fn (Request $request) => Plugin::manageBinding($request))->middleware(['admin', 'log', 'throttle:30,1']);
