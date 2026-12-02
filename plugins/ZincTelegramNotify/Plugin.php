<?php

namespace Plugin\ZincTelegramNotify;

use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class Plugin extends AbstractPlugin
{
    private const TABLE = 'zinc_telegram_subscriptions';

    public static function link(Request $request)
    {
        abort_unless(admin_setting('zinc_notify_bot_token') && admin_setting('zinc_notify_webhook_secret'), 404);
        $user = $request->user('sanctum');
        $code = Str::random(40);
        Cache::put('zinc-notify:link:' . $code, (int) $user->id, now()->addMinutes(5));

        return response()->json(['data' => [
            'url' => 'https://t.me/ZincNetNotifyBot?start=' . $code,
        ]])->header('Cache-Control', 'no-store');
    }

    public static function webhook(Request $request)
    {
        $secret = (string) admin_setting('zinc_notify_webhook_secret', '');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $chat = $request->input('message.chat.id');
        $sender = $request->input('message.from.id');
        $text = $request->input('message.text');
        if ($request->input('message.chat.type') !== 'private' || !is_int($chat) || $chat <= 0 || $chat !== $sender || !is_string($text)) {
            return response()->noContent();
        }

        $reply = '请登录 ZINC NET，在账号设置里生成订阅通知绑定链接。';
        if ($text === '/stop') {
            DB::table(self::TABLE)->where('chat_id', $chat)->delete();
            $reply = '已停止订阅到期提醒。';
        } elseif (preg_match('/\A\/start ([A-Za-z0-9]{40})\z/', $text, $matches)) {
            $key = 'zinc-notify:link:' . $matches[1];
            $reply = Cache::lock($key . ':lock', 10)->block(3, function () use ($key, $chat) {
                $userId = Cache::pull($key);
                if (!$userId || !User::whereKey($userId)->exists()) {
                    return '绑定链接已过期或已使用。请在 ZINC NET 重新生成。';
                }

                DB::transaction(function () use ($userId, $chat) {
                    DB::table(self::TABLE)->where('chat_id', $chat)->where('user_id', '!=', $userId)->delete();
                    DB::table(self::TABLE)->upsert([['user_id' => $userId, 'chat_id' => $chat]], ['user_id'], ['chat_id']);
                });

                return '已开启 ZINC NET 订阅到期提醒。发送 /stop 可以关闭。';
            });
        }

        self::send($chat, $reply);

        return response()->noContent();
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call([self::class, 'sendExpiryReminders'])
            ->name('zinc-telegram-subscription-expiry')->hourly()->onOneServer()->withoutOverlapping(60);
    }

    public static function sendExpiryReminders(): void
    {
        if (!admin_setting('zinc_notify_bot_token')) {
            return;
        }

        $now = time();
        $users = (new User())->getTable();
        DB::table(self::TABLE . ' as subscriptions')
            ->join($users . ' as users', 'users.id', '=', 'subscriptions.user_id')
            ->where('users.banned', 0)
            ->whereBetween('users.expired_at', [$now + 1, $now + 86400])
            ->where(function ($query) {
                $query->whereNull('subscriptions.last_expiry_sent')
                    ->orWhereColumn('subscriptions.last_expiry_sent', '!=', 'users.expired_at');
            })
            ->select('subscriptions.user_id', 'subscriptions.chat_id', 'users.expired_at')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    $expiry = \Carbon\Carbon::createFromTimestamp((int) $row->expired_at, 'Asia/Shanghai')->format('m-d H:i');
                    if (self::send((int) $row->chat_id, "你的 ZINC NET 订阅将于 {$expiry}（北京时间）到期。请登录 ZINC NET 查看或续费。")) {
                        DB::table(self::TABLE)->where('user_id', $row->user_id)->where('chat_id', $row->chat_id)
                            ->update(['last_expiry_sent' => $row->expired_at]);
                    }
                }
            }, 'subscriptions.user_id', 'user_id');
    }

    private static function send(int $chat, string $text): bool
    {
        $token = (string) admin_setting('zinc_notify_bot_token', '');
        if ($token === '') {
            return false;
        }
        try {
            $response = Http::timeout(8)->post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                'chat_id' => $chat,
                'text' => $text,
            ]);

            return $response->successful() && $response->json('ok') === true;
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return false;
        }
    }
}
