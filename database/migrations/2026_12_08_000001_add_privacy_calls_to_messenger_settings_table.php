<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('messenger_settings', 'privacy_calls')) {
                $table->string('privacy_calls', 16)->default('everybody')->after('privacy_phone');
            }
        });
    }

    public function down(): void
    {
        Schema::table('messenger_settings', function (Blueprint $table) {
            if (Schema::hasColumn('messenger_settings', 'privacy_calls')) {
                $table->dropColumn('privacy_calls');
            }
        });
    }
};
