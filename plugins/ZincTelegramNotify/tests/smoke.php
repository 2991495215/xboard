<?php

function admin_setting($key = null, $default = null)
{
    return ['zinc_notify_bot_token' => 'test-token', 'zinc_notify_webhook_secret' => 'test-secret'][$key] ?? $default;
}

require '/www/vendor/autoload.php';
$app = require '/www/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require dirname(__DIR__) . '/Plugin.php';
require_once dirname(__DIR__, 3) . '/app/Services/GiftCardService.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Plugin\ZincTelegramNotify\Plugin;

config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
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
Plugin::webhook(update('/stop'));
Plugin::webhook(update($command));
expect(DB::table('zinc_telegram_subscriptions')->count() === 0, 'Stop or one-time link failed');
echo "subscription smoke test passed\n";
