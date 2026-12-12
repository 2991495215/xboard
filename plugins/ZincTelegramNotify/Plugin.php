<?php

namespace Plugin\ZincTelegramNotify;

use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\PluginConfigService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class Plugin extends AbstractPlugin
{
    private const TABLE = 'zinc_telegram_subscriptions';

    public static function isTelegramBound(int $chat): bool
    {
        return DB::table(self::TABLE)->where('chat_id', $chat)->exists();
    }

    public static function bindNewAccount(int $userId, int $chat): void
    {
        DB::table(self::TABLE)->insert(['user_id' => $userId, 'chat_id' => $chat]);
    }

    public static function boundTelegramId(int $userId): int
    {
        return (int) DB::table(self::TABLE)->where('user_id', $userId)->value('chat_id');
    }

    public static function replaceTelegramBinding(int $userId, int $previous, int $chat): string
    {
        $key = self::bindingKey($userId);
        return Cache::lock($key . ':lock', 10)->block(3, function () use ($key, $userId, $previous, $chat) {
            try {
                $result = DB::transaction(function () use ($userId, $previous, $chat) {
                    $binding = DB::table(self::TABLE)->where('user_id', $userId)->lockForUpdate()->first();
                    if ((int) ($binding->chat_id ?? 0) !== $previous) return 'changed';
                    self::writeBinding($userId, $binding, $chat);
                    return 'ok';
                }, 3);
                if ($result === 'ok') Cache::forget($key);
                return $result;
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                return 'conflict';
            }
        });
    }

    private static function writeBinding(int $userId, ?object $binding, int $chat): void
    {
        if ((int) ($binding->chat_id ?? 0) === $chat) return;
        if ($binding) {
            DB::table(self::TABLE)->where('user_id', $userId)->update(['chat_id' => $chat, 'last_expiry_sent' => null]);
        } else {
            self::bindNewAccount($userId, $chat);
        }
    }

    private static function loginEnabled(): bool
    {
        return (bool) (admin_setting('telegram_login_enabled', true) && admin_setting('zinc_notify_bot_token') && admin_setting('zinc_notify_webhook_secret'));
    }

    public static function loginStatus(Request $request)
    {
        $official = TelegramAuthorization::enabled($request);
        return response()->json(['data' => ['enabled' => $official || self::loginEnabled(), 'official' => $official]])->header('Cache-Control', 'no-store');
    }

    public static function login(Request $request)
    {
        abort_unless(self::loginEnabled(), 404);
        $code = $request->input('code');
        abort_unless(is_string($code) && preg_match('/\A[A-Fa-f0-9]{12}\z/', $code), 422, 'Invalid or expired Telegram login code.');
        $key = 'zinc-notify:login:' . hash('sha256', strtoupper($code));
        $auth = Cache::lock($key . ':lock', 10)->block(3, function () use ($key) {
            $identity = Cache::pull($key);
            if (!$identity) return null;

            return self::authenticateTelegram($identity['chat'], $identity['user']);
        });
        abort_unless($auth, 422, 'Invalid or expired Telegram login code.');

        return response()->json(['data' => $auth])->header('Cache-Control', 'no-store');
    }

    public static function authenticateTelegram(int $chat, ?int $expectedUser = null): ?array
    {
        return DB::transaction(function () use ($chat, $expectedUser) {
            $binding = DB::table(self::TABLE)->where('chat_id', $chat)->lockForUpdate()->first();
            $userId = (int) ($binding->user_id ?? 0);
            if (!$userId || ($expectedUser !== null && $userId !== $expectedUser)) return null;
            $user = User::whereKey($userId)->where('banned', false)->lockForUpdate()->first();
            return $user ? (new AuthService($user))->generateAuthData('telegram-login') : null;
        });
    }

    private static function sendLoginCode(int $chat): void
    {
        $binding = DB::table(self::TABLE)->where('chat_id', $chat)->first();
        $userId = (int) ($binding->user_id ?? 0);
        if (!$userId || !User::whereKey($userId)->where('banned', false)->exists()) {
            self::send($chat, '此 Telegram 账号没有可登录的绑定。请先在 ZINC NET 个人中心绑定。');
            return;
        }

        $code = strtoupper(bin2hex(random_bytes(6)));
        $key = 'zinc-notify:login:' . hash('sha256', $code);
        Cache::put($key, ['chat' => $chat, 'user' => $userId], now()->addMinutes(5));
        if (!self::send($chat, "ZINC NET 登录验证码：{$code}\n请仅输入到你刚打开的 ZINC NET 登录页面。验证码 5 分钟内有效，不要转发。")) {
            Cache::forget($key);
        }
    }

    private static function bindingKey(int $userId): string
    {
        return 'zinc-notify:user:' . $userId;
    }

    public static function bindingStatus(Request $request)
    {
        $user = $request->user('sanctum');
        abort_if($user->banned, 403);
        return self::bindingResponse((int) $user->id);
    }

    public static function unlink(Request $request)
    {
        $user = $request->user('sanctum');
        abort_unless($user && !$user->banned && $request->header('Origin') === $request->getSchemeAndHttpHost(), 403);
        self::unbind((int) $user->id);
        return self::bindingResponse((int) $user->id);
    }

    private static function bindingResponse(int $userId)
    {
        $chat = DB::table(self::TABLE)->where('user_id', $userId)->value('chat_id');
        return response()->json(['data' => ['linked' => $chat !== null, 'telegram_id' => $chat === null ? null : (string) $chat]])
            ->header('Cache-Control', 'no-store');
    }

    public static function link(Request $request)
    {
        abort_unless(admin_setting('zinc_notify_bot_token') && admin_setting('zinc_notify_webhook_secret'), 404);
        $user = $request->user('sanctum');
        abort_if($user->banned, 403);
        $userId = (int) $user->id;
        $code = Str::random(40);
        $key = self::bindingKey($userId);
        Cache::lock($key . ':lock', 10)->block(3, function () use ($key, $code, $userId) {
            $expires = now()->addMinutes(5);
            Cache::put('zinc-notify:link:' . $code, $userId, $expires);
            Cache::put($key, $code, $expires);
        });

        return response()->json(['data' => [
            'url' => 'https://t.me/ZincNetNotifyBot?start=' . $code,
        ]])->header('Cache-Control', 'no-store');
    }

    public static function manageBinding(Request $request)
    {
        $data = $request->validate(['email' => 'required|email:rfc|max:254', 'action' => 'required|in:status,unbind']);
        $user = User::whereRaw('LOWER(email) = ?', [strtolower($data['email'])])->firstOrFail();
        if ($data['action'] === 'unbind') {
            self::unbind((int) $user->id);
        }
        return self::bindingResponse((int) $user->id);
    }

    private static function unbind(int $userId, ?int $chat = null): bool
    {
        $key = self::bindingKey($userId);
        return Cache::lock($key . ':lock', 10)->block(3, function () use ($key, $userId, $chat) {
            $binding = DB::table(self::TABLE)->where('user_id', $userId);
            if ($chat !== null) {
                $binding->where('chat_id', $chat);
            }
            $deleted = $binding->delete() > 0;
            if ($deleted || $chat === null) {
                Cache::forget($key);
            }
            return $deleted;
        });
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

        if ($text === '/start login' || $text === '/login') {
            if (self::loginEnabled() && Cache::add('zinc-notify:login-rate:' . $chat, true, 5)) {
                self::sendLoginCode($chat);
            }
            return response()->noContent();
        }

        $reply = '请登录 ZINC NET，在个人中心重新生成 Telegram 绑定链接，再点击「开始」。';
        $keyboard = ['remove_keyboard' => true];
        $pending = 'zinc-notify:confirm-unbind:' . $chat;
        if (preg_match('/\A\/start ([A-Za-z0-9]{40})\z/', $text, $matches)) {
            Cache::forget($pending);
            $code = $matches[1];
            $codeKey = 'zinc-notify:link:' . $code;
            $userId = (int) Cache::get($codeKey);
            if ($userId) {
                $key = self::bindingKey($userId);
                $bound = Cache::lock($key . ':lock', 10)->block(3, function () use ($key, $code, $codeKey, $userId, $chat) {
                    if (Cache::get($key) !== $code || !User::whereKey($userId)->where('banned', false)->exists()) {
                        return false;
                    }
                    try {
                        DB::transaction(function () use ($userId, $chat) {
                            $binding = DB::table(self::TABLE)->where('user_id', $userId)->lockForUpdate()->first();
                            self::writeBinding($userId, $binding, $chat);
                        }, 3);
                    } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                        return 'conflict';
                    }
                    Cache::forget($key);
                    Cache::forget($codeKey);
                    return true;
                });
            }
            $reply = match ($bound ?? false) {
                true => '已绑定当前 ZINC NET 账户。此 Telegram 可用于登录、查询订阅和接收到期提醒。',
                'conflict' => '此 Telegram 已绑定其他 ZINC NET 账户。请先解除原绑定，再重试。',
                default => '绑定链接已过期、已使用或已被撤销。请在 ZINC NET 重新生成。',
            };
        }

        $binding = DB::table(self::TABLE)->where('chat_id', $chat)->first();
        $userId = (int) ($binding->user_id ?? 0);
        if ($userId) {
            $templateId = (int) (app(PluginConfigService::class)->getDbConfig('zinc_telegram_notify')['trial_template_id'] ?? 0);
            $rows = [['查询流量', '订阅状态'], ['解除绑定']];
            if ($templateId > 0) {
                array_splice($rows, 1, 0, [['领取个人试用码']]);
            }
            $keyboard = self::menu($rows);
            if ($text === '/stop' || ($text === '确认解除绑定' && Cache::pull($pending) === $userId)) {
                $deleted = self::unbind($userId, $chat);
                $reply = $deleted ? '已解除 Telegram 绑定并停止到期提醒。重新绑定请前往 ZINC NET 个人中心。' : '绑定已变更，请发送 /start 查看当前状态。';
                $keyboard = ['remove_keyboard' => true];
            } elseif ($text === '解除绑定' || $text === '/unbind') {
                Cache::put($pending, $userId, now()->addMinutes(2));
                $reply = '解除绑定后将停止到期提醒，也不能在这里查询流量或订阅。确认解除绑定？';
                $keyboard = self::menu([['确认解除绑定', '取消']]);
            } elseif (!str_starts_with($text, '/start ')) {
                Cache::forget($pending);
                $user = User::whereKey($userId)->where('banned', false)->first();
                $reply = match ($text) {
                    '查询流量', '/traffic' => $user ? self::traffic($user) : '此账户不可查询，请登录 ZINC NET 查看。',
                    '订阅状态', '/status' => $user ? self::status($user) : '此账户不可查询，请登录 ZINC NET 查看。',
                    '领取个人试用码', '获取优惠码', '/trial' => self::claimTrial($userId, $chat, $templateId),
                    '取消' => '已取消，绑定保持不变。',
                    default => '已绑定 ZINC NET 账户。请选择要使用的功能。',
                };
            }
        }

        self::send($chat, $reply, $keyboard);
        return response()->noContent();
    }

    private static function claimTrial(int $userId, int $chat, int $templateId): string
    {
        return Cache::lock(self::bindingKey($userId) . ':lock', 10)->block(3, function () use ($userId, $chat, $templateId) {
            if (!DB::table(self::TABLE)->where('user_id', $userId)->where('chat_id', $chat)->exists()) {
                return '绑定已变更，请发送 /start 查看当前状态。';
            }

            return DB::transaction(function () use ($userId, $templateId) {
                $template = $templateId > 0 ? GiftCardTemplate::whereKey($templateId)->lockForUpdate()->first() : null;
                if (!$template || !$template->isAvailable() || (int) $template->type !== GiftCardTemplate::TYPE_PLAN) {
                    return '当前没有开放的试用活动。';
                }

                $user = User::whereKey($userId)->where('banned', false)->lockForUpdate()->first();
                if (!$user) {
                    return '此账户不可领取。';
                }

                $batch = 'telegram-trial-' . $userId;
                $card = GiftCardCode::where('batch_id', $batch)->first();
                if ($card && $card->usage_count > 0) {
                    return '此前发给你的试用码已兑换。';
                }
                if ($card && (!$card->isAvailable() || (int) $card->template_id !== $templateId)) {
                    return '这个账户此前领取的试用码已停用。';
                }
                if (!$template->checkUserConditions($user) || !$template->checkUsageLimit($user)) {
                    return '当前账户不符合试用条件。已有有效套餐的账户不能兑换。';
                }

                $card ??= GiftCardCode::create([
                    'template_id' => $templateId,
                    'code' => 'TG' . strtoupper(bin2hex(random_bytes(12))),
                    'batch_id' => $batch,
                    'max_usage' => 1,
                ]);

                return "试用礼品卡兑换码：
{$card->code}

请登录 ZINC NET，在个人中心兑换礼品卡。此码仅可兑换一次。";
            }, 3);
        });
    }

    private static function menu(array $rows): array
    {
        return ['keyboard' => $rows, 'resize_keyboard' => true];
    }

    private static function traffic(User $user): string
    {
        $gib = static fn ($bytes) => number_format($bytes / 1073741824, 2) . ' GiB';
        return "当前账户流量\n已用：" . $gib($user->getTotalUsedTraffic())
            . "\n剩余：" . $gib($user->getRemainingTraffic())
            . "\n总量：" . $gib($user->transfer_enable ?? 0);
    }

    private static function status(User $user): string
    {
        if ($user->plan_id === null) {
            return '当前账户没有订阅套餐。';
        }
        $expiry = $user->expired_at === null ? '无固定到期日' : \Carbon\Carbon::createFromTimestamp((int) $user->expired_at, 'Asia/Shanghai')->format('Y-m-d H:i') . '（北京时间）';
        $status = $user->isActive() ? '有效' : '已到期';
        return "当前订阅：{$status}\n到期时间：{$expiry}";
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

    private static function send(int $chat, string $text, ?array $keyboard = null): bool
    {
        $token = (string) admin_setting('zinc_notify_bot_token', '');
        if ($token === '') {
            return false;
        }
        try {
            $response = Http::timeout(8)->post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                'chat_id' => $chat,
                'text' => $text,
                ...($keyboard ? ['reply_markup' => $keyboard] : []),
            ]);

            return $response->successful() && $response->json('ok') === true;
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return false;
        }
    }
}
