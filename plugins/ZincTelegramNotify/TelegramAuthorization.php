<?php

namespace Plugin\ZincTelegramNotify;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Cookie;

class TelegramAuthorization
{
    private const ISSUER = 'https://oauth.telegram.org';
    private const PATH = '/api/v1/passport/telegram/';
    private const COOKIE = 'zinc_telegram_oidc';

    public static function enabled(Request $request): bool
    {
        return $request->isSecure() && in_array($request->getSchemeAndHttpHost(), config('telegram_login.origins', []), true)
            && (bool) config('telegram_login.client_id') && (bool) config('telegram_login.client_secret');
    }

    public static function start(Request $request)
    {
        abort_unless(self::sameOrigin($request), 403);
        $origin = $request->getSchemeAndHttpHost();
        $browser = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        Cache::put('telegram-oidc:flow:' . $browser, compact('origin', 'state', 'nonce', 'verifier'), 600);
        $url = self::ISSUER . '/auth?' . http_build_query([
            'client_id' => config('telegram_login.client_id'), 'redirect_uri' => $origin . self::PATH . 'callback',
            'response_type' => 'code', 'scope' => 'openid profile', 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return response()->json(['data' => ['url' => $url]])->header('Cache-Control', 'no-store')->cookie(self::cookie($browser, 600));
    }

    public static function callback(Request $request)
    {
        abort_unless(self::enabled($request), 404);
        $origin = $request->getSchemeAndHttpHost();
        $browser = self::browser($request);
        $state = $request->query('state');
        $flow = $browser && is_string($state) ? self::consume('flow', $browser, $origin, $state) : null;
        $code = $request->query('code');
        $result = $flow && $request->query('error') === 'access_denied' ? 'cancelled' : 'error';
        if ($flow && is_string($code) && $code !== '' && strlen($code) <= 2048 && !$request->query('error')) {
            try {
                $chat = self::exchange($origin, $code, $flow);
                Cache::put('telegram-oidc:result:' . $browser, compact('origin', 'chat'), 60);
                $result = 'ready';
            } catch (\Exception) {
                // Provider errors may contain credentials or tokens.
            }
        }

        $response = redirect()->away($origin . '/#/login?telegram=' . $result, 303)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        return $flow ? $response->cookie(self::cookie($result === 'ready' ? $browser : '', $result === 'ready' ? 60 : -3600)) : $response;
    }

    public static function finish(Request $request)
    {
        abort_unless(self::sameOrigin($request), 403);
        $browser = self::browser($request);
        $result = $browser ? self::consume('result', $browser, $request->getSchemeAndHttpHost()) : null;
        $auth = $result ? Plugin::authenticateTelegram($result['chat']) : null;
        return response()->json(['data' => ['result' => !$result ? 'expired' : ($auth ? 'ok' : 'unavailable')] + ($auth ?? [])])
            ->header('Cache-Control', 'no-store')->cookie(self::cookie('', -3600));
    }

    private static function exchange(string $origin, string $code, array $flow): int
    {
        $client = (string) config('telegram_login.client_id');
        $token = Http::asForm()->acceptJson()->withoutRedirecting()->timeout(8)
            ->withBasicAuth($client, (string) config('telegram_login.client_secret'))->post(self::ISSUER . '/token', [
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $origin . self::PATH . 'callback',
                'code_verifier' => $flow['verifier'],
            ])->throw()->json('id_token');
        if (!is_string($token) || strlen($token) > 16384) throw new \UnexpectedValueException();
        $jwks = Http::acceptJson()->withoutRedirecting()->timeout(8)->get(self::ISSUER . '/.well-known/jwks.json')->throw()->json();
        $claims = JWT::decode($token, JWK::parseKeySet($jwks));
        return self::chatId($claims, $client, $flow['nonce']);
    }

    private static function chatId(object $claims, string $client, string $nonce): int
    {
        $aud = $claims->aud ?? null;
        if (($claims->iss ?? null) !== self::ISSUER || ($aud !== $client && $aud !== [$client])
            || ($claims->azp ?? $client) !== $client || ($claims->nonce ?? null) !== $nonce
            || !is_int($claims->exp ?? null) || $claims->exp <= time()
            || !is_int($claims->iat ?? null) || $claims->iat > time() || $claims->iat < time() - 600
            || !is_string($claims->sub ?? null) || $claims->sub === ''
            || !is_int($claims->id ?? null) || $claims->id <= 0 || $claims->id > 4503599627370495) {
            throw new \UnexpectedValueException();
        }
        // Telegram's OIDC subject is distinct from the numeric Bot API user ID.
        return $claims->id;
    }

    private static function sameOrigin(Request $request): bool
    {
        return self::enabled($request) && $request->headers->get('Origin') === $request->getSchemeAndHttpHost();
    }

    private static function cookie(string $value, int $ttl): Cookie
    {
        return new Cookie(self::COOKIE, $value, time() + $ttl, self::PATH, null, true, true, false, Cookie::SAMESITE_LAX);
    }

    private static function browser(Request $request): ?string
    {
        $value = $request->cookies->get(self::COOKIE);
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) ? $value : null;
    }

    private static function consume(string $stage, string $browser, string $origin, ?string $state = null): ?array
    {
        $key = 'telegram-oidc:' . $stage . ':' . $browser;
        return Cache::lock($key . ':lock', 10)->get(function () use ($key, $origin, $state) {
            $flow = Cache::get($key);
            if (!is_array($flow) || $flow['origin'] !== $origin || ($state !== null && !hash_equals($flow['state'], $state))) return null;
            return Cache::forget($key) ? $flow : null;
        }) ?: null;
    }
}
