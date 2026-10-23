<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courses') && ! Schema::hasColumn('courses', 'delete_status')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->string('delete_status', 32)->default('none')->index();
            });
        }

        if (Schema::hasTable('episodes') && ! Schema::hasColumn('episodes', 'publish_status')) {
            Schema::table('episodes', function (Blueprint $table) {
                $table->string('publish_status', 32)->default('draft')->index();
            });

            DB::table('episodes')->where('publish', true)->update(['publish_status' => 'published']);
            DB::table('episodes')->where('publish', false)->update(['publish_status' => 'draft']);
        }

        if (! Schema::hasTable('episode_publish_reviews')) {
            Schema::create('episode_publish_reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('episode_id')->constrained('episodes')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 32);
                $table->string('status_from', 32)->nullable();
                $table->string('status_to', 32);
                $table->text('comment')->nullable();
                $table->timestamps();

                $table->index(['episode_id', 'created_at']);
                $table->index(['action', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('episode_publish_reviews');

        if (Schema::hasTable('episodes') && Schema::hasColumn('episodes', 'publish_status')) {
            Schema::table('episodes', function (Blueprint $table) {
                $table->dropColumn('publish_status');
            });
        }

        if (Schema::hasTable('courses') && Schema::hasColumn('courses', 'delete_status')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('delete_status');
            });
        }
    }
};
