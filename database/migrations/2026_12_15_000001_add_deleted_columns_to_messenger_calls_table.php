<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messenger_calls', function (Blueprint $table) {
            if (! Schema::hasColumn('messenger_calls', 'deleted_by_caller_at')) {
                $table->timestamp('deleted_by_caller_at')->nullable()->after('end_reason');
            }
            if (! Schema::hasColumn('messenger_calls', 'deleted_by_callee_at')) {
                $table->timestamp('deleted_by_callee_at')->nullable()->after('deleted_by_caller_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('messenger_calls', function (Blueprint $table) {
            $cols = array_values(array_filter([
                Schema::hasColumn('messenger_calls', 'deleted_by_caller_at') ? 'deleted_by_caller_at' : null,
                Schema::hasColumn('messenger_calls', 'deleted_by_callee_at') ? 'deleted_by_callee_at' : null,
            ]));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
