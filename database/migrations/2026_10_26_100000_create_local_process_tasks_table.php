<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A local processing task hands an already-uploaded raw video to the desktop app
 * (zanburak-video://) instead of the server FFmpeg queue.
 *
 * The row carries everything the app needs (profile, watermark, remote paths) so
 * the desktop app never needs DB or FTP credentials — only a scoped JWT.
 *
 * Note: an earlier, orphaned version of this table existed on some databases
 * (no matching migration file in the repo). The upgrade path below adds the
 * columns the app contract needs instead of failing on "table already exists".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('local_process_tasks')) {
            Schema::create('local_process_tasks', function (Blueprint $table) {
                $table->id();
                $table->uuid('public_id')->unique();
                $table->foreignId('video_id')->index();
                $table->foreignId('user_id')->nullable()->index();

                // pending -> claimed -> processing -> completed | failed | expired | cancelled
                $table->string('status', 32)->default('pending')->index();
                $table->string('phase', 32)->nullable();
                $table->unsignedTinyInteger('encode_progress')->nullable();
                $table->unsignedTinyInteger('upload_progress')->nullable();
                $table->text('error_message')->nullable();

                $table->string('storage_disk', 16)->default('dl');
                $table->string('source_disk', 16)->default('media');
                $table->string('source_path');
                $table->string('source_filename')->nullable();
                $table->string('title')->nullable();
                $table->string('course_title')->nullable();

                $table->json('options')->nullable();
                $table->json('remote_paths')->nullable();

                $table->string('bundle_token', 64)->nullable();
                $table->unsignedInteger('bundle_total_chunks')->nullable();
                $table->unsignedInteger('bundle_received_chunks')->default(0);

                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });

            return;
        }

        foreach ([
            'storage_disk' => 'string',
            'source_disk' => 'string',
            'source_path' => 'string',
            'source_filename' => 'string',
            'title' => 'string',
            'course_title' => 'string',
            'phase' => 'string',
            'encode_progress' => 'unsignedTinyInteger',
            'upload_progress' => 'unsignedTinyInteger',
            'remote_paths' => 'json',
            'bundle_token' => 'string',
            'bundle_total_chunks' => 'unsignedInteger',
            'bundle_received_chunks' => 'unsignedInteger',
            'expires_at' => 'timestamp',
        ] as $column => $type) {
            if (Schema::hasColumn('local_process_tasks', $column)) {
                continue;
            }

            Schema::table('local_process_tasks', function (Blueprint $table) use ($column, $type) {
                $definition = $table->{$type}($column);
                $definition->nullable();
            });
        }

        // Values the legacy rows never had; the start() flow always sets them.
        \Illuminate\Support\Facades\DB::table('local_process_tasks')
            ->whereNull('storage_disk')
            ->update(['storage_disk' => 'dl']);
        \Illuminate\Support\Facades\DB::table('local_process_tasks')
            ->whereNull('source_disk')
            ->update(['source_disk' => 'media']);
    }

    public function down(): void
    {
        Schema::dropIfExists('local_process_tasks');
    }
};
