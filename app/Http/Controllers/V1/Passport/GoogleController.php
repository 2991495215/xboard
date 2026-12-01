<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\GoogleIdentity;
use App\Services\Auth\LoginService;
use App\Services\AuthService;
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
        return $this->success($this->state($request))->header('Cache-Control', 'no-store');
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
                $subject = $this->google->subject($origin, $code, $flow['verifier'], $flow['nonce']);
                $binding = $flow['user'] === null ? User::where('google_subject', $subject)->first(['id', 'google_binding_version']) : null;
                Cache::put('google-login:result:' . $browser, [
                    'origin' => $origin,
                    'subject' => $subject,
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
