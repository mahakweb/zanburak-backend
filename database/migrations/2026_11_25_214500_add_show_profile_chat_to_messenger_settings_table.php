<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('messenger_settings', 'show_profile_chat')) {
            Schema::table('messenger_settings', function (Blueprint $table) {
                $table->boolean('show_profile_chat')->default(true)->after('show_email');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('messenger_settings', 'show_profile_chat')) {
            Schema::table('messenger_settings', function (Blueprint $table) {
                $table->dropColumn('show_profile_chat');
            });
        }
    }
};
