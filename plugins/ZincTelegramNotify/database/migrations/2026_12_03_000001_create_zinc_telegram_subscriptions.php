<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('zinc_telegram_subscriptions', function (Blueprint $table) {
            $table->unsignedInteger('user_id')->primary();
            $table->unsignedBigInteger('chat_id')->unique();
            $table->unsignedBigInteger('last_expiry_sent')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zinc_telegram_subscriptions');
    }
};
