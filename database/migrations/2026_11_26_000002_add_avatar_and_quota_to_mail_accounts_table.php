<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->string('avatar_path')->nullable()->after('from_name');
            $table->unsignedInteger('quota_mb')->default(1024)->after('avatar_path');
        });
    }

    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->dropColumn(['avatar_path', 'quota_mb']);
        });
    }
};
