<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->char('google_subject', 64)->nullable()->unique();
            $table->unsignedBigInteger('google_binding_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropUnique(['google_subject']);
            $table->dropColumn(['google_subject', 'google_binding_version']);
        });
    }
};
