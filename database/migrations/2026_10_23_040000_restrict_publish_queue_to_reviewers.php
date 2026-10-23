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

        $ownIds = DB::table('permissions')
            ->whereIn('name', [
                'courses.publish.review.own',
                'courses.publish.request',
                'courses.publish.request.own',
                'courses.publish.request.any',
            ])
            ->pluck('id');

        if ($ownIds->isEmpty()) {
            return;
        }

        DB::table('permission_routes')
            ->whereIn('route_name', [
                'api.admin.course.publish-requests',
                'api.admin.course.publish-requests.count',
            ])
            ->whereIn('permission_id', $ownIds)
            ->delete();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permission_routes') || ! Schema::hasTable('permissions')) {
            return;
        }

        $restore = DB::table('permissions')
            ->whereIn('name', ['courses.publish.review.own'])
            ->pluck('id');

        $now = now();
        $rows = [];
        foreach ($restore as $id) {
            foreach (['api.admin.course.publish-requests', 'api.admin.course.publish-requests.count'] as $routeName) {
                $rows[] = [
                    'permission_id' => $id,
                    'route_name' => $routeName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('permission_routes')->upsert($rows, ['permission_id', 'route_name'], ['updated_at']);
        }
    }
};
