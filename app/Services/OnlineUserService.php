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

    /** @return array<int, int|null> Unique IPs per account, or null for connections without device reports. */
    private function snapshot(): array
    {
        return Cache::remember('online:device-counts:v1', 15, static function () {
            $connectionKeys = Redis::connection('cache')->keys('*USER_ONLINE_CONN_*');
            $deviceIds = self::extractUserIds(Redis::keys('user_devices:*'));
            $counts = array_map('count', app(DeviceStateService::class)->getUsersDevices($deviceIds));
            $keys = [];
            foreach ($connectionKeys as $key) {
                if (preg_match('/(USER_ONLINE_CONN_.+_\d+_(\d+))$/', $key, $match)) {
                    $keys[$match[1]] = (int) $match[2];
                }
            }
            foreach (array_chunk(array_keys($keys), 200) as $batch) {
                foreach (Cache::many($batch) as $key => $value) {
                    if ((int) $value > 0 && !isset($counts[$keys[$key]])) {
                        $counts[$keys[$key]] = null;
                    }
                }
            }
            return $counts;
        });
    }

    public function devicesFor(int $userId): ?int
    {
        $counts = $this->snapshot();
        return array_key_exists($userId, $counts) ? $counts[$userId] : 0;
    }

    public function totals(): array
    {
        $counts = $this->snapshot();
        $partial = in_array(null, $counts, true);
        $reported = array_sum($counts);
        return [
            'online_total' => count($counts),
            'online_devices' => $partial && !$reported ? null : $reported,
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
