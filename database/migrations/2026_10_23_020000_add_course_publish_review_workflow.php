<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courses') && ! Schema::hasColumn('courses', 'publish_status')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->string('publish_status', 32)->default('draft')->index();
            });

            DB::table('courses')->where('publish', true)->update(['publish_status' => 'published']);
            DB::table('courses')->where('publish', false)->update(['publish_status' => 'draft']);
        }

        if (! Schema::hasTable('course_publish_reviews')) {
            Schema::create('course_publish_reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 32);
                $table->string('status_from', 32)->nullable();
                $table->string('status_to', 32);
                $table->text('comment')->nullable();
                $table->timestamps();

                $table->index(['course_id', 'created_at']);
                $table->index(['action', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('course_publish_reviews');

        if (Schema::hasTable('courses') && Schema::hasColumn('courses', 'publish_status')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('publish_status');
            });
        }
    }
};
