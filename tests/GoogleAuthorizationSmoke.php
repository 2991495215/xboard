<?php

// Run in an isolated process: DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_DRIVER=array php tests/GoogleAuthorizationSmoke.php
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';

use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\AuthService;
use App\Utils\Helper;
use App\Utils\CacheKey;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

if (getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:' || getenv('CACHE_DRIVER') !== 'array') {
    throw new RuntimeException('The Google authorization test requires disposable SQLite and cache.');
}

$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string) $error . PHP_EOL);
    exit(1);
});
$origins = ['https://test.example', 'https://backup.example', 'https://backup-two.example', 'https://backup-three.example', 'https://backup-four.example'];
config([
    'app.debug' => true,
    'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null,
    'cache.stores.redis' => ['driver' => 'array'], 'cache.default' => 'array',
    'google_login.origins' => implode(', ', $origins), 'google_login.client_id' => 'test-client',
    'google_login.client_secret' => 'test-only-secret',
]);
$app['db']->purge('sqlite');
app('cache')->forgetDriver('redis');
$app->forgetScopedInstances();

foreach (['2023_03_19_000000_create_v2_tables', '2019_12_14_000001_create_personal_access_tokens_table',
    '2025_01_18_140511_create_plugins_table', '2026_03_11_000001_replace_v2_log_with_admin_audit_log',
    '2026_12_01_000001_add_google_subject_to_users', '2026_12_03_000001_add_login_metadata_to_personal_access_tokens'] as $file) {
    (require __DIR__ . '/../database/migrations/' . $file . '.php')->up();
}
require __DIR__ . '/../database/migrations/2023_08_14_221234_create_v2_settings_table.php';
(new CreateV2SettingsTable())->up();
require __DIR__ . '/../database/migrations/2025_06_21_000003_add_traffic_reset_fields_to_users.php';
(new AddTrafficResetFieldsToUsers())->up();

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function user(string $email, array $attributes = []): User
{
    return User::query()->create($attributes + [
        'email' => $email, 'password' => password_hash('local-test-password', PASSWORD_DEFAULT),
        'uuid' => Helper::guid(true), 'token' => Helper::guid(true),
    ]);
}

function send(string $path, string $method = 'GET', array $data = [], ?string $browser = null, ?string $auth = null, ?string $origin = null, string $site = 'https://test.example', string $ip = '203.0.113.10', string $forwardedFor = '192.0.2.80')
{
    Auth::forgetGuards();
    $request = Request::create($site . $path, $method, $data,
        $browser === null ? [] : ['__Host-xboard-google' => $browser], [], [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => $origin ?? $site, 'HTTP_AUTHORIZATION' => $auth ?? '',
            'REMOTE_ADDR' => $ip, 'HTTP_X_FORWARDED_FOR' => $forwardedFor, 'HTTP_USER_AGENT' => 'Login metadata smoke',
        ]);
    return app(HttpKernel::class)->handle($request);
}

function payload($response, int $status = 200): mixed
{
    $json = json_decode($response->getContent(), true);
    check($response->getStatusCode() === $status, 'Unexpected HTTP status: ' . $response->getStatusCode() . ' expected ' . $status . ': ' . ($json['message'] ?? ''));
    return $json['data'] ?? null;
}

$passport = '/api/v1/passport/google/';
$account = '/api/v1/user/google/';
$admin = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . '/authorization/';
$member = user('member@example.test');
$other = user('other@example.test');
$operator = user('admin@example.test', ['is_admin' => 1]);
$memberAuth = (new AuthService($member))->generateAuthData()['auth_data'];
$otherAuth = (new AuthService($other))->generateAuthData()['auth_data'];
$adminAuth = (new AuthService($operator))->generateAuthData()['auth_data'];
$password = ['password' => 'local-test-password'];
$sessionsPath = '/api/v1/user/getActiveSession';
$legacy = $member->createToken('legacy')->accessToken;
$passwordAuth = payload(send('/api/v1/passport/auth/login', 'POST', $password + ['email' => $member->email],
    ip: '127.0.0.1', forwardedFor: '192.0.2.80, 2001:db8::10'))['auth_data'];
$sessions = payload(send($sessionsPath, auth: $passwordAuth));
check(array_keys($sessions[0]) === ['id', 'ip', 'ua', 'login_at'] && $sessions[0]['ip'] === '2001:db8::10'
    && $sessions[0]['ua'] === 'Login metadata smoke' && $sessions[0]['login_at'] > 0, 'Password session metadata is wrong');
check($sessions[1] === ['id' => $legacy->id, 'ip' => null, 'ua' => null, 'login_at' => $legacy->created_at->timestamp],
    'Legacy session must keep its login time without inventing IP or device data');
check(!in_array($sessions[0]['id'], array_column(payload(send($sessionsPath, auth: $otherAuth)), 'id'), true),
    'Another user can see the session');

$key = openssl_pkey_new(['private_key_bits' => 2048]);
$rsa = openssl_pkey_get_details($key)['rsa'];
$jwt = '';
$expectedVerifier = '';
$expectedCallback = '';
Http::preventStrayRequests();
Http::fake([
    'https://www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [[
        'kid' => 'test-key', 'kty' => 'RSA', 'alg' => 'RS256',
        'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
    ]]]),
    'https://oauth2.googleapis.com/token' => function ($request) use (&$jwt, &$expectedVerifier, &$expectedCallback) {
        check($request['redirect_uri'] === $expectedCallback, 'Wrong code exchange callback');
        check($expectedVerifier === JWT::urlsafeB64Encode(hash('sha256', $request['code_verifier'], true)), 'Wrong PKCE verifier');
        return Http::response(['id_token' => $jwt]);
    },
    'https://challenges.cloudflare.com/turnstile/v0/siteverify' => fn ($request) => Http::response(['success' => $request['response'] === 'test-captcha']),
]);

$signIdentity = function (array $params, array $claims = []) use ($key, &$jwt, &$expectedVerifier, &$expectedCallback) {
    check($params['code_challenge_method'] === 'S256', 'Expected PKCE S256');
    $expectedVerifier = $params['code_challenge'];
    $expectedCallback = $params['redirect_uri'];
    $jwt = JWT::encode($claims + [
        'sub' => 'test-subject', 'email' => 'member@example.test', 'iss' => 'https://accounts.google.com',
        'aud' => 'test-client', 'nonce' => $params['nonce'], 'iat' => time(), 'exp' => time() + 120,
    ], $key, 'RS256', 'test-key');
};

if (in_array('--browser', $argv, true)) {
    // Transport for the browser fixture. Never exposes a service or connects outside this process.
    echo json_encode(compact('memberAuth', 'adminAuth', 'admin'), JSON_THROW_ON_ERROR) . PHP_EOL;
    while ($line = fgets(STDIN)) {
        $input = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (isset($input['sign'])) {
            $signIdentity($input['sign']);
            echo "true\n";
            continue;
        }
        $path = $input['path'];
        check(str_starts_with($path, $passport) || str_starts_with($path, $account) || str_starts_with($path, $admin), 'Unexpected fixture endpoint');
        $response = send($path, $input['method'], $input['data'] ?? [], $input['browser'] ?? null, $input['auth'] ?? null,
            $input['origin'] ?? '', $input['site'] ?? 'https://test.example');
        echo json_encode([
            'status' => $response->getStatusCode(), 'body' => $response->getContent(),
            'headers' => $response->headers->all(),
        ], JSON_THROW_ON_ERROR) . PHP_EOL;
    }
    exit;
}

check(!payload(send($passport . 'status'))['enabled'], 'Google must default to disabled');
payload(send($admin . 'list', auth: $memberAuth), 403);
check(!str_contains(send($admin . 'list', auth: $adminAuth)->getContent(), 'test-only-secret'), 'Admin list disclosed the secret');
check(payload(send($admin . 'google', 'POST', ['enabled' => true], auth: $adminAuth))[0]['enabled'], 'Admin could not enable Google');
check(payload(send($admin . 'list', auth: $adminAuth))[0]['callbacks'] === array_map(fn ($site) => $site . $passport . 'callback', $origins),
    'Admin did not list all configured callbacks');
payload(send($passport . 'start', 'POST', origin: 'https://unrelated.example'), 403);
// Keep the host checks separate from the default client's rate limit.
$hostCheckIp = '203.0.113.11';
check(!payload(send($passport . 'status', site: 'https://unrelated.example'))['enabled'], 'Unlisted host offers Google login');
payload(send($passport . 'start', 'POST', site: 'https://unrelated.example', ip: $hostCheckIp), 403);
payload(send($passport . 'callback', site: 'https://unrelated.example', ip: $hostCheckIp), 404);
payload(send($account . 'start', 'POST', ['password' => 'wrong'], auth: $memberAuth), 400);
payload(send($account . 'start', 'POST', $password, auth: $adminAuth), 409);

$authorize = function (?string $auth = null, array $claims = [], string $site = 'https://test.example', string $ip = '203.0.113.10', bool $allowSignup = false) use ($passport, $account, $password, $signIdentity) {
    $start = $auth ? send($account . 'start', 'POST', $password, auth: $auth, site: $site, ip: $ip) : send($passport . 'start', 'POST', ['allow_signup' => $allowSignup], site: $site, ip: $ip);
    $cookie = $start->headers->getCookies()[0] ?? null;
    parse_str(parse_url(payload($start)['url'], PHP_URL_QUERY), $params);
    check($params['redirect_uri'] === $site . $passport . 'callback', 'Wrong authorization callback');
    check($cookie?->isSecure() && $cookie->isHttpOnly() && !$cookie->getDomain() && $cookie->getSameSite() === 'lax', 'Unsafe authorization cookie');
    $signIdentity($params, $claims);
    $callback = $passport . 'callback?' . http_build_query(['code' => 'test-code', 'state' => $params['state']]);
    return [$cookie->getValue(), $callback];
};

[$browser, $callback] = $authorize();
check(str_ends_with(send($callback)->headers->get('Location'), 'google=error'), 'Callback accepted without initiating browser');
check(str_ends_with(send($callback, browser: $browser)->headers->get('Location'), 'google=ready'), 'Valid callback rejected');
payload(send($passport . 'finish', 'POST', browser: $browser), 403);
check($member->fresh()->google_subject === null && User::query()->count() === 3, 'Email match enrolled or signed in an unbound user');

foreach ([['nonce' => 'wrong'], ['aud' => 'another-app'], ['iss' => 'https://unrelated.example'], ['exp' => time() - 60]] as $wrong) {
    [$browser, $callback] = $authorize(claims: $wrong);
    check(str_ends_with(send($callback, browser: $browser)->headers->get('Location'), 'google=error'), 'Invalid Google identity claims accepted');
}

[$browser, $callback] = $authorize($memberAuth);
check(str_ends_with(send($callback, browser: $browser)->headers->get('Location'), '/#/profile?google=ready'), 'Bind callback went to wrong page');
check(str_ends_with(send($callback, browser: $browser)->headers->get('Location'), 'google=error'), 'Callback replay accepted');
payload(send($account . 'finish', 'POST', browser: $browser, auth: $otherAuth), 403);
check(payload(send($account . 'finish', 'POST', browser: $browser, auth: $memberAuth)) === true, 'Valid bind rejected');
payload(send($account . 'finish', 'POST', browser: $browser, auth: $memberAuth), 403);
check(!array_key_exists('google_subject', $member->fresh()->toArray()), 'Binding identifier disclosed in user response');

foreach ($origins as $site) {
    check(payload(send($passport . 'status', site: $site))['enabled'], 'Listed host does not offer Google login');
    [$browser, $callback] = $authorize(site: $site, ip: $hostCheckIp);
    $wrongSite = $site === $origins[0] ? $origins[1] : $origins[0];
    check(send($callback, browser: $browser, site: $wrongSite, ip: $hostCheckIp)->headers->get('Location') === $wrongSite . '/#/login?google=error',
        'Callback accepted on another allowed host');
    check(send($callback, browser: $browser, site: $site, ip: $hostCheckIp)->headers->get('Location') === $site . '/#/login?google=ready',
        'Callback did not return to the initiating host');
    payload(send($passport . 'finish', 'POST', browser: $browser, site: $wrongSite, ip: $hostCheckIp), 403);
    $auth = payload(send($passport . 'finish', 'POST', browser: $browser, site: $site, ip: $hostCheckIp))['auth_data'];
    check(AuthService::findUserByBearerToken($auth)?->id === $member->id, 'A listed host did not sign in the existing account');
}

[$browser, $callback] = $authorize($otherAuth);
send($callback, browser: $browser);
payload(send($account . 'finish', 'POST', browser: $browser, auth: $otherAuth), 409);

$member->fresh()->forceFill(['banned' => true])->save();
[$browser, $callback] = $authorize();
send($callback, browser: $browser);
payload(send($passport . 'finish', 'POST', browser: $browser), 403);
$member->fresh()->forceFill(['banned' => false])->save();
[$browser, $callback] = $authorize();
send($callback, browser: $browser);
$googleAuth = payload(send($passport . 'finish', 'POST', browser: $browser))['auth_data'];
check(AuthService::findUserByBearerToken($googleAuth)?->id === $member->id, 'Google did not sign in the linked account');
$googleSession = payload(send($sessionsPath, auth: $googleAuth))[0];
check($googleSession['ip'] === '203.0.113.10' && $googleSession['ua'] === 'Login metadata smoke' && $googleSession['login_at'] > 0,
    'Google session metadata is wrong or an untrusted forwarded IP was accepted');
check(app(LoginService::class)->generateQuickLoginUrl(AuthService::findUserByBearerToken($googleAuth)) === null,
    'Google session can issue an unrestricted quick-login link');

[$pendingBrowser, $pendingCallback] = $authorize();
send($pendingCallback, browser: $pendingBrowser);
payload(send($account . 'unlink', 'POST', $password, auth: $memberAuth));
[$browser, $callback] = $authorize($memberAuth);
send($callback, browser: $browser);
payload(send($account . 'finish', 'POST', browser: $browser, auth: $memberAuth));
payload(send($passport . 'finish', 'POST', browser: $pendingBrowser), 403);
[$browser, $callback] = $authorize();
send($callback, browser: $browser);
$googleAuth = payload(send($passport . 'finish', 'POST', browser: $browser))['auth_data'];

$member->fresh()->forceFill(['is_admin' => true])->save();
payload(send($admin . 'list', auth: $googleAuth), 403);
payload(send($admin . 'google', 'POST', ['enabled' => false], auth: $adminAuth));
check(!payload(send($passport . 'status'))['enabled'], 'Admin could not disable Google');
payload(send($passport . 'start', 'POST'), 403);
check(payload(send($account . 'unlink', 'POST', $password, auth: $googleAuth))['current_session_revoked'], 'Unlink did not revoke Google session');
check(!AuthService::findUserByBearerToken($googleAuth) && AuthService::findUserByBearerToken($memberAuth), 'Unlink failed to isolate Google sessions');
check($member->fresh()->google_subject === null, 'Unlink left the connection in the database');
check(app(LoginService::class)->login($member->email, $password['password'])[0], 'Password fallback did not work');

admin_setting(['google_login_enabled' => true, 'google_enrollment_enabled' => true, 'captcha_enable' => 1, 'captcha_type' => 'turnstile', 'email_verify' => 1]);
$ip = '203.0.113.20';
$enroll = function (array $claims, string $ip = '203.0.113.20') use ($authorize, $passport) {
    [$browser, $callback] = $authorize(claims: $claims + ['email_verified' => true], ip: $ip, allowSignup: true);
    send($callback, browser: $browser, ip: $ip);
    return [$browser, send($passport . 'finish', 'POST', browser: $browser, ip: $ip)];
};
$complete = fn ($browser, $data = [], $site = 'https://test.example', $ip = '203.0.113.20') => send($passport . 'complete', 'POST', $data, browser: $browser, site: $site, ip: $ip);
$captcha = ['turnstile_token' => 'test-captcha'];
[$browser, $stage] = $enroll(['sub' => 'new-gmail', 'email' => 'new@gmail.com']);
$stage = payload($stage);
check($stage['next'] === 'signup' && !$stage['email_code'] && $stage['captcha'], 'Gmail enrollment requested the wrong verification');
payload($complete($browser), 400);
payload($complete($browser, $captcha, $origins[1]), 403);
$newUser = AuthService::findUserByBearerToken(payload($complete($browser, $captcha + ['email' => 'fake@gmail.com']))['auth_data']);
check($newUser?->email === 'new@gmail.com' && $newUser->google_subject === hash('sha256', 'new-gmail') && !$newUser->is_admin, 'Signup did not use the verified identity');
payload($complete($browser, $captcha), 403);

[$browser, $stage] = $enroll(['sub' => 'existing-site-user', 'email' => $other->email]);
check(payload($stage)['next'] === 'link' && $other->fresh()->google_subject === null, 'Existing account bypassed verification');
payload($complete($browser, ['password' => 'wrong']), 400);
$linkedUser = AuthService::findUserByBearerToken(payload($complete($browser, $password))['auth_data']);
check($linkedUser?->id === $other->id, 'Enrollment did not reuse the existing account');
[, $stage] = $enroll(['sub' => 'admin-claim', 'email' => $operator->email]);
payload($stage, 403);

admin_setting(['email_verify' => 0, 'invite_force' => 1]);
[$browser, $stage] = $enroll(['sub' => 'external', 'email' => 'external@example.test']);
$stage = payload($stage);
check($stage['email_code'] && $stage['invite'], 'External email verification or invitation was skipped');
payload($complete($browser, $captcha), 422);
admin_setting(['invite_force' => 0]);
payload($complete($browser, $captcha), 422);
Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', 'external@example.test'), 123456, 300);
$verified = AuthService::findUserByBearerToken(payload($complete($browser, $captcha + ['email_code' => '123456']))['auth_data']);
check($verified?->email === 'external@example.test', 'Site-verified external email could not enroll');
admin_setting(['captcha_registration_enable' => 0, 'captcha_login_enable' => 1, 'captcha_reset_enable' => 1]);
[$browser, $stage] = $enroll(['sub' => 'unprotected-signup', 'email' => 'unprotected-signup@gmail.com'], '203.0.113.21');
$stage = payload($stage);
check($stage['next'] === 'signup' && !$stage['captcha'], 'Google enrollment ignored the disabled registration CAPTCHA');
$verified = AuthService::findUserByBearerToken(payload($complete($browser, [], ip: '203.0.113.21'))['auth_data']);
check($verified?->email === 'unprotected-signup@gmail.com', 'Google enrollment required CAPTCHA from another scope');
admin_setting(['captcha_registration_enable' => 1]);
[$browser, $stage] = $enroll(['sub' => 'reprotected-signup', 'email' => 'reprotected-signup@gmail.com'], '203.0.113.22');
check(payload($stage)['captcha'], 'Google enrollment ignored the enabled registration CAPTCHA');
payload($complete($browser, [], ip: '203.0.113.22'), 400);
admin_setting(['stop_register' => 1]);
[, $stage] = $enroll(['sub' => 'closed', 'email' => 'closed@gmail.com']);
check(payload($stage)['next'] === 'closed' && !User::byEmail('closed@gmail.com')->exists(), 'Closed site created a new account');

echo "Google authorization smoke: PASS\n";
