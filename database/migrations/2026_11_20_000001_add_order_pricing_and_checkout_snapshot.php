<?php

use App\Models\Order;
use App\Models\Setting;
use App\Support\PricingCurrency;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $cutoff = (int) Setting::where('name', 'usd_pricing_legacy_order_id')->firstOrFail()->value;
        if ($cutoff < 1 || Setting::where('name', 'currency')->firstOrFail()->value !== 'USD'
            || DB::table('v2_order')->whereIn('status', [0, 1])->exists()) {
            throw new RuntimeException('Currency migration requires the USD ledger and no pending orders.');
        }
        if (!Schema::hasColumn('v2_order', 'ledger_currency')) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->char('ledger_currency', 3)->default('USD');
                $table->char('pricing_currency', 3)->default('USD');
                $table->unsignedBigInteger('checkout_amount')->nullable();
                $table->char('checkout_currency', 3)->nullable();
                $table->unsignedInteger('checkout_started_at')->nullable();
            });
        }
        DB::transaction(function () use ($cutoff) {
            DB::table('v2_order')->where('id', '<=', $cutoff)
                ->update(['ledger_currency' => 'CNY', 'pricing_currency' => 'CNY']);
            // Existing daily snapshots were saved before order currency was recorded.
            foreach (DB::table('v2_stat')->where('record_type', 'd')->where(function ($query) {
                $query->where('order_total', '<>', 0)->orWhere('paid_total', '<>', 0);
            })->get(['id', 'record_at']) as $day) {
                $next = strtotime('+1 day', $day->record_at);
                DB::table('v2_stat')->where('id', $day->id)->update([
                    'order_total' => Order::where('created_at', '>=', $day->record_at)
                        ->where('created_at', '<', $next)->sumLedgerTotal(),
                    'paid_total' => Order::where('paid_at', '>=', $day->record_at)
                        ->where('paid_at', '<', $next)->whereNotIn('status', [0, 2])->sumLedgerTotal(),
                ]);
            }
            Setting::firstOrCreate(['name' => PricingCurrency::SETTING], ['value' => 'USD']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Order currency and settlement history cannot be rolled back.');
    }
};
