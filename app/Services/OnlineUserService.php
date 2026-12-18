<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class OnlineUserService
{
    /**
     * Count active accounts across all nodes without double-counting users.
     */
    public function count(): int
    {
        return count($this->snapshot());
    }

    /** @return array<int, int> Distinct IPs per account, or a lower bound without full IP data. */
    public function snapshot(): array
    {
        return $this->summary()['counts'];
    }

    private function summary(): array
    {
        return Cache::remember('online:device-counts:v2', 15, static function () {
            $connectionKeys = Redis::connection('cache')->keys('*USER_ONLINE_CONN_*');
            $deviceIds = self::extractUserIds(Redis::keys('user_devices:*'));
            $counts = array_map('count', app(DeviceStateService::class)->getUsersDevices($deviceIds));
            $keys = [];
            foreach ($connectionKeys as $key) {
                if (preg_match('/(USER_ONLINE_CONN_.+_\d+_(\d+))$/', $key, $match)) {
                    $keys[$match[1]] = (int) $match[2];
                }
            }
            $reported = [];
            foreach (array_chunk(array_keys($keys), 200) as $batch) {
                foreach (Cache::many($batch) as $key => $value) {
                    if ((int) $value > 0) {
                        $reported[$keys[$key]][] = (int) $value;
                    }
                }
            }
            return self::mergeDeviceCounts($counts, $reported);
        });
    }

    /** @param array<int, list<int>> $reported Per-node distinct IP counts from periodic reports. */
    public static function mergeDeviceCounts(array $counts, array $reported): array
    {
        $partial = false;
        foreach ($reported as $userId => $nodes) {
            // The same IP may appear on multiple nodes. Never add counts or renew stale IPs.
            $known = $counts[$userId] ?? 0;
            $largest = max($nodes);
            if ($largest > $known) {
                $counts[$userId] = $largest;
                $partial = true;
            }
        }
        return ['counts' => $counts, 'partial' => $partial];
    }

    public function devicesFor(int $userId): ?int
    {
        $counts = $this->snapshot();
        return array_key_exists($userId, $counts) ? $counts[$userId] : 0;
    }

    public function totals(): array
    {
        ['counts' => $counts, 'partial' => $partial] = $this->summary();
        return [
            'online_total' => count($counts),
            'online_devices' => array_sum($counts),
            'online_devices_partial' => $partial,
        ];
    }

    /**
     * @param iterable<string> $keys
     * @return array<int>
     */
    public static function extractUserIds(iterable $keys): array
    {
        $userIds = [];

        foreach ($keys as $key) {
            if (preg_match('/(?:USER_ONLINE_CONN_.+_|user_devices:)(\d+)$/', $key, $matches)) {
                $userIds[(int) $matches[1]] = true;
            }
        }

        $userIds = array_keys($userIds);
        sort($userIds, SORT_NUMERIC);

        return $userIds;
    }
}
