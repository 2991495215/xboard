<?php

namespace Plugin\ZincTelegramNotify;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\Auth\DisposableEmailDomains;
use App\Services\Auth\RegisterService;
use App\Services\AuthService;
use App\Services\CaptchaService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;

class TelegramAuthorization
{
    private const ISSUER = 'https://oauth.telegram.org';
    private const PATH = '/api/v1/passport/telegram/';
    private const COOKIE = 'zinc_telegram_oidc';

    public static function enabled(Request $request): bool
    {
        return admin_setting('telegram_login_enabled', true) && $request->isSecure() && in_array($request->getSchemeAndHttpHost(), config('telegram_login.origins', []), true)
            && (bool) config('telegram_login.client_id') && (bool) config('telegram_login.client_secret');
    }

    public static function start(Request $request)
    {
        return self::begin($request);
    }

    public static function startBinding(Request $request)
    {
        $user = $request->user('sanctum');
        $session = $user?->currentAccessToken()?->id;
        abort_unless($session && !$user->banned, 403);
        return self::begin($request, ['user' => (int) $user->id, 'session' => (int) $session,
            'previous' => Plugin::boundTelegramId((int) $user->id)]);
    }

    private static function begin(Request $request, ?array $binding = null)
    {
        abort_unless(self::sameOrigin($request), 403);
        $origin = $request->getSchemeAndHttpHost();
        $browser = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        Cache::put('telegram-oidc:flow:' . $browser, compact('origin', 'state', 'nonce', 'verifier', 'binding'), 600);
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
        $binding = $flow['binding'] ?? null;
        $result = $flow && $request->query('error') === 'access_denied' ? 'cancelled' : 'error';
        if ($flow && is_string($code) && $code !== '' && strlen($code) <= 2048 && !$request->query('error')) {
            try {
                $chat = self::exchange($origin, $code, $flow);
                Cache::put('telegram-oidc:' . ($binding ? 'binding' : 'result') . ':' . $browser, compact('origin', 'chat', 'binding'), 60);
                $result = 'ready';
            } catch (\Exception $e) {
                // Log only fixed labels; exception messages can contain credentials or tokens.
                $labels = ['token_response', 'token_signature', 'nonce_mismatch', 'nonce_missing', 'token_issuer',
                    'token_audience', 'token_time', 'token_subject', 'telegram_id_missing', 'telegram_id_invalid'];
                $stage = in_array($e->getMessage(), $labels, true) ? $e->getMessage() : 'exchange';
                Log::warning('Telegram login callback failed', ['host' => $request->getHost(), 'stage' => $stage, 'type' => $e::class]);
            }
        } elseif ($result === 'error') {
            Log::warning('Telegram login callback failed', ['host' => $request->getHost(),
                'stage' => !$flow ? ($browser ? 'state' : 'cookie') : 'callback_input']);
        }

        $response = redirect()->away($origin . ($binding ? '/#/profile?telegram_binding=' : '/#/login?telegram=') . $result, 303)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        return $flow ? $response->cookie(self::cookie($result === 'ready' ? $browser : '', $result === 'ready' ? 60 : -3600)) : $response;
    }

    public static function finishBinding(Request $request)
    {
        abort_unless(self::sameOrigin($request), 403);
        $user = $request->user('sanctum');
        $session = $user?->currentAccessToken()?->id;
        abort_unless($session && !$user->banned, 403);
        $browser = self::browser($request);
        $flow = $browser ? self::consume('binding', $browser, $request->getSchemeAndHttpHost(), bindingSession: [(int) $user->id, (int) $session]) : null;
        $binding = $flow['binding'] ?? null;
        abort_unless($binding, 403);
        $result = Plugin::replaceTelegramBinding((int) $user->id, $binding['previous'], $flow['chat']);
        return response()->json(['data' => ['result' => $result]])->header('Cache-Control', 'no-store')->cookie(self::cookie('', -3600));
    }

    public static function finish(Request $request)
    {
        abort_unless(self::sameOrigin($request), 403);
        $browser = self::browser($request);
        $result = $browser ? self::consume('result', $browser, $request->getSchemeAndHttpHost()) : null;
        $auth = $result ? Plugin::authenticateTelegram($result['chat']) : null;
        if ($result && !$auth && !Plugin::isTelegramBound($result['chat'])) {
            $captcha = app(CaptchaService::class)->required('registration');
            if (!$captcha || admin_setting('captcha_type') === 'turnstile') {
                Cache::put('telegram-oidc:signup:' . $browser, $result + ['expires' => time() + 600], 600);
                return response()->json(['data' => ['result' => 'signup', 'captcha' => $captcha,
                    'site_key' => $captcha ? (string) admin_setting('turnstile_site_key', '') : '',
                    'invite' => !admin_setting('stop_register', false) && (bool) admin_setting('invite_force', false)]])
                    ->header('Cache-Control', 'no-store')->cookie(self::cookie($browser, 600));
            }
        }
        return response()->json(['data' => ['result' => !$result ? 'expired' : ($auth ? 'ok' : 'unavailable')] + ($auth ?? [])])
            ->header('Cache-Control', 'no-store')->cookie(self::cookie('', -3600));
    }

    public static function sendEmail(Request $request)
    {
        abort_unless(self::sameOrigin($request), 403);
        $data = $request->validate(['email' => 'required|email:rfc|max:254', 'turnstile_token' => 'nullable|string|max:2048']);
        $key = self::signupKey($request);
        return Cache::lock($key . ':lock', 60)->get(function () use ($request, $key, $data) {
            $flow = self::signupFlow($request, $key);
            [$ok, $error] = app(CaptchaService::class)->verify($request, 'registration');
            if (!$ok) throw new HttpResponseException(response()->json(['message' => $error[1]], $error[0]));
            $email = User::normalizeEmail($data['email']);
            if (!User::byEmail($email)->exists()) {
                abort_if(app(DisposableEmailDomains::class)->blocks($email), 400, __('Please use a permanent email address.'));
                abort_if(admin_setting('email_whitelist_enable', 0) && !Helper::emailSuffixVerify($email, Helper::getEmailSuffix()),
                    400, __('Email suffix is not in whitelist'));
            }
            $rate = CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email);
            abort_unless(Cache::add($rate, time(), 60), 429, __('Email verification code has been sent, please request again later'));
            $code = random_int(100000, 999999);
            SendEmailJob::dispatch(['email' => $email, 'subject' => admin_setting('app_name', 'XBoard') . ' · Telegram · ' . __('Email verification code'),
                'template_name' => 'verify', 'template_value' => ['name' => admin_setting('app_name', 'XBoard'),
                'code' => $code, 'url' => admin_setting('app_url')]]);
            $flow['verification'] = ['email' => $email, 'code' => (string) $code, 'expires' => time() + 300, 'tries' => 0];
            Cache::put($key, $flow, max(1, $flow['expires'] - time()));
            return response()->json(['data' => true])->header('Cache-Control', 'no-store');
        }) ?: abort(429, 'Please try again.');
    }

    private static function signupKey(Request $request): string
    {
        $browser = self::browser($request);
        abort_unless($browser, 403, 'Telegram authorization expired.');
        return 'telegram-oidc:signup:' . $browser;
    }

    private static function signupFlow(Request $request, string $key): array
    {
        $flow = Cache::get($key);
        abort_unless(is_array($flow) && $flow['origin'] === $request->getSchemeAndHttpHost()
            && ($flow['expires'] ?? 0) > time(), 403, 'Telegram authorization expired.');
        return $flow;
    }

    public static function register(Request $request, RegisterService $register)
    {
        abort_unless(self::sameOrigin($request), 403);
        $request->validate(['email' => 'required|email:rfc|max:254', 'email_code' => 'required|digits:6',
            'invite_code' => 'nullable|string|max:128', 'turnstile_token' => 'nullable|string|max:2048']);
        $key = self::signupKey($request);
        $response = Cache::lock($key . ':lock', 60)->get(function () use ($request, $register, $key) {
            $flow = self::signupFlow($request, $key);
            $email = User::normalizeEmail($request->input('email'));
            $verification = $flow['verification'] ?? null;
            abort_unless($verification && $verification['email'] === $email && $verification['expires'] > time()
                && $verification['tries'] < 5, 422, __('Request a new email verification code.'));
            if (!hash_equals($verification['code'], (string) $request->input('email_code'))) {
                $flow['verification']['tries']++;
                Cache::put($key, $flow, max(1, $flow['expires'] - time()));
                abort(422, __('Incorrect email verification code'));
            }
            $ipLock = Cache::lock('google-login:register-ip:' . hash('sha256', $request->ip() ?? ''), 60);
            abort_unless($ipLock->get(), 429, 'Another registration is in progress. Try again.');
            try {
                $auth = DB::transaction(function () use ($request, $register, $flow, $email) {
                    abort_if(Plugin::isTelegramBound($flow['chat']), 409, 'This Telegram account is already linked.');
                    $user = User::byEmail($email)->lockForUpdate()->first();
                    if ($user) {
                        abort_if($user->banned || $user->is_admin || $user->is_staff || Plugin::boundTelegramId((int) $user->id),
                            409, 'Sign in to your existing account to manage Telegram binding.');
                    } else {
                        $request->merge(['password' => bin2hex(random_bytes(32))]);
                        [$ok, $user] = $register->register($request, requireEmailCode: true, verifiedEmail: $email);
                        if (!$ok) throw new HttpResponseException(response()->json(['message' => $user[1]], $user[0] === 400201 ? 409 : $user[0]));
                    }
                    Plugin::bindNewAccount((int) $user->id, $flow['chat']);
                    return (new AuthService($user))->generateAuthData('telegram-login');
                });
            } catch (UniqueConstraintViolationException) {
                abort(409, 'This email or Telegram account is already registered.');
            } finally {
                $ipLock->release();
            }
            Cache::forget($key);
            return response()->json(['data' => $auth])->header('Cache-Control', 'no-store')->cookie(self::cookie('', -3600));
        });
        return $response ?: abort(429, 'Registration is in progress. Try again.');
    }

    private static function exchange(string $origin, string $code, array $flow): int
    {
        $client = (string) config('telegram_login.client_id');
        $token = Http::asForm()->acceptJson()->withoutRedirecting()->timeout(8)
            ->withBasicAuth($client, (string) config('telegram_login.client_secret'))->post(self::ISSUER . '/token', [
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $origin . self::PATH . 'callback',
                'client_id' => $client, 'code_verifier' => $flow['verifier'],
            ])->throw()->json('id_token');
        if (!is_string($token) || strlen($token) > 16384) throw new \UnexpectedValueException('token_response');
        $jwks = Http::acceptJson()->withoutRedirecting()->timeout(8)->get(self::ISSUER . '/.well-known/jwks.json')->throw()->json();
        try {
            $claims = JWT::decode($token, JWK::parseKeySet($jwks));
        } catch (\Exception) {
            throw new \UnexpectedValueException('token_signature');
        }
        return self::chatId($claims, $client, $flow['nonce']);
    }

    private static function chatId(object $claims, string $client, string $nonce): int
    {
        $aud = $claims->aud ?? null;
        if (($claims->nonce ?? null) !== $nonce) throw new \UnexpectedValueException(isset($claims->nonce) ? 'nonce_mismatch' : 'nonce_missing');
        if (($claims->iss ?? null) !== self::ISSUER) throw new \UnexpectedValueException('token_issuer');
        if (($aud !== $client && $aud !== [$client]) || ($claims->azp ?? $client) !== $client) {
            throw new \UnexpectedValueException('token_audience');
        }
        $now = time();
        if (!is_int($claims->exp ?? null) || $claims->exp <= $now
            || !is_int($claims->iat ?? null) || $claims->iat > $now || $claims->iat < $now - 600) {
            throw new \UnexpectedValueException('token_time');
        }
        if (!is_string($claims->sub ?? null) || $claims->sub === '') throw new \UnexpectedValueException('token_subject');
        // Telegram's OIDC subject is distinct from the numeric Bot API user ID.
        $id = $claims->id ?? throw new \UnexpectedValueException('telegram_id_missing');
        if (is_string($id) && preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) $id = (int) $id;
        if (!is_int($id) || $id <= 0 || $id > 4503599627370495) throw new \UnexpectedValueException('telegram_id_invalid');
        return $id;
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

    private static function consume(string $stage, string $browser, string $origin, ?string $state = null, ?array $bindingSession = null): ?array
    {
        $key = 'telegram-oidc:' . $stage . ':' . $browser;
        return Cache::lock($key . ':lock', 10)->get(function () use ($key, $origin, $state, $bindingSession) {
            $flow = Cache::get($key);
            if (!is_array($flow) || $flow['origin'] !== $origin || ($state !== null && !hash_equals($flow['state'], $state))) return null;
            if ($bindingSession !== null && [$flow['binding']['user'] ?? null, $flow['binding']['session'] ?? null] !== $bindingSession) return null;
            return Cache::forget($key) ? $flow : null;
        }) ?: null;
    }
}
