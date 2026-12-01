<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\Auth\GoogleIdentity;
use Illuminate\Http\Request;

class AuthorizationController extends Controller
{
    public function index(GoogleIdentity $google)
    {
        return $this->success([[
            'provider' => 'Google',
            'enabled' => $google->enabled(),
            'switch_on' => (bool) admin_setting('google_login_enabled', false),
            'configured' => $google->configured(),
            'client_id' => config('google_login.client_id'),
            'callbacks' => array_map(fn ($origin) => $origin . GoogleIdentity::CALLBACK, $google->origins()),
        ]])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, GoogleIdentity $google)
    {
        $request->validate(['enabled' => 'required|boolean']);
        $enabled = $request->boolean('enabled');
        if ($enabled && !$google->configured()) {
            return $this->fail([422, 'Configure Google login on the server first.']);
        }
        admin_setting(['google_login_enabled' => $enabled]);
        return $this->index($google);
    }
}
