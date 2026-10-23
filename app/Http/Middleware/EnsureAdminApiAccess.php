<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureAdminApiAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user() ?: auth('sanctum')->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->is_staff || $user->is_superuser) {
            return $next($request);
        }

        if ($user->permissions()->exists()) {
            return $next($request);
        }

        if ($user->roles()->whereNotIn('roles.name', ['student'])->exists()) {
            return $next($request);
        }

        return response()->json(['message' => 'You are not allowed to access this page'], 403);
    }
}
