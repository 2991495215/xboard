<?php

namespace App\Services;

use App\Jobs\SendTelegramJob;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class PaymentMonitor
{
    private const KEY = 'zinc:payments:';

    public static function status(): array
    {
        return [
            'daily' => (bool) admin_setting('payment_reconcile_daily', true),
            'pending' => Cache::has(self::KEY.'request') || Cache::has(self::KEY.'running'),
            'result' => Cache::get(self::KEY.'result'),
            'incident' => Cache::get(self::KEY.'incident'),
            'telegram' => self::adminChat() > 0 && (bool) admin_setting('telegram_bot_token'),
        ];
    }

    private static function adminChat(): int
    {
        return (int) DB::table('v2_user')->where('id', 1)->where('is_admin', true)->value('telegram_id');
    }

    public static function enqueue(string $reason): void
    {
        Cache::add(self::KEY.'request', $reason, 86400);
    }

    public static function callbackFailure(string $method, Request $request, string $stage): void
    {
        try {
            if ($method === 'Waffo' && $request->hasHeader('X-Waffo-Signature')) {
                $trade = $request->json('data.orderMerchantExternalId');
            } elseif ($method === 'Cryptomus' && $request->json('sign')) {
                if (!in_array($request->json('status'), ['paid','paid_over'], true)) return;
                $trade = $request->json('order_id');
            } else {
                return;
            }
            // A failed callback is only a signal. Never trust its amount or payment state.
            $id = is_string($trade) && strlen($trade) <= 64 ? Order::where('trade_no', $trade)->value('id') : null;
            if (!$id || !Cache::add(self::KEY."incident:$method:$id", 1, 1800)) return;
            $message = "$method #$id 回调异常（{$stage}），已安排核对。";
            self::enqueue('callback');
            Cache::put(self::KEY.'incident', ['time'=>time(), 'message'=>$message], 604800);
            self::notify($message);
        } catch (\Throwable $e) {
            Log::warning('Payment callback alert unavailable', ['method'=>$method]);
        }
    }

    public static function notify(string $message): void
    {
        $chat = self::adminChat();
        if ($chat <= 0 || !admin_setting('telegram_bot_token')) throw new \RuntimeException('Missing admin Telegram');
        SendTelegramJob::dispatch($chat, "ZINC NET · 支付提醒\n".mb_substr($message, 0, 1800));
    }

    public static function due(): bool
    {
        if (Cache::has(self::KEY.'running')) return false;
        if (Cache::has(self::KEY.'request')) return true;
        return admin_setting('payment_reconcile_daily', true) && (int) Cache::get(self::KEY.'last', 0) <= time()-86400;
    }

    public static function begin(): void
    {
        Cache::put(self::KEY.'running', Cache::pull(self::KEY.'request', 'daily'), 240);
    }

    public static function finish(array $counts, array $alerts): void
    {
        $reason = Cache::get(self::KEY.'running', 'manual');
        Cache::put(self::KEY.'result', ['time'=>time(), 'reason'=>$reason, 'counts'=>array_count_values($counts),
            'alerts'=>array_slice($alerts, 0, 8)], 2592000);
        Cache::put(self::KEY.'last', time(), 172800);
        Cache::forget(self::KEY.'running');
    }
}
