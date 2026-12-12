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
        ], $this->telegram()])->header('Cache-Control', 'no-store');
    }

    private function telegram(): array
    {
        $origins = config('telegram_login.origins', []);
        $configured = (bool) (config('telegram_login.client_id') && config('telegram_login.client_secret') && $origins);
        $switch = (bool) admin_setting('telegram_login_enabled', true);
        return [
            'provider' => 'Telegram',
            'enabled' => $switch && $configured,
            'switch_on' => $switch,
            'configured' => $configured,
            'client_id' => config('telegram_login.client_id'),
            'callbacks' => array_values(array_map(fn ($origin) => $origin . '/api/v1/passport/telegram/callback', $origins)),
        ];
    }

    public function updateTelegram(Request $request, GoogleIdentity $google)
    {
        $request->validate(['enabled' => 'required|boolean']);
        $enabled = $request->boolean('enabled');
        if ($enabled && !$this->telegram()['configured']) {
            return $this->fail([422, 'Configure Telegram login on the server first.']);
        }
        admin_setting(['telegram_login_enabled' => $enabled]);
        return $this->index($google);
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
