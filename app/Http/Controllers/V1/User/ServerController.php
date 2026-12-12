<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\NodeResource;
use App\Models\Order;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Models\StatServer;
use App\Models\User;
use App\Services\OnlineUserService;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    public function fetch(Request $request)
    {
        $user = User::find($request->user()->id);
        $servers = [];
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $servers = ServerService::getAvailableServers($user);
        }
        $quotas = ServerMachine::whereIn('id', array_unique(array_column($servers, 'machine_id')))
            ->get()->mapWithKeys(fn ($machine) => [$machine->id => $machine->trafficQuota()]);
        foreach ($servers as &$server) {
            $server['traffic_status'] = $quotas->get($server['machine_id'] ?? 0)['status'] ?? null;
        }
        unset($server);
        $onlineTotal = (new OnlineUserService())->count();
        $eTag = sha1(json_encode([
            'servers' => array_map(static fn ($server) => [
                'cache_key' => $server['cache_key'] ?? null,
                'machine_id' => $server['machine_id'] ?? null,
                'traffic_status' => $server['traffic_status'],
            ], $servers),
            'online_total' => $onlineTotal,
        ]));
        if (strpos($request->header('If-None-Match', ''), $eTag) !== false ) {
            return response(null, 304)->header('Cache-Control', 'private, no-store');
        }
        $data = NodeResource::collection($servers);
        return response([
            'online_total' => $onlineTotal,
            'data' => $data
        ])->header('Cache-Control', 'private, no-store')->header('ETag', "\"{$eTag}\"");
    }

    public function machine(Request $request)
    {
        $params = $request->validate([
            'node_id' => 'required|integer',
            'history_limit' => 'nullable|integer|min:1|max:1440',
            'range_hours' => 'nullable|integer|min:1|max:24',
        ]);

        $user = $request->user();
        if (!$user->plan_id || !(new UserService())->isAvailable($user) || !Order::query()
            ->where('user_id', $user->id)
            ->where('plan_id', $user->plan_id)
            ->where('status', Order::STATUS_COMPLETED)
            ->whereIn('type', [Order::TYPE_NEW_PURCHASE, Order::TYPE_RENEWAL, Order::TYPE_UPGRADE])
            ->where(fn ($query) => $query->where('total_amount', '>', 0)
                ->orWhere('balance_amount', '>', 0)
                ->orWhere('surplus_amount', '>', 0))
            ->exists()) {
            return response(['data' => null])->header('Cache-Control', 'private, no-store');
        }

        $servers = collect(ServerService::getAvailableServers($user));
        $server = $servers->firstWhere('id', (int) $params['node_id']);
        if (!$server) {
            return response(['data' => null])->header('Cache-Control', 'private, no-store');
        }

        $month = now()->startOfMonth();
        $monthlyTraffic = StatServer::where('record_type', 'd')
            ->where('record_at', '>=', $month->timestamp)
            ->where('record_at', '<', $month->copy()->addMonth()->timestamp);
        $nodeTraffic = (clone $monthlyTraffic)->where('server_id', $server['id'])
            ->selectRaw('SUM(u + d) as value')->first()->value;
        $nodeTraffic = ['used_bytes' => $nodeTraffic === null ? null : (int) $nodeTraffic];
        $machine = empty($server['machine_id']) ? null : ServerMachine::find($server['machine_id']);
        if (!$machine) {
            return response(['data' => ['machine' => null, 'node_traffic' => $nodeTraffic]])
                ->header('Cache-Control', 'private, no-store');
        }

        $quota = $machine->trafficQuota();
        $relatedNodes = $servers
            ->filter(static fn ($item) => (int) ($item['machine_id'] ?? 0) === (int) $machine->id)
            ->map(static fn ($item) => [
                'id' => $item['id'],
                'machine_id' => $item['machine_id'] ?? null,
                'name' => $item['name'],
                'type' => $item['type'],
                'rate' => $item['rate'],
                'is_online' => $item['is_online'],
                'traffic_status' => $quota['status'] ?? null,
                'online' => $item['online'] ?? null,
            ])
            ->values();
        $query = ServerMachineLoadHistory::query()
            ->where('machine_id', $machine->id);

        if (!empty($params['range_hours'])) {
            $query->where('recorded_at', '>=', now()->subHours((int) $params['range_hours'])->timestamp);
        }

        $history = $query
            ->orderByDesc('recorded_at')
            ->limit((int) ($params['history_limit'] ?? 60))
            ->get([
                'cpu',
                'mem_total',
                'mem_used',
                'disk_total',
                'disk_used',
                'net_in_speed',
                'net_out_speed',
                'recorded_at',
            ])
            ->reverse()
            ->values();

        return response([
            'data' => [
                'node_traffic' => $nodeTraffic,
                'machine' => [
                    'id' => $machine->id,
                    'name' => $machine->name,
                    'is_active' => (bool) $machine->is_active,
                    'last_seen_at' => $machine->last_seen_at,
                    'load_status' => $machine->load_status,
                    'traffic_quota' => $quota,
                ],
                'history' => $history,
                'related_nodes' => $relatedNodes,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
