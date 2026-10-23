<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permission_routes') || ! Schema::hasTable('permissions')) {
            return;
        }

        $routeName = 'api.admin.course.publish.unpublish';
        $keep = [
            'courses.publish.approve',
            'courses.publish.approve.own',
            'courses.publish.approve.any',
            'courses.publish',
            'courses.publish.any',
        ];
        $keepIds = DB::table('permissions')->whereIn('name', $keep)->pluck('id');

        DB::table('permission_routes')->where('route_name', $routeName)->delete();

        $now = now();
        $rows = $keepIds->map(fn ($id) => [
            'permission_id' => $id,
            'route_name' => $routeName,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($rows !== []) {
            DB::table('permission_routes')->upsert($rows, ['permission_id', 'route_name'], ['updated_at']);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permission_routes') || ! Schema::hasTable('permissions')) {
            return;
        }

        $routeName = 'api.admin.course.publish.unpublish';
        $restore = [
            'courses.unpublish',
            'courses.unpublish.own',
            'courses.unpublish.any',
            'courses.publish',
            'courses.publish.any',
            'courses.publish.approve',
            'courses.publish.approve.any',
        ];
        $ids = DB::table('permissions')->whereIn('name', $restore)->pluck('id');

        DB::table('permission_routes')->where('route_name', $routeName)->delete();

        $now = now();
        $rows = $ids->map(fn ($id) => [
            'permission_id' => $id,
            'route_name' => $routeName,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($rows !== []) {
            DB::table('permission_routes')->upsert($rows, ['permission_id', 'route_name'], ['updated_at']);
        }
    }
};
