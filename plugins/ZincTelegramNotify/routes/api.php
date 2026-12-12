<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Plugin\ZincTelegramNotify\Plugin;
use Plugin\ZincTelegramNotify\TelegramAuthorization;

Route::get('api/v1/user/telegram/binding', fn (Request $request) => Plugin::bindingStatus($request))->middleware('user');
Route::post('api/v1/user/telegram/unlink', fn (Request $request) => Plugin::unlink($request))->middleware(['user', 'throttle:10,1,telegram-unlink:']);
Route::post('api/v1/user/telegram/subscription-link', fn (Request $request) => Plugin::link($request))->middleware('user');
Route::post('api/v1/guest/telegram/subscription-webhook', fn (Request $request) => Plugin::webhook($request));
Route::get('api/v1/passport/telegram/status', fn (Request $request) => Plugin::loginStatus($request))->middleware('throttle:60,1');
Route::post('api/v1/passport/telegram/start', [TelegramAuthorization::class, 'start'])->middleware('throttle:10,1');
Route::get('api/v1/passport/telegram/callback', [TelegramAuthorization::class, 'callback'])->middleware('throttle:30,1');
Route::post('api/v1/passport/telegram/finish', [TelegramAuthorization::class, 'finish'])->middleware('throttle:10,1');
Route::post('api/v1/passport/telegram/binding-start', [TelegramAuthorization::class, 'startBinding'])->middleware(['user', 'throttle:10,1,telegram-binding:']);
Route::post('api/v1/passport/telegram/binding-finish', [TelegramAuthorization::class, 'finishBinding'])->middleware(['user', 'throttle:10,1,telegram-binding:']);
Route::post('api/v1/passport/telegram/register', [TelegramAuthorization::class, 'register'])->middleware('throttle:8,1,telegram-signup:');
Route::post('api/v1/passport/telegram/email', [TelegramAuthorization::class, 'sendEmail'])->middleware('throttle:5,1,telegram-email:');
Route::post('api/v1/passport/telegram/login', fn (Request $request) => Plugin::login($request))->middleware('throttle:10,1');

Route::post('api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/telegram/service-binding', fn (Request $request) => Plugin::manageBinding($request))->middleware(['admin', 'log', 'throttle:30,1']);
