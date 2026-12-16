<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\OnlineUserService;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    public function fetch(Request $request)
    {
        $totals = app(OnlineUserService::class)->totals();
        if ($request->boolean('devices_only')) {
            return response($totals)->header('Cache-Control', 'no-store');
        }

        $servers = Server::where('show', true)
            ->where(function ($query) {
                $query->whereNull('transfer_enable')
                    ->orWhere('transfer_enable', 0)
                    ->orWhereRaw('u + d < transfer_enable');
            })
            ->orderBy('sort', 'ASC')
            ->get()
            ->append(['last_check_at', 'is_online', 'cache_key'])
            ->each(function ($server) {
                $server->rate = $server->getCurrentRate();
            });

        $trafficStatuses = ServerMachine::whereIn('id', $servers->pluck('machine_id')->filter()->unique()->values())
            ->get()->mapWithKeys(fn ($machine) => [$machine->id => $machine->trafficQuota()['status']]);

        // Only publish storefront plan IDs, never private server groups.
        $plans = Plan::where('show', true)->where('sell', true)->pluck('group_id', 'id');
        $planIds = $servers->mapWithKeys(fn ($server) => [
            $server->id => $plans->filter(fn ($group) => in_array((string) $group, $server->group_ids ?? [], true))->keys()->all(),
        ]);

        $eTag = sha1(json_encode([
            'servers' => $servers->map(fn ($server) => [
                $server->cache_key,
                $planIds[$server->id],
                $trafficStatuses->get($server->machine_id ?? 0),
            ]),
            ...$totals,
        ]));
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }

        $data = $servers->map(fn ($server) => [
            'id' => $server->id,
            'plan_ids' => $planIds[$server->id],
            'type' => $server->type,
            'version' => $server->version,
            'name' => $server->name,
            'rate' => $server->rate,
            'tags' => $server->tags,
            'is_online' => $server->is_online,
            'traffic_status' => $trafficStatuses->get($server->machine_id ?? 0),
            'last_check_at' => $server->last_check_at,
        ]);

        return response([
            ...$totals,
            'data' => $data,
        ])->header('ETag', "\"{$eTag}\"");
    }
}
