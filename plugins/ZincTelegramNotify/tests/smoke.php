<?php

function admin_setting($key = null, $default = null)
{
    return ['zinc_notify_bot_token' => 'test-token', 'zinc_notify_webhook_secret' => 'test-secret'][$key] ?? $default;
}

require '/www/vendor/autoload.php';
$app = require '/www/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require dirname(__DIR__) . '/Plugin.php';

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
    $table->unsignedBigInteger('expired_at');
    $table->boolean('banned')->default(false);
});
(require glob(dirname(__DIR__) . '/database/migrations/*.php')[0])->up();
DB::table('v2_user')->insert(['id' => 42, 'expired_at' => time() + 3600]);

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
$request->setUserResolver(fn () => (object) ['id' => 42]);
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
Plugin::webhook(update($command));
expect((int) DB::table('zinc_telegram_subscriptions')->value('user_id') === 42, 'Binding not saved');
Plugin::sendExpiryReminders();
Plugin::sendExpiryReminders();
expect(Http::recorded(fn ($request) => str_contains($request['text'], '到期。'))->count() === 1, 'Expiry reminder was omitted or duplicated');
Plugin::webhook(update('/stop'));
Plugin::webhook(update($command));
expect(DB::table('zinc_telegram_subscriptions')->count() === 0, 'Stop or one-time link failed');
echo "subscription smoke test passed\n";
