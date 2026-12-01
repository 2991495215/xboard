<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->json('traffic_settings')->nullable();
            $table->json('traffic_counters')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_server_machine', fn (Blueprint $table) => $table->dropColumn(['traffic_settings', 'traffic_counters']));
    }
};
