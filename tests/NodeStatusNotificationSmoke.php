<?php

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Requests\Admin\ConfigSave;
use App\Jobs\SendTelegramJob;
use App\Services\TelegramService;
use App\Utils\CacheKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Run with assertions enabled and in-memory SQLite and cache.
if (getenv('APP_ENV') !== 'testing' || ini_get('zend.assertions') != 1) {
    throw new RuntimeException('Use APP_ENV=testing and php -d zend.assertions=1 in an isolated container.');
}
require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array',
    'cache.stores.redis' => ['driver' => 'array'],
]);
DB::purge('sqlite');
app('cache')->forgetDriver('redis');
$app->forgetScopedInstances();
DB::statement('CREATE TABLE v2_server (id INTEGER PRIMARY KEY, name TEXT, host TEXT, type TEXT, enabled BOOLEAN, parent_id INTEGER, show BOOLEAN)');
DB::statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, is_admin BOOLEAN, is_staff BOOLEAN, telegram_id INTEGER)');
DB::statement('CREATE TABLE v2_settings (id INTEGER PRIMARY KEY, name TEXT UNIQUE, value TEXT, created_at TEXT, updated_at TEXT)');
DB::statement('CREATE TABLE v2_subscribe_templates (name TEXT, content TEXT)');
DB::table('v2_settings')->insert(['name' => 'storefront_pricing_currency', 'value' => 'USD']);
DB::table('v2_user')->insert(['is_admin' => 1, 'is_staff' => 0, 'telegram_id' => 123]);
DB::table('v2_server')->insert([
    ['id' => 1, 'name' => 'Smoke Node', 'host' => 'node.test', 'type' => 'vless', 'enabled' => 1, 'parent_id' => 0, 'show' => 1],
    ['id' => 2, 'name' => 'Alias', 'host' => 'alias.test', 'type' => 'vless', 'enabled' => 1, 'parent_id' => 1, 'show' => 1],
    ['id' => 3, 'name' => 'Disabled', 'host' => 'disabled.test', 'type' => 'vless', 'enabled' => 0, 'parent_id' => null, 'show' => 1],
]);
Queue::fake();
$heartbeat = CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', 1);
$controller = app(ConfigController::class);
$fetch = static function () use ($controller) {
    $response = $controller->fetch(Request::create('/', 'GET', ['key' => 'telegram']));
    return $response->getData(true)['data']['telegram'];
};
$save = static function (array $settings) use ($controller) {
    $request = ConfigSave::create('/', 'POST', $settings);
    $request->setValidator(validator($settings, $request->rules()));
    $controller->save($request);
};
assert($fetch()['server_status_alerts_enabled'] === false);
assert($fetch()['server_status_check_interval'] === 10);
assert($fetch()['server_status_push_threshold'] === 12);
assert(validator(['server_status_push_threshold' => 0], ConfigSave::RULES)->fails());
assert(validator(['server_status_check_interval' => ''], ConfigSave::RULES)->fails());
$save(['telegram_bot_enable' => false, 'telegram_bot_token' => 'smoke-token']);

$start = Carbon::parse('2026-01-01T00:00:00Z');
$check = static function (int $minute, bool $online, int $sent) use ($start, $heartbeat) {
    Carbon::setTestNow($start->copy()->addMinutes($minute));
    $online ? Cache::forever($heartbeat, time()) : Cache::forget($heartbeat);
    assert(Artisan::call('check:server') === 0);
    assert(Queue::pushed(SendTelegramJob::class)->count() === $sent);
};
$save(['server_status_push_threshold' => 1]);
$check(-20, false, 0);
$check(-10, false, 0);
$save(['server_status_alerts_enabled' => true, 'server_status_push_threshold' => 12]);
$check(0, true, 0);
foreach (range(1, 11) as $i) {
    $check($i * 10, false, 0);
    $check($i * 10 + 1, false, 0);
}
$check(120, true, 0);
foreach (range(13, 23) as $i) {
    $check($i * 10, false, 0);
}
$check(240, false, 1);
$check(240, false, 1);
$check(250, false, 1);
foreach (range(26, 36) as $i) {
    $check($i * 10, true, 1);
}
$check(370, true, 2);
$check(380, true, 2);
$messages = Queue::pushed(SendTelegramJob::class)->map(fn ($job) => (new ReflectionProperty($job, 'text'))->getValue($job));
assert(str_contains($messages[0], '节点失联通知') && str_contains($messages[0], 'Smoke Node'));
assert(str_contains($messages[1], '节点恢复通知') && str_contains($messages[1], 'Smoke Node'));

$save(['server_status_check_interval' => 3, 'server_status_push_threshold' => 2]);
assert($fetch()['server_status_check_interval'] === 3);
assert($fetch()['server_status_push_threshold'] === 2);
$check(383, false, 2);
$check(389, false, 2); // The missed 386 sample breaks the streak.
$check(392, false, 3);
assert(TelegramService::groupTarget('https://t.me/example_status') === '@example_status');
assert(TelegramService::groupTarget('https://t.me/c/123456789/8?single') === -1000123456789);
assert(validator(['telegram_discuss_link' => 'https://t.me/+secret'], ConfigSave::RULES)->fails());
assert(validator(['telegram_discuss_link' => 'https://example.test/status'], ConfigSave::RULES)->fails());
$save(['telegram_discuss_link' => 'https://t.me/example_status']);
assert($fetch()['telegram_discuss_link'] === 'https://t.me/example_status');
$check(395, true, 3);
$check(398, true, 5);
$job = Queue::pushed(SendTelegramJob::class)[4];
$text = (new ReflectionProperty($job, 'text'))->getValue($job);
assert(str_contains($text, '恢复') && str_contains($text, 'Smoke Node') && !str_contains($text, 'node.test'));
Http::preventStrayRequests();
Http::fake(['*getChat*' => Http::sequence()->push(['ok' => true, 'result' => ['type' => 'channel', 'id' => -1000123456789]])->push(['ok' => true, 'result' => ['type' => 'supergroup', 'id' => -1000123456790]])->push(['ok' => true, 'result' => ['type' => 'private', 'id' => 123]]), '*sendMessage*' => Http::response(['ok' => true])]);
$job->handle();
assert(Http::recorded(fn ($request) => str_contains($request->url(), '/sendMessage') && (int) $request['chat_id'] === -1000123456789)->count() === 1);

$job->handle();
assert(Http::recorded(fn ($request) => str_contains($request->url(), '/sendMessage') && (int) $request['chat_id'] === -1000123456790)->count() === 1);
try {
    $job->handle();
    assert(false, 'A private chat must not receive a group notification');
} catch (RuntimeException $e) {
    assert(str_contains($e->getMessage(), 'must be a group or channel'));
}
DB::table('v2_server')->where('id', 1)->update(['show' => 0]);
$check(401, false, 5);
$check(404, false, 6);
Carbon::setTestNow();
echo "Node status settings, cadence, offline and recovery notifications passed\n";
