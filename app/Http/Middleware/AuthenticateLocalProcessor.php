<?php

namespace App\Http\Middleware;

use App\Services\LocalProcessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the desktop app's scoped JWT into the task it may act on.
 *
 * The token is the only credential the app holds: no session, no sanctum guard,
 * no DB or FTP access.
 */
class AuthenticateLocalProcessor
{
    public function __construct(private LocalProcessService $local)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken() ?: (string) $request->query('access_token', '');

        if ($token === '') {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $task = $this->local->taskFromToken($token);

        if (! $task) {
            return response()->json(['message' => 'Invalid or expired token'], 401);
        }

        if ($task->status === \App\Models\LocalProcessTask::STATUS_CANCELLED) {
            return response()->json(['message' => 'پردازش توسط مدیر لغو شد.'], 409);
        }

        $request->attributes->set('localProcessTask', $task);

        return $next($request);
    }
}
