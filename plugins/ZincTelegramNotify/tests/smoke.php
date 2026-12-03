<?php

function admin_setting($key = null, $default = null)
{
    return ['zinc_notify_bot_token' => 'test-token', 'zinc_notify_webhook_secret' => 'test-secret'][$key] ?? $default;
}

require '/www/vendor/autoload.php';
$app = require '/www/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require dirname(__DIR__) . '/Plugin.php';
require dirname(__DIR__) . '/TelegramAuthorization.php';
require_once dirname(__DIR__, 3) . '/app/Services/GiftCardService.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Plugin\ZincTelegramNotify\Plugin;
use Plugin\ZincTelegramNotify\TelegramAuthorization;
use Firebase\JWT\JWT;

config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null, 'cache.default' => 'array']);
DB::purge('sqlite');
Http::preventStrayRequests();
Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
Schema::create('v2_user', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('expired_at')->nullable();
    $table->unsignedBigInteger('plan_id')->nullable();
    $table->unsignedBigInteger('transfer_enable')->default(0);
    $table->integer('group_id')->nullable();
    $table->integer('speed_limit')->nullable();
    $table->integer('device_limit')->nullable();
    $table->integer('updated_at')->nullable();
    $table->boolean('banned')->default(false);
});
(require glob(dirname(__DIR__) . '/database/migrations/*.php')[0])->up();
(require dirname(__DIR__, 3) . '/database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php')->up();
Schema::table('personal_access_tokens', function (Blueprint $table) {
    $table->string('ip')->nullable();
    $table->text('ua')->nullable();
});
DB::table('v2_user')->insert(['id' => 42, 'expired_at' => time() + 3600]);
DB::table('v2_user')->insert(['id' => 43, 'expired_at' => null]);
(require glob(dirname(__DIR__, 3) . '/database/migrations/*create_gift_card_tables.php')[0])->up();
$template = App\Models\GiftCardTemplate::create(['name' => 'trial', 'type' => 2, 'status' => true, 'rewards' => ['plan_id' => 2, 'plan_validity_days' => 7], 'admin_id' => 1, 'limits' => ['max_use_per_user' => 1]]);
Schema::create('v2_plan', function (Blueprint $table) {
    $table->id();
    $table->integer('group_id');
    $table->integer('transfer_enable');
    $table->integer('sort')->default(0);
});
DB::table('v2_plan')->insert(['id' => 2, 'group_id' => 3, 'transfer_enable' => 10]);
Schema::create('v2_plugins', function (Blueprint $table) {
    $table->string('code');
    $table->text('config');
});
DB::table('v2_plugins')->insert(['code' => 'zinc_telegram_notify', 'config' => json_encode(['trial_template_id' => $template->id])]);

function expect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function update(string $text, string $secret = 'test-secret', string $type = 'private', int $sender = 123): Request
{
    return Request::create('/', 'POST', ['message' => ['text' => $text, 'chat' => ['type' => $type, 'id' => 123], 'from' => ['id' => $sender]]], [], [], ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret]);
}

function requestLoginCode(): string
{
    Cache::forget('zinc-notify:login-rate:123');
    Plugin::webhook(update('/start login'));
    $text = Http::recorded()->last()[0]['text'];
    expect(preg_match('/验证码：([A-F0-9]{12})/', $text, $match) === 1, 'A bound private user did not receive a login code');
    return $match[1];
}

function exchangeLoginCode(string $code, bool $allowed = false): void
{
    try {
        $response = Plugin::login(Request::create('/', 'POST', ['code' => $code]));
        expect($allowed && str_starts_with($response->getData()->data->auth_data, 'Bearer '), 'Unexpected login result');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        expect(!$allowed && $e->getStatusCode() === 422, 'Unexpected code rejection');
    }
}

$request = Request::create('/');
$request->setUserResolver(fn () => (object) ['id' => 42, 'banned' => false]);
$url = Plugin::link($request)->getData()->data->url;
expect(preg_match('/start=([A-Za-z0-9]{40})$/', $url, $match) === 1, 'Invalid binding URL');
$command = '/start ' . $match[1];
try {
    Plugin::webhook(update($command, 'wrong'));
    throw new RuntimeException('Bad webhook secret accepted');
} catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
    expect($e->getStatusCode() === 403, 'Expected forbidden');
}
Plugin::webhook(update($command, type: 'group'));
Plugin::webhook(update($command, sender: 456));
expect(DB::table('zinc_telegram_subscriptions')->count() === 0, 'Nonprivate update was accepted');
Plugin::webhook(update('领取个人试用码'));
expect(App\Models\GiftCardCode::count() === 0, 'Unbound user received a code');
Plugin::webhook(update($command));
expect((int) DB::table('zinc_telegram_subscriptions')->value('user_id') === 42, 'Binding not saved');
$code = requestLoginCode();
exchangeLoginCode(strtolower($code), true);
exchangeLoginCode($code);
expect((int) DB::table('personal_access_tokens')->sole()->tokenable_id === 42, 'Wrong XBoard account signed in');

$code = requestLoginCode();
DB::table('v2_user')->where('id', 42)->update(['banned' => true]);
exchangeLoginCode($code);
DB::table('v2_user')->where('id', 42)->update(['banned' => false]);
$code = requestLoginCode();
Cache::forget('zinc-notify:login:' . hash('sha256', $code));
exchangeLoginCode($code);
Plugin::sendExpiryReminders();
Plugin::sendExpiryReminders();
expect(Http::recorded(fn ($request) => str_contains($request['text'], '到期。'))->count() === 1, 'Expiry reminder was omitted or duplicated');
expect(Http::recorded(fn ($request) => in_array(['领取个人试用码'], $request['reply_markup']['keyboard'] ?? [], true))->count() === 1, 'Missing trial button');
Plugin::webhook(update('领取个人试用码'));
Plugin::webhook(update('/trial'));
$card = App\Models\GiftCardCode::sole();
expect(Http::recorded(fn ($request) => str_contains($request['text'], $card->code))->count() === 2, 'Repeat claim did not return the same code');
$service = new App\Services\GiftCardService($card->code);
expect($service->setUser(App\Models\User::find(43))->checkUserEligibility()['can_redeem'], 'Another eligible account could not redeem the card');
$redeemAt = time();
App\Models\User::withoutEvents(fn () => $service->setUser(App\Models\User::find(43))->redeem());
$recipient = App\Models\User::find(43);
expect((int) $recipient->plan_id === 2 && (int) $recipient->group_id === 3, 'Trial plan or group was not assigned');
expect((int) $recipient->transfer_enable === 10 * 1073741824, 'Trial quota is incorrect');
expect($recipient->expired_at >= $redeemAt + 7 * 86400 && $recipient->expired_at <= time() + 7 * 86400, 'Trial expiry is incorrect');
Plugin::webhook(update('/trial'));
expect(App\Models\GiftCardCode::count() === 1, 'A new code was issued after redemption');
expect(!$card->fresh()->isAvailable(), 'A redeemed code remained usable');
DB::table('v2_user')->where('id', 43)->update(['expired_at' => time() - 1]);
expect(!$template->checkUsageLimit(App\Models\User::find(43)), 'Account can redeem again after expiry');
$origin = 'https://login.example.test';
$path = $origin . '/api/v1/passport/telegram/';
config(['telegram_login.client_id' => '12345', 'telegram_login.client_secret' => 'fixture-secret', 'telegram_login.origins' => [$origin]]);
$privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$rsa = openssl_pkey_get_details($privateKey)['rsa'];
$jwk = ['kty' => 'RSA', 'kid' => 'fixture', 'alg' => 'RS256', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
foreach ([true, false] as $validNonce) {
    $start = TelegramAuthorization::start(Request::create($path . 'start', 'POST', [], [], [], ['HTTP_ORIGIN' => $origin]));
    parse_str(parse_url($start->getData()->data->url, PHP_URL_QUERY), $query);
    $cookie = $start->headers->getCookies()[0];
    $cookies = [$cookie->getName() => $cookie->getValue()];
    $token = JWT::encode(['iss' => 'https://oauth.telegram.org', 'sub' => 'different-from-chat-id', 'id' => 123,
        'aud' => '12345', 'iat' => time(), 'exp' => time() + 60, 'nonce' => $validNonce ? $query['nonce'] : 'wrong'], $privateKey, 'RS256', 'fixture');
    Http::fake([
        'oauth.telegram.org/token' => function ($request) use ($token, $query) {
            expect(JWT::urlsafeB64Encode(hash('sha256', $request['code_verifier'], true)) === $query['code_challenge'], 'Invalid PKCE exchange');
            return Http::response(['id_token' => $token]);
        },
        'oauth.telegram.org/.well-known/jwks.json' => Http::response(['keys' => [$jwk]]),
    ]);
    $callback = fn ($state) => TelegramAuthorization::callback(Request::create($path . 'callback', 'GET', ['state' => $state, 'code' => 'fixture'], $cookies));
    expect(str_ends_with($callback('wrong')->getTargetUrl(), '=error'), 'Wrong state accepted');
    expect(str_ends_with($callback($query['state'])->getTargetUrl(), $validNonce ? '=ready' : '=error'), 'Unexpected OIDC callback result');
    expect(str_ends_with($callback($query['state'])->getTargetUrl(), '=error'), 'State replay accepted');
    $finish = fn () => TelegramAuthorization::finish(Request::create($path . 'finish', 'POST', [], $cookies, [], ['HTTP_ORIGIN' => $origin]))->getData()->data;
    expect($finish()->result === ($validNonce ? 'ok' : 'expired'), 'Unexpected OIDC sign-in result');
    expect($finish()->result === 'expired', 'OIDC sign-in result replay accepted');
}
expect(DB::table('personal_access_tokens')->count() === 2 && DB::table('personal_access_tokens')->where('tokenable_id', 42)->count() === 2, 'OIDC signed in the wrong account');
$code = requestLoginCode();
Plugin::webhook(update('/stop'));
exchangeLoginCode($code);
Plugin::webhook(update($command));
expect(DB::table('zinc_telegram_subscriptions')->count() === 0, 'Stop or one-time link failed');
echo "subscription smoke test passed\n";
