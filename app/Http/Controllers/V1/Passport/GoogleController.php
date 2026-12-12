<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\GoogleIdentity;
use App\Services\Auth\LoginService;
use App\Services\Auth\RegisterService;
use App\Services\AuthService;
use App\Services\CaptchaService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

class GoogleController extends Controller
{
    private const COOKIE = '__Host-xboard-google';

    public function __construct(private GoogleIdentity $google, private LoginService $login) {}

    public function status(Request $request)
    {
        return $this->success($this->state($request) + ['signup' => $this->enrollmentEnabled()
            && !admin_setting('stop_register', false)])->header('Cache-Control', 'no-store');
    }

    public function account(Request $request)
    {
        $user = $request->user('sanctum');
        return $this->success($this->state($request) + [
            'bound' => $user->google_subject !== null,
            'eligible' => $this->eligible($user),
        ])->header('Cache-Control', 'no-store');
    }

    public function start(Request $request)
    {
        return $this->begin($request, null);
    }

    public function bind(Request $request)
    {
        return $this->begin($request, $request->user('sanctum'));
    }

    private function begin(Request $request, ?User $user)
    {
        if (!$this->state($request)['enabled'] || !$this->sameOrigin($request)) {
            return $this->fail([403, 'Google login is unavailable.']);
        }

        if ($user) {
            if (!$this->eligible($user) || $user->google_subject !== null) {
                return $this->fail([409, 'Google cannot be linked to this account.']);
            }
            [$ok, $verified] = $this->confirmPassword($request, $user);
            if (!$ok) {
                return $this->fail($verified);
            }
        }

        $browser = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $origin = $request->getSchemeAndHttpHost();
        Cache::put('google-login:flow:' . $browser, [
            'origin' => $origin,
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'user' => $user?->id,
            'session' => $user?->currentAccessToken()?->id,
            'password' => $user ? hash('sha256', $verified->password) : null,
            'version' => $user?->google_binding_version,
            'allow_signup' => !$user && $request->boolean('allow_signup'),
        ], 600);

        return $this->success(['url' => $this->google->authorizationUrl($origin, $state, $nonce, $verifier)])
            ->header('Cache-Control', 'no-store')->cookie($this->cookie($browser, 600));
    }

    public function callback(Request $request)
    {
        if (!$this->onOrigin($request)) {
            abort(404);
        }

        $state = $request->query('state');
        $browser = $this->browser($request);
        $origin = $request->getSchemeAndHttpHost();
        $flow = $browser && $this->validRandom($state)
            ? $this->consume('flow', $browser, fn ($flow) => ($flow['origin'] ?? null) === $origin
                && hash_equals($flow['state'], $state)) : null;
        $target = $flow && $flow['user'] !== null ? 'profile' : 'login';
        $result = 'error';
        $code = $request->query('code');

        if ($flow && $this->google->enabled() && is_string($code) && $code !== '' && strlen($code) <= 2048) {
            try {
                $identity = $this->google->identity($origin, $code, $flow['verifier'], $flow['nonce']);
                $subject = $identity['subject'];
                $binding = $flow['user'] === null ? User::where('google_subject', $subject)->first(['id', 'google_binding_version']) : null;
                Cache::put('google-login:result:' . $browser, [
                    'origin' => $origin,
                    'subject' => $subject,
                    'identity' => $flow['user'] === null && !$binding ? $identity : null,
                    'allow_signup' => $flow['allow_signup'] ?? false,
                    'user' => $flow['user'],
                    'session' => $flow['session'],
                    'password' => $flow['password'],
                    'account' => $binding?->id,
                    'version' => $flow['user'] === null ? $binding?->google_binding_version : $flow['version'],
                ], 60);
                $result = 'ready';
            } catch (\Exception) {
                // Provider exceptions can include tokens and must not be logged.
            }
        }

        $response = redirect()->away($origin . '/#/' . $target . '?google=' . $result, 303)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        return $result === 'ready' ? $response->cookie($this->cookie($browser, 60)) : $response;
    }

    public function finish(Request $request)
    {
        return $this->finishFlow($request, null);
    }

    public function finishBind(Request $request)
    {
        return $this->finishFlow($request, $request->user('sanctum'));
    }

    private function finishFlow(Request $request, ?User $user)
    {
        $browser = $this->browser($request);
        if (!$this->state($request)['enabled'] || !$this->sameOrigin($request) || !$browser) {
            return $this->fail([403, 'Google login is unavailable.']);
        }

        $result = $this->consume('result', $browser, fn ($flow) => ($flow['origin'] ?? null) === $request->getSchemeAndHttpHost()
            && $flow['user'] === $user?->id
            && $flow['session'] === $user?->currentAccessToken()?->id);
        $response = $this->fail([403, 'Google account is not linked or authorization expired.']);

        if ($result) {
            if (!$user && !$result['account'] && $this->enrollmentEnabled()) {
                return $this->prepareEnrollment($request, $browser, $result['identity'] ?? null, $result['allow_signup'] ?? false);
            }
            try {
                $response = DB::transaction(function () use ($result, $user, $response) {
                    $query = User::query()->lockForUpdate();
                    $account = $user ? $query->find($user->id) : $query->where('google_subject', $result['subject'])->first();
                    if (!$account || !$this->eligible($account) || $account->google_binding_version !== $result['version']) {
                        return $response;
                    }

                    if ($user) {
                        if ($account->google_subject !== null || !hash_equals($result['password'], hash('sha256', $account->password))) {
                            return $response;
                        }
                        $account->google_subject = $result['subject'];
                        $account->google_binding_version++;
                        $account->save();
                        return $this->success(true);
                    }

                    if ($account->id !== $result['account']) {
                        return $response;
                    }
                    [$ok, $data] = $this->login->completeLogin($account);
                    return $ok ? $this->success((new AuthService($data))->generateAuthData(AuthService::GOOGLE_TOKEN)) : $this->fail($data);
                });
            } catch (UniqueConstraintViolationException) {
                $response = $this->fail([409, 'This Google account is already linked.']);
            }
        }

        return $response->header('Cache-Control', 'no-store')->cookie($this->cookie('', -1));
    }

    private function prepareEnrollment(Request $request, string $browser, ?array $identity, bool $allowSignup)
    {
        $email = User::normalizeEmail($identity['email'] ?? '');
        $invalid = validator(['email' => $email], ['email' => 'required|email:strict|max:64'])->fails();
        $account = $invalid ? null : User::byEmail($email)->first();
        if ($invalid || ($account && (!$identity['verified'] || !$this->eligible($account) || $account->google_subject !== null))) {
            return $this->fail([403, 'Google cannot be connected to this account.'])->header('Cache-Control', 'no-store');
        }

        $captcha = app(CaptchaService::class)->required('registration');
        if (!$account && (!$allowSignup || admin_setting('stop_register', false) || ($captcha && admin_setting('captcha_type') !== 'turnstile'))) {
            return $this->success(['next' => admin_setting('stop_register', false) ? 'closed' : 'manual'])
                ->header('Cache-Control', 'no-store')->cookie($this->cookie('', -1));
        }

        Cache::put('google-login:enroll:' . $browser, [
            'origin' => $request->getSchemeAndHttpHost(), 'identity' => array_replace($identity, ['email' => $email]),
            'account' => $account?->id, 'version' => $account?->google_binding_version,
        ], 600);

        return $this->success($account ? ['next' => 'link', 'email' => $email] : [
            'next' => 'signup', 'email' => $email, 'email_code' => !$identity['owns_email'],
            'invite' => (bool) admin_setting('invite_force', false), 'captcha' => $captcha,
        ])->header('Cache-Control', 'no-store')->cookie($this->cookie($browser, 600));
    }

    public function complete(Request $request, RegisterService $register)
    {
        $expired = $this->fail([403, 'Google authorization expired.'], ['reason' => 'expired']);
        $browser = $this->browser($request);
        if (!$this->state($request)['enabled'] || !$this->enrollmentEnabled() || !$this->sameOrigin($request) || !$browser) {
            return $expired->header('Cache-Control', 'no-store');
        }
        $request->validate([
            'password' => 'nullable|string|max:256', 'email_code' => 'nullable|digits:6',
            'invite_code' => 'nullable|string|max:128', 'turnstile_token' => 'nullable|string|max:2048',
        ]);

        $key = 'google-login:enroll:' . $browser;
        $response = Cache::lock($key . ':lock', 60)->get(function () use ($request, $register, $key, $expired) {
            $flow = Cache::get($key);
            if (!$flow || $flow['origin'] !== $request->getSchemeAndHttpHost()) {
                return $expired;
            }
            $identity = $flow['identity'];
            $ipLock = $flow['account'] === null ? Cache::lock('google-login:register-ip:' . hash('sha256', $request->ip() ?? ''), 60) : null;
            if ($ipLock && !$ipLock->get()) {
                return $this->fail([429, 'Another registration is in progress. Try again.']);
            }
            try {
                $response = DB::transaction(function () use ($request, $register, $flow, $identity, $expired) {
                    if ($flow['account'] !== null) {
                        $password = $request->input('password');
                        if (!is_string($password) || $password === '') {
                            return $this->fail([422, 'Enter your current password.']);
                        }
                        [$ok, $verified] = $this->login->verifyPassword($identity['email'], $password);
                        if (!$ok) {
                            return $this->fail($verified);
                        }
                        $account = User::query()->lockForUpdate()->find($flow['account']);
                        if (!$account || !$this->eligible($account) || $verified->id !== $account->id
                            || $account->email !== $identity['email'] || $account->google_subject !== null
                            || $account->google_binding_version !== $flow['version'] || !hash_equals($account->password, $verified->password)) {
                            return $expired;
                        }
                        $account->google_subject = $identity['subject'];
                        $account->google_binding_version++;
                        $account->save();
                    } else {
                        [$ok, $account] = $register->register($request, $identity);
                        if (!$ok) {
                            return $this->fail($account);
                        }
                    }
                    [$ok, $data] = $this->login->completeLogin($account);
                    return $ok ? $this->success((new AuthService($data))->generateAuthData(AuthService::GOOGLE_TOKEN)) : $this->fail($data);
                });
            } catch (UniqueConstraintViolationException) {
                return $this->fail([409, 'The email or Google account is already registered. Start again.'], ['reason' => 'expired']);
            } finally {
                $ipLock?->release();
            }

            if ($response->getStatusCode() === 200) {
                Cache::forget($key);
                $response->cookie($this->cookie('', -1));
            }
            return $response;
        });
        return ($response ?: $this->fail([409, 'Authorization is already in progress.']))->header('Cache-Control', 'no-store');
    }

    private function enrollmentEnabled(): bool
    {
        return (bool) admin_setting('google_enrollment_enabled', false);
    }

    public function unlink(Request $request)
    {
        // Removing a sign-in method is available even when Google is disabled.
        abort_unless($this->sameOrigin($request), 403);
        $user = $request->user('sanctum');
        [$ok, $verified] = $this->confirmPassword($request, $user);
        if (!$ok) {
            return $this->fail($verified);
        }

        return DB::transaction(function () use ($user, $verified) {
            $account = User::query()->lockForUpdate()->find($user->id);
            if (!$account || $account->banned || !hash_equals($account->password, $verified->password)) {
                return $this->fail([403, 'Unable to unlink Google.']);
            }
            $currentRevoked = $user->currentAccessToken()?->name === AuthService::GOOGLE_TOKEN;
            $account->google_subject = null;
            $account->google_binding_version++;
            $account->save();
            $account->tokens()->where('name', AuthService::GOOGLE_TOKEN)->delete();
            return $this->success(['current_session_revoked' => $currentRevoked]);
        });
    }

    private function confirmPassword(Request $request, User $user): array
    {
        $password = $request->validate(['password' => 'required|string|max:256'])['password'];
        [$ok, $result] = $this->login->verifyPassword($user->email, $password);
        return $ok && $result->id !== $user->id ? [false, [403, 'Unable to verify password.']] : [$ok, $result];
    }

    private function eligible(User $user): bool
    {
        return !$user->banned && !$user->is_admin && !$user->is_staff;
    }

    private function state(Request $request): array
    {
        return ['enabled' => $this->onOrigin($request) && $this->google->enabled()];
    }

    private function onOrigin(Request $request): bool
    {
        return in_array($request->getSchemeAndHttpHost(), $this->google->origins(), true);
    }

    private function sameOrigin(Request $request): bool
    {
        return $request->isSecure()
            && $request->headers->get('Origin') === $request->getSchemeAndHttpHost();
    }

    private function cookie(string $value, int $seconds): Cookie
    {
        return new Cookie(self::COOKIE, $value, time() + $seconds, '/', null, true, true, false, Cookie::SAMESITE_LAX);
    }

    private function browser(Request $request): ?string
    {
        $cookie = $request->cookies->get(self::COOKIE);
        return $this->validRandom($cookie) ? $cookie : null;
    }

    private function validRandom(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function consume(string $stage, string $browser, callable $matches): ?array
    {
        $key = 'google-login:' . $stage . ':' . $browser;
        return Cache::lock($key . ':lock', 10)->get(function () use ($key, $matches) {
            $flow = Cache::get($key);
            return is_array($flow) && $matches($flow) && Cache::forget($key) ? $flow : null;
        }) ?: null;
    }
}
