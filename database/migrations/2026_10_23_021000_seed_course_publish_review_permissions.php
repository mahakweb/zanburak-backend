<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $now = now();
        $permissions = [
            ['name' => 'courses.publish.request', 'label' => 'درخواست انتشار دوره'],
            ['name' => 'courses.publish.request.own', 'label' => 'درخواست انتشار دوره‌های خود'],
            ['name' => 'courses.publish.request.any', 'label' => 'درخواست انتشار هر دوره‌ای'],
            ['name' => 'courses.publish.approve', 'label' => 'تایید انتشار دوره'],
            ['name' => 'courses.publish.approve.own', 'label' => 'تایید انتشار دوره‌های خود'],
            ['name' => 'courses.publish.approve.any', 'label' => 'تایید انتشار هر دوره‌ای'],
            ['name' => 'courses.publish.reject', 'label' => 'رد انتشار دوره'],
            ['name' => 'courses.publish.reject.own', 'label' => 'رد انتشار دوره‌های خود'],
            ['name' => 'courses.publish.reject.any', 'label' => 'رد انتشار هر دوره‌ای'],
            ['name' => 'courses.publish.review', 'label' => 'مشاهده بررسی انتشار دوره'],
            ['name' => 'courses.publish.review.own', 'label' => 'مشاهده بررسی انتشار دوره‌های خود'],
            ['name' => 'courses.publish.review.any', 'label' => 'مشاهده بررسی انتشار همه دوره‌ها'],
        ];

        DB::table('permissions')->upsert(
            array_map(fn (array $row) => $row + ['created_at' => $now, 'updated_at' => $now], $permissions),
            ['name'],
            ['label', 'updated_at']
        );

        DB::table('roles')->upsert([
            ['name' => 'course_publish_reviewer', 'label' => 'تاییدکننده انتشار دوره', 'created_at' => $now, 'updated_at' => $now],
        ], ['name'], ['label', 'updated_at']);

        $permissionIds = DB::table('permissions')->pluck('id', 'name');
        $roleIds = DB::table('roles')->pluck('id', 'name');

        $roleMap = [
            'teacher' => ['courses.publish.request.own', 'courses.publish.review.own'],
            'course_manager_own' => ['courses.publish.request.own', 'courses.publish.review.own'],
            'course_manager' => ['courses.publish.approve.any', 'courses.publish.reject.any', 'courses.publish.review.any'],
            'course_manager_all' => ['courses.publish.approve.any', 'courses.publish.reject.any', 'courses.publish.review.any', 'courses.unpublish.any'],
            'content_publisher' => ['courses.view.any', 'courses.list.any', 'courses.overview.view.any', 'courses.publish.approve.any', 'courses.publish.reject.any', 'courses.publish.review.any'],
            'course_publish_reviewer' => [
                'dashboard.view',
                'dashboard.view.any',
                'courses.view.any',
                'courses.list.any',
                'courses.overview.view.any',
                'courses.publish.review.any',
                'courses.publish.approve.any',
                'courses.publish.reject.any',
                'courses.publish.any',
                'courses.unpublish.any',
            ],
            'administrator' => array_column($permissions, 'name'),
        ];

        $rows = [];
        foreach ($roleMap as $roleName => $names) {
            if (! isset($roleIds[$roleName])) {
                continue;
            }
            foreach ($names as $name) {
                if (! isset($permissionIds[$name])) {
                    continue;
                }
                $rows[] = [
                    'role_id' => $roleIds[$roleName],
                    'permission_id' => $permissionIds[$name],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('permission_role')->upsert($rows, ['role_id', 'permission_id'], ['updated_at']);
        }

        $removeFrom = ['teacher', 'course_manager_own'];
        $removePerms = ['courses.publish.own', 'courses.unpublish.own'];
        $removeIds = DB::table('permissions')->whereIn('name', $removePerms)->pluck('id');
        foreach ($removeFrom as $roleName) {
            if (! isset($roleIds[$roleName]) || $removeIds->isEmpty()) {
                continue;
            }
            DB::table('permission_role')
                ->where('role_id', $roleIds[$roleName])
                ->whereIn('permission_id', $removeIds)
                ->delete();
        }

        if (! Schema::hasTable('permission_routes')) {
            return;
        }

        $routeMap = [
            'api.admin.course.publish-requests' => ['courses.publish.review', 'courses.publish.review.own', 'courses.publish.review.any', 'courses.publish.approve', 'courses.publish.approve.any', 'courses.publish.reject', 'courses.publish.reject.any'],
            'api.admin.course.publish-requests.count' => ['courses.publish.review', 'courses.publish.review.own', 'courses.publish.review.any', 'courses.publish.approve', 'courses.publish.approve.any', 'courses.publish.reject', 'courses.publish.reject.any'],
            'api.admin.course.publish.request' => ['courses.publish.request', 'courses.publish.request.own', 'courses.publish.request.any'],
            'api.admin.course.publish.cancel' => ['courses.publish.request', 'courses.publish.request.own', 'courses.publish.request.any'],
            'api.admin.course.publish.approve' => ['courses.publish.approve', 'courses.publish.approve.own', 'courses.publish.approve.any', 'courses.publish', 'courses.publish.any'],
            'api.admin.course.publish.reject' => ['courses.publish.reject', 'courses.publish.reject.own', 'courses.publish.reject.any', 'courses.publish.approve', 'courses.publish.approve.any'],
            'api.admin.course.publish.unpublish' => ['courses.unpublish', 'courses.unpublish.own', 'courses.unpublish.any', 'courses.publish', 'courses.publish.any', 'courses.publish.approve', 'courses.publish.approve.any'],
            'api.admin.course.publish.history' => ['courses.view', 'courses.view.own', 'courses.view.any', 'courses.publish.review', 'courses.publish.review.own', 'courses.publish.review.any', 'courses.publish.request.own'],
        ];

        $routeRows = [];
        foreach ($routeMap as $routeName => $names) {
            foreach ($names as $name) {
                if (! isset($permissionIds[$name])) {
                    continue;
                }
                $routeRows[] = [
                    'permission_id' => $permissionIds[$name],
                    'route_name' => $routeName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($routeRows !== []) {
            DB::table('permission_routes')->upsert($routeRows, ['permission_id', 'route_name'], ['updated_at']);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $names = [
            'courses.publish.request',
            'courses.publish.request.own',
            'courses.publish.request.any',
            'courses.publish.approve',
            'courses.publish.approve.own',
            'courses.publish.approve.any',
            'courses.publish.reject',
            'courses.publish.reject.own',
            'courses.publish.reject.any',
            'courses.publish.review',
            'courses.publish.review.own',
            'courses.publish.review.any',
        ];
        $ids = DB::table('permissions')->whereIn('name', $names)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            if (Schema::hasTable('permission_routes')) {
                DB::table('permission_routes')->whereIn('permission_id', $ids)->delete();
            }
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }

        if (Schema::hasTable('permission_routes')) {
            DB::table('permission_routes')->whereIn('route_name', [
                'api.admin.course.publish-requests',
                'api.admin.course.publish-requests.count',
                'api.admin.course.publish.request',
                'api.admin.course.publish.cancel',
                'api.admin.course.publish.approve',
                'api.admin.course.publish.reject',
                'api.admin.course.publish.unpublish',
                'api.admin.course.publish.history',
            ])->delete();
        }
    }
};
