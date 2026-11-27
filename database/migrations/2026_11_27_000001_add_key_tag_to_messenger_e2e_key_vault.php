<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allow multiple alternate keys per (user_id, conversation_id, key_version) in
 * messenger_e2e_key_vault so concurrent kid=1 mints never overwrite each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('messenger_e2e_key_vault')) {
            return;
        }

        Schema::table('messenger_e2e_key_vault', function (Blueprint $table) {
            if (! Schema::hasColumn('messenger_e2e_key_vault', 'key_tag')) {
                $table->string('key_tag', 32)->default('default')->after('key_version');
            }
        });

        Schema::table('messenger_e2e_key_vault', function (Blueprint $table) {
            $table->dropUnique('e2e_vault_user_conv_kid');
            $table->unique(['user_id', 'conversation_id', 'key_version', 'key_tag'], 'e2e_vault_user_conv_kid_tag');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('messenger_e2e_key_vault')) {
            return;
        }

        Schema::table('messenger_e2e_key_vault', function (Blueprint $table) {
            $table->dropUnique('e2e_vault_user_conv_kid_tag');
            $table->unique(['user_id', 'conversation_id', 'key_version'], 'e2e_vault_user_conv_kid');
            if (Schema::hasColumn('messenger_e2e_key_vault', 'key_tag')) {
                $table->dropColumn('key_tag');
            }
        });
    }
};
