<?php

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Requests\Admin\ConfigSave;
use App\Jobs\SendTelegramJob;
use App\Utils\CacheKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array',
    'cache.stores.redis' => ['driver' => 'array'],
]);
DB::statement('CREATE TABLE v2_server (id INTEGER PRIMARY KEY, name TEXT, host TEXT, type TEXT, enabled BOOLEAN, parent_id INTEGER)');
DB::statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, is_admin BOOLEAN, is_staff BOOLEAN, telegram_id INTEGER)');
DB::statement('CREATE TABLE v2_settings (id INTEGER PRIMARY KEY, name TEXT UNIQUE, value TEXT, created_at TEXT, updated_at TEXT)');
DB::statement('CREATE TABLE v2_subscribe_templates (name TEXT, content TEXT)');
DB::table('v2_settings')->insert(['name' => 'storefront_pricing_currency', 'value' => 'USD']);
DB::table('v2_user')->insert(['is_admin' => 1, 'is_staff' => 0, 'telegram_id' => 123]);
DB::table('v2_server')->insert([
    ['id' => 1, 'name' => 'Smoke Node', 'host' => 'node.test', 'type' => 'vless', 'enabled' => 1, 'parent_id' => null],
    ['id' => 2, 'name' => 'Alias', 'host' => 'alias.test', 'type' => 'vless', 'enabled' => 1, 'parent_id' => 1],
    ['id' => 3, 'name' => 'Disabled', 'host' => 'disabled.test', 'type' => 'vless', 'enabled' => 0, 'parent_id' => null],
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
Carbon::setTestNow();
echo "Node status settings, cadence, offline and recovery notifications passed\n";
