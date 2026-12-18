<?php

namespace Tests\Unit\Services;

use App\Services\OnlineUserService;
use PHPUnit\Framework\TestCase;

class OnlineUserServiceTest extends TestCase
{
    public function testUnchangedDevicesSurviveIpExpiryWithoutDoubleCountingNodes(): void
    {
        $this->assertSame(['counts' => [20 => 1, 42 => 3], 'partial' => true],
            OnlineUserService::mergeDeviceCounts([], [20 => [1, 1], 42 => [2, 3]]));
    }

    public function testRetainsKnownDistinctIpsAndUsesTheHigherReportedMinimum(): void
    {
        $this->assertSame(['counts' => [7 => 3, 20 => 2], 'partial' => true],
            OnlineUserService::mergeDeviceCounts([7 => 3, 20 => 1], [7 => [2, 2], 20 => [2]]));
    }

    public function testNoFallbackAfterReportsExpire(): void
    {
        $this->assertSame(['counts' => [], 'partial' => false], OnlineUserService::mergeDeviceCounts([], []));
        $this->assertSame(['counts' => [7 => 2], 'partial' => false],
            OnlineUserService::mergeDeviceCounts([7 => 2], [7 => [2]]));
    }

    public function testExtractUserIdsDeduplicatesLegacyAndDeviceKeys(): void
    {
        $keys = [
            'xboard_database_xboard_cacheUSER_ONLINE_CONN_hysteria_12_7',
            'xboard_database_user_devices:7',
            'xboard_database_user_devices:42',
            'xboard_database_xboard_cacheSERVER_HYSTERIA_ONLINE_USER_12',
        ];

        $this->assertSame([7, 42], OnlineUserService::extractUserIds($keys));
    }
}
