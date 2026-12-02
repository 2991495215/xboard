<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Plugin\ZincTelegramNotify\Plugin;

Route::post('api/v1/user/telegram/subscription-link', fn (Request $request) => Plugin::link($request))->middleware('user');
Route::post('api/v1/guest/telegram/subscription-webhook', fn (Request $request) => Plugin::webhook($request));
