<?php

namespace App\Console\Commands;

use App\Jobs\SendTelegramJob;
use App\Models\Server;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CheckServer extends Command
{
    public const DEFAULT_INTERVAL = 10;
    public const DEFAULT_THRESHOLD = 12;

    protected $signature = 'check:server';
    protected $description = '检查节点失联和恢复，连续达到阈值后推送 Telegram';

    public function handle(TelegramService $telegram): void
    {
        if (!admin_setting('server_status_alerts_enabled', false) || blank(admin_setting('telegram_bot_token'))) {
            return;
        }

        Cache::lock('server-status-notifications:check', 120)->get(function () use ($telegram) {
            $this->checkStatus($telegram);
        });
    }

    private function checkStatus(TelegramService $telegram): void
    {
        $interval = (int) admin_setting('server_status_check_interval', self::DEFAULT_INTERVAL);
        $threshold = (int) admin_setting('server_status_push_threshold', self::DEFAULT_THRESHOLD);
        $minute = intdiv(now()->timestamp, 60);
        $key = 'server-status-notifications:v1';
        $state = Cache::get($key, []);
        $elapsed = $minute - ($state['minute'] ?? 0);
        if ($elapsed < $interval) {
            return;
        }

        $sameRun = $elapsed === $interval && ($state['interval'] ?? null) === $interval
            && ($state['threshold'] ?? null) === $threshold;
        $group = TelegramService::groupTarget(admin_setting('telegram_discuss_link'));
        $nodes = [];
        $servers = Server::where('enabled', true)
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhere('parent_id', 0))
            ->orderBy('id')->get();
        foreach ($servers as $server) {
            $previous = $state['nodes'][$server->id] ?? ['offline' => false, 'count' => 0];
            $offline = !$server->is_online;
            $count = $offline === $previous['offline'] ? 0 : ($sameRun ? $previous['count'] : 0) + 1;

            if ($count >= $threshold) {
                try {
                    $telegram->sendMessageWithAdmin(sprintf(
                        "节点%s通知\n----\n节点名称：%s\n节点地址：%s\n",
                        $offline ? '失联' : '恢复',
                        $server->name,
                        $server->host
                    ));
                    if ($group !== null && $server->show) {
                        SendTelegramJob::dispatch($group, sprintf(
                            "ZINC NET 节点%s\n节点：%s",
                            $offline ? '失联' : '恢复',
                            $server->name
                        ), true);
                    }
                    $previous['offline'] = $offline;
                    $count = 0;
                } catch (\Throwable $e) {
                    report($e);
                    $count = $threshold;
                }
            }

            $nodes[$server->id] = ['offline' => $previous['offline'], 'count' => $count];
        }

        Cache::forever($key, compact('minute', 'interval', 'threshold', 'nodes'));
    }
}
