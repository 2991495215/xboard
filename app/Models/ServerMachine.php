<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;

/**
 * App\Models\ServerMachine
 *
 * @property int $id
 * @property string $name 机器名称
 * @property string $token 认证 Token
 * @property string|null $notes 备注
 * @property bool $is_active 是否启用
 * @property int|null $last_seen_at 最后心跳时间
 * @property array|null $load_status 负载状态
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 *
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Server> $servers 关联的节点
 */
class ServerMachine extends Model
{
    protected $table = 'v2_server_machine';

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'last_seen_at' => 'integer',
        'load_status' => 'array',
        'traffic_settings' => 'array',
        'traffic_counters' => 'array',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    protected $hidden = ['token', 'traffic_counters'];

    public function trafficSettings(): array
    {
        return ($this->traffic_settings ?? []) + [
            'limit_gib' => 0, 'reset_day' => 1, 'reset_time' => '00:00',
            'warning_percent' => 5, 'mode' => 'total',
        ];
    }

    private function trafficCycle(int $at): int
    {
        return $this->trafficBoundary($at)?->timestamp ?? 0;
    }

    public function nextTrafficResetDate(): ?string
    {
        return $this->trafficBoundary(now()->timestamp, true)?->toDateString();
    }

    private function trafficBoundary(int $at, bool $next = false): ?CarbonImmutable
    {
        $settings = $this->trafficSettings();
        if ((int) $settings['reset_day'] === 0) {
            return null;
        }
        $now = CarbonImmutable::createFromTimestamp($at, config('app.timezone'));
        [$hour, $minute] = array_map('intval', explode(':', $settings['reset_time']));
        $boundary = fn (CarbonImmutable $month) => $month->startOfMonth()
            ->day(min($settings['reset_day'], $month->daysInMonth))->setTime($hour, $minute);
        $start = $boundary($now);
        if ($next) {
            return $now->lt($start) ? $start : $boundary($now->startOfMonth()->addMonth());
        }
        return $now->lt($start) ? $boundary($now->startOfMonth()->subMonth()) : $start;
    }

    public function recordTraffic(int $rx, int $tx, int $at): void
    {
        $old = $this->traffic_counters;
        $cycle = $this->trafficCycle($at);
        if ($old && $at < $old['at']) {
            return;
        }
        $sameCycle = $old && $old['cycle'] === $cycle;
        // shortcut: a report spanning the reset becomes the new baseline; finer attribution needs more samples.
        $this->traffic_counters = [
            'at' => $at, 'cycle' => $cycle, 'rx' => $rx, 'tx' => $tx,
            'rx_used' => $sameCycle ? $old['rx_used'] + ($rx >= $old['rx'] ? $rx - $old['rx'] : 0) : 0,
            'tx_used' => $sameCycle ? $old['tx_used'] + ($tx >= $old['tx'] ? $tx - $old['tx'] : 0) : 0,
        ];
    }

    public function trafficQuota(): array
    {
        $settings = $this->trafficSettings();
        $limit = $settings['limit_gib'] > 0 ? max(1, (int) round($settings['limit_gib'] * 1073741824)) : 0;
        $counters = $this->traffic_counters;
        $known = $counters && $counters['cycle'] === $this->trafficCycle(now()->timestamp);
        $used = $known ? match ($settings['mode']) {
            'dl' => $counters['rx_used'],
            'ul' => $counters['tx_used'],
            'max' => max($counters['rx_used'], $counters['tx_used']),
            default => $counters['rx_used'] + $counters['tx_used'],
        } : null;
        $exhausted = $limit > 0 && $used !== null && $used >= $limit;
        return [
            'used_bytes' => $used,
            'limit_bytes' => $limit,
            'status' => $exhausted ? 'exhausted' : (
                $limit > 0 && $used !== null && ($limit - $used) * 100 < $limit * $settings['warning_percent']
                    ? 'low' : null
            ),
        ];
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class, 'machine_id');
    }

    public function loadHistory(): HasMany
    {
        return $this->hasMany(ServerMachineLoadHistory::class, 'machine_id');
    }

    /**
     * 生成新的随机 Token
     */
    public static function generateToken(): string
    {
        return Str::random(32);
    }

    /**
     * 更新最后心跳时间
     */
    public function updateHeartbeat(): bool
    {
        return $this->forceFill(['last_seen_at' => now()->timestamp])->save();
    }
}

