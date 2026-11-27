<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->string('username')->nullable()->after('label');
            $table->text('password')->nullable()->after('username');
            $table->string('from_name')->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->dropColumn(['username', 'password', 'from_name']);
        });
    }
};
