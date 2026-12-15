<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_user', function (Blueprint $table) {
            if (! Schema::hasColumn('conversation_user', 'pinned_at')) {
                $table->timestamp('pinned_at')->nullable()->after('archived_at');
            }
            if (! Schema::hasColumn('conversation_user', 'marked_unread')) {
                $table->boolean('marked_unread')->default(false)->after('pinned_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('conversation_user', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('conversation_user', 'pinned_at')) {
                $cols[] = 'pinned_at';
            }
            if (Schema::hasColumn('conversation_user', 'marked_unread')) {
                $cols[] = 'marked_unread';
            }
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
