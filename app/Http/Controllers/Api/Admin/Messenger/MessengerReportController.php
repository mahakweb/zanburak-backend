<?php

namespace App\Http\Controllers\Api\Admin\Messenger;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessengerCall;
use App\Models\User;
use App\Support\SqlDialect;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MessengerReportController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'user_id' => 'nullable|integer|min:1',
            'call_type' => 'nullable|in:all,audio,video',
            'call_status' => 'nullable|in:all,ended,missed,rejected,cancelled,failed',
            'direction' => 'nullable|in:all,outgoing,incoming',
        ]);

        [$from, $to, $prevFrom, $prevTo] = $this->resolvePeriod(
            $validated['date_from'] ?? null,
            $validated['date_to'] ?? null
        );

        $userId = isset($validated['user_id']) ? (int) $validated['user_id'] : null;
        $callType = $validated['call_type'] ?? 'all';
        $callStatus = $validated['call_status'] ?? 'all';
        $direction = $validated['direction'] ?? 'all';

        $selectedUser = $userId
            ? User::query()->select(['id', 'first_name', 'last_name', 'username', 'mobile', 'email', 'profile_pic'])->find($userId)
            : null;

        $messagesStats = $this->computeMessageStats($from, $to, $userId);
        $callsStats = $this->computeCallStats($from, $to, $userId, $callType, $callStatus, $direction);
        $conversationsStats = $this->computeConversationStats($from, $to, $userId);
        $usersStats = $this->computeActiveUsersStats($from, $to, $userId);

        $comparison = null;
        if ($prevFrom && $prevTo) {
            $prevMessages = $this->computeMessageStats($prevFrom, $prevTo, $userId);
            $prevCalls = $this->computeCallStats($prevFrom, $prevTo, $userId, $callType, $callStatus, $direction);
            $comparison = [
                'messages_total' => $this->trendPayload($messagesStats['total'], $prevMessages['total']),
                'calls_total' => $this->trendPayload($callsStats['total_calls'], $prevCalls['total_calls']),
                'audio_calls' => $this->trendPayload($callsStats['audio_calls'], $prevCalls['audio_calls']),
                'video_calls' => $this->trendPayload($callsStats['video_calls'], $prevCalls['video_calls']),
                'avg_duration_seconds' => $this->trendPayload($callsStats['avg_duration_seconds'], $prevCalls['avg_duration_seconds']),
                'total_duration_seconds' => $this->trendPayload($callsStats['total_duration_seconds'], $prevCalls['total_duration_seconds']),
            ];
        }

        $dailySeries = $this->computeDailySeries($from, $to, $userId, $callType, $callStatus, $direction);
        $messageTypes = $this->computeMessageTypes($from, $to, $userId);
        $leaderboards = $this->computeCallLeaderboards($from, $to, $callType, $callStatus);
        $topMessageUsers = $this->computeTopMessageUsers($from, $to);

        return response()->json([
            'message' => 'Success',
            'data' => [
                'period' => [
                    'date_from' => $from?->toDateString(),
                    'date_to' => $to?->toDateString(),
                    'all_time' => $from === null && $to === null,
                ],
                'selected_user' => $selectedUser ? $this->formatUser($selectedUser) : null,
                'messages' => $messagesStats,
                'conversations' => $conversationsStats,
                'calls' => $callsStats,
                'users' => $usersStats,
                'comparison' => $comparison,
                'daily_series' => $dailySeries,
                'message_types' => $messageTypes,
                'top_message_users' => $topMessageUsers,
                'top_call_users' => $leaderboards['overall'],
                'top_outgoing_users' => $leaderboards['outgoing'],
                'top_incoming_users' => $leaderboards['incoming'],
            ],
        ]);
    }

    public function calls(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'user_id' => 'nullable|integer|min:1',
            'call_type' => 'nullable|in:all,audio,video',
            'call_status' => 'nullable|in:all,ended,missed,rejected,cancelled,failed',
            'direction' => 'nullable|in:all,outgoing,incoming',
            'q' => 'nullable|string|max:120',
            'sort' => 'nullable|in:newest,oldest,longest',
            'per_page' => 'nullable|integer|min:5|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        [$from, $to] = $this->resolvePeriod(
            $validated['date_from'] ?? null,
            $validated['date_to'] ?? null
        );

        $query = $this->buildFilteredCallsQuery(
            $from,
            $to,
            isset($validated['user_id']) ? (int) $validated['user_id'] : null,
            $validated['call_type'] ?? 'all',
            $validated['call_status'] ?? 'all',
            $validated['direction'] ?? 'all'
        )->with([
            'caller:id,first_name,last_name,username,profile_pic',
            'callee:id,first_name,last_name,username,profile_pic',
        ]);

        $search = trim((string) ($validated['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $likeOp = SqlDialect::isPgsql() ? 'ilike' : 'like';
            $query->where(function ($w) use ($like, $likeOp, $search) {
                $w->whereHas('caller', function ($u) use ($like, $likeOp) {
                    $u->where('first_name', $likeOp, $like)
                        ->orWhere('last_name', $likeOp, $like)
                        ->orWhere('username', $likeOp, $like);
                })->orWhereHas('callee', function ($u) use ($like, $likeOp) {
                    $u->where('first_name', $likeOp, $like)
                        ->orWhere('last_name', $likeOp, $like)
                        ->orWhere('username', $likeOp, $like);
                });
                if (ctype_digit($search)) {
                    $w->orWhere('caller_id', (int) $search)->orWhere('callee_id', (int) $search);
                }
            });
        }

        $sort = $validated['sort'] ?? 'newest';
        if ($sort === 'oldest') {
            $query->orderBy('started_at')->orderBy('id');
        } elseif ($sort === 'longest') {
            $query->orderByDesc('duration_seconds')->orderByDesc('started_at');
        } else {
            $query->orderByDesc('started_at')->orderByDesc('id');
        }

        $perPage = (int) ($validated['per_page'] ?? 15);
        $paginated = $query->paginate($perPage);

        $items = collect($paginated->items())->map(fn (MessengerCall $c) => [
            'id' => (int) $c->id,
            'call_uuid' => $c->call_uuid,
            'conversation_id' => (int) $c->conversation_id,
            'type' => $c->type,
            'status' => $c->status,
            'duration_seconds' => (int) $c->duration_seconds,
            'end_reason' => $c->end_reason,
            'started_at' => $c->started_at?->toIso8601String(),
            'answered_at' => $c->answered_at?->toIso8601String(),
            'ended_at' => $c->ended_at?->toIso8601String(),
            'caller' => $c->caller ? $this->formatUser($c->caller) : null,
            'callee' => $c->callee ? $this->formatUser($c->callee) : null,
        ])->values();

        return response()->json([
            'message' => 'Success',
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $query = User::query()
            ->select(['id', 'first_name', 'last_name', 'username', 'mobile', 'email', 'profile_pic']);

        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
            $likeOp = SqlDialect::isPgsql() ? 'ilike' : 'like';
            $query->where(function ($w) use ($like, $likeOp, $q) {
                $w->where('username', $likeOp, $like)
                    ->orWhere('first_name', $likeOp, $like)
                    ->orWhere('last_name', $likeOp, $like)
                    ->orWhere('mobile', $likeOp, $like)
                    ->orWhere('email', $likeOp, $like);
                if (ctype_digit($q)) {
                    $w->orWhere('id', (int) $q);
                }
            });
        } else {
            $query->orderByDesc('last_seen')->orderByDesc('id');
        }

        $users = $query->limit(25)->get()->map(fn (User $u) => $this->formatUser($u))->values();

        return response()->json([
            'message' => 'Success',
            'data' => $users,
        ]);
    }

    public function export(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'user_id' => 'nullable|integer|min:1',
            'call_type' => 'nullable|in:all,audio,video',
            'call_status' => 'nullable|in:all,ended,missed,rejected,cancelled,failed',
            'direction' => 'nullable|in:all,outgoing,incoming',
        ]);

        [$from, $to] = $this->resolvePeriod(
            $validated['date_from'] ?? null,
            $validated['date_to'] ?? null
        );

        $rows = $this->buildFilteredCallsQuery(
            $from,
            $to,
            isset($validated['user_id']) ? (int) $validated['user_id'] : null,
            $validated['call_type'] ?? 'all',
            $validated['call_status'] ?? 'all',
            $validated['direction'] ?? 'all'
        )
            ->with([
                'caller:id,first_name,last_name,username',
                'callee:id,first_name,last_name,username',
            ])
            ->orderByDesc('started_at')
            ->limit(2000)
            ->get()
            ->map(fn (MessengerCall $c) => [
                'call_uuid' => $c->call_uuid,
                'caller' => $c->caller ? $this->userLabel($c->caller) : (string) $c->caller_id,
                'callee' => $c->callee ? $this->userLabel($c->callee) : (string) $c->callee_id,
                'type' => $c->type,
                'status' => $c->status,
                'duration_seconds' => (int) $c->duration_seconds,
                'started_at' => $c->started_at?->toIso8601String(),
                'ended_at' => $c->ended_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'message' => 'Success',
            'data' => $rows,
        ]);
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon, 2: ?Carbon, 3: ?Carbon}
     */
    private function resolvePeriod(?string $dateFrom, ?string $dateTo): array
    {
        $from = $dateFrom ? Carbon::parse($dateFrom)->startOfDay() : null;
        $to = $dateTo ? Carbon::parse($dateTo)->endOfDay() : null;

        if ($from && ! $to) {
            $to = now()->endOfDay();
        } elseif (! $from && $to) {
            $from = $to->copy()->subDays(29)->startOfDay();
        }

        $prevFrom = null;
        $prevTo = null;
        if ($from && $to && $from->lessThanOrEqualTo($to)) {
            $days = max(1, (int) $from->diffInDays($to) + 1);
            $prevTo = $from->copy()->subSecond();
            $prevFrom = $from->copy()->subDays($days)->startOfDay();
        }

        return [$from, $to, $prevFrom, $prevTo];
    }

    private function buildFilteredCallsQuery(
        ?Carbon $from,
        ?Carbon $to,
        ?int $userId,
        string $callType,
        string $callStatus,
        string $direction
    ) {
        $q = MessengerCall::query();

        if ($from && $to) {
            $q->whereBetween('started_at', [$from, $to]);
        }
        if ($userId !== null) {
            if ($direction === 'outgoing') {
                $q->where('caller_id', $userId);
            } elseif ($direction === 'incoming') {
                $q->where('callee_id', $userId);
            } else {
                $q->where(function ($w) use ($userId) {
                    $w->where('caller_id', $userId)->orWhere('callee_id', $userId);
                });
            }
        }
        if ($callType !== 'all') {
            $q->where('type', $callType);
        }
        if ($callStatus !== 'all') {
            $q->where('status', $callStatus);
        }

        return $q;
    }

    /**
     * @return array<string, mixed>
     */
    private function computeMessageStats(?Carbon $from, ?Carbon $to, ?int $userId): array
    {
        $base = Message::query()->whereNull('deleted_at');
        if ($from && $to) {
            $base->whereBetween('created_at', [$from, $to]);
        }
        if ($userId !== null) {
            $base->where('user_id', $userId);
        }

        $agg = (clone $base)->selectRaw("
            COUNT(CASE WHEN type <> 'system' THEN 1 END) AS total_user_messages,
            COUNT(CASE WHEN type = 'system' THEN 1 END) AS system_messages,
            COUNT(CASE WHEN type = 'text' THEN 1 END) AS text_messages,
            COUNT(CASE WHEN type IN ('photo', 'video', 'voice', 'audio', 'file', 'sticker') THEN 1 END) AS media_messages,
            COUNT(DISTINCT CASE WHEN type <> 'system' THEN conversation_id END) AS active_conversations
        ")->first();

        return [
            'total' => (int) ($agg->total_user_messages ?? 0),
            'system' => (int) ($agg->system_messages ?? 0),
            'text' => (int) ($agg->text_messages ?? 0),
            'media' => (int) ($agg->media_messages ?? 0),
            'active_conversations' => (int) ($agg->active_conversations ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function computeConversationStats(?Carbon $from, ?Carbon $to, ?int $userId): array
    {
        if ($userId !== null) {
            $rows = DB::table('conversation_user')
                ->join('conversations', 'conversations.id', '=', 'conversation_user.conversation_id')
                ->where('conversation_user.user_id', $userId)
                ->whereNull('conversation_user.deleted_at')
                ->where('conversation_user.is_active', true)
                ->selectRaw("
                    COUNT(*) AS total,
                    COUNT(CASE WHEN conversations.type = 'private' THEN 1 END) AS private_count,
                    COUNT(CASE WHEN conversations.type = 'group' THEN 1 END) AS group_count,
                    COUNT(CASE WHEN conversations.type = 'channel' THEN 1 END) AS channel_count
                ")
                ->first();

            return [
                'total' => (int) ($rows->total ?? 0),
                'private' => (int) ($rows->private_count ?? 0),
                'group' => (int) ($rows->group_count ?? 0),
                'channel' => (int) ($rows->channel_count ?? 0),
            ];
        }

        $q = Conversation::query()->where('type', '!=', 'saved');
        if ($from && $to) {
            $q->where(function ($w) use ($from, $to) {
                $w->whereBetween('last_message_at', [$from, $to])
                    ->orWhereBetween('created_at', [$from, $to]);
            });
        }

        $rows = $q->selectRaw("
            COUNT(*) AS total,
            COUNT(CASE WHEN type = 'private' THEN 1 END) AS private_count,
            COUNT(CASE WHEN type = 'group' THEN 1 END) AS group_count,
            COUNT(CASE WHEN type = 'channel' THEN 1 END) AS channel_count
        ")->first();

        return [
            'total' => (int) ($rows->total ?? 0),
            'private' => (int) ($rows->private_count ?? 0),
            'group' => (int) ($rows->group_count ?? 0),
            'channel' => (int) ($rows->channel_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function computeCallStats(
        ?Carbon $from,
        ?Carbon $to,
        ?int $userId,
        string $callType,
        string $callStatus,
        string $direction
    ): array {
        $q = $this->buildFilteredCallsQuery($from, $to, $userId, $callType, $callStatus, $direction);
        $agg = $this->aggregateCallRow($q);

        $out = [
            ...$agg,
            'outgoing' => null,
            'incoming' => null,
        ];

        if ($userId !== null) {
            $outQuery = $this->buildFilteredCallsQuery($from, $to, $userId, $callType, $callStatus, 'outgoing');
            $inQuery = $this->buildFilteredCallsQuery($from, $to, $userId, $callType, $callStatus, 'incoming');
            $out['outgoing'] = $this->aggregateCallRow($outQuery);
            $out['incoming'] = $this->aggregateCallRow($inQuery);
        }

        return $out;
    }

    /**
     * @return array<string, int|float>
     */
    private function aggregateCallRow($query): array
    {
        $agg = (clone $query)->selectRaw("
            COUNT(*) AS total_calls,
            COUNT(CASE WHEN type = 'audio' THEN 1 END) AS audio_calls,
            COUNT(CASE WHEN type = 'video' THEN 1 END) AS video_calls,
            COUNT(CASE WHEN status = 'ended' THEN 1 END) AS ended_calls,
            COUNT(CASE WHEN status = 'missed' THEN 1 END) AS missed_calls,
            COUNT(CASE WHEN status = 'rejected' THEN 1 END) AS rejected_calls,
            COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS cancelled_calls,
            COUNT(CASE WHEN status IN ('failed', 'busy') THEN 1 END) AS failed_calls,
            COUNT(CASE WHEN type = 'audio' AND status = 'ended' THEN 1 END) AS answered_audio_calls,
            COUNT(CASE WHEN type = 'video' AND status = 'ended' THEN 1 END) AS answered_video_calls,
            COALESCE(SUM(CASE WHEN status = 'ended' THEN duration_seconds ELSE 0 END), 0) AS total_duration_seconds,
            COALESCE(SUM(CASE WHEN type = 'audio' AND status = 'ended' THEN duration_seconds ELSE 0 END), 0) AS total_audio_duration_seconds,
            COALESCE(SUM(CASE WHEN type = 'video' AND status = 'ended' THEN duration_seconds ELSE 0 END), 0) AS total_video_duration_seconds,
            COALESCE(MAX(CASE WHEN status = 'ended' THEN duration_seconds ELSE 0 END), 0) AS max_duration_seconds
        ")->first();

        $total = (int) ($agg->total_calls ?? 0);
        $ended = (int) ($agg->ended_calls ?? 0);
        $answeredAudio = (int) ($agg->answered_audio_calls ?? 0);
        $answeredVideo = (int) ($agg->answered_video_calls ?? 0);
        $totalDur = (int) ($agg->total_duration_seconds ?? 0);
        $totalAudioDur = (int) ($agg->total_audio_duration_seconds ?? 0);
        $totalVideoDur = (int) ($agg->total_video_duration_seconds ?? 0);

        return [
            'total_calls' => $total,
            'audio_calls' => (int) ($agg->audio_calls ?? 0),
            'video_calls' => (int) ($agg->video_calls ?? 0),
            'ended_calls' => $ended,
            'missed_calls' => (int) ($agg->missed_calls ?? 0),
            'rejected_calls' => (int) ($agg->rejected_calls ?? 0),
            'cancelled_calls' => (int) ($agg->cancelled_calls ?? 0),
            'failed_calls' => (int) ($agg->failed_calls ?? 0),
            'answer_rate' => $total > 0 ? round(($ended / $total) * 100, 1) : 0.0,
            'total_duration_seconds' => $totalDur,
            'total_audio_duration_seconds' => $totalAudioDur,
            'total_video_duration_seconds' => $totalVideoDur,
            'avg_duration_seconds' => $ended > 0 ? (int) round($totalDur / $ended) : 0,
            'avg_audio_duration_seconds' => $answeredAudio > 0 ? (int) round($totalAudioDur / $answeredAudio) : 0,
            'avg_video_duration_seconds' => $answeredVideo > 0 ? (int) round($totalVideoDur / $answeredVideo) : 0,
            'max_duration_seconds' => (int) ($agg->max_duration_seconds ?? 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function computeActiveUsersStats(?Carbon $from, ?Carbon $to, ?int $userId): array
    {
        if ($userId !== null) {
            return [
                'active_senders' => 1,
                'active_call_users' => 1,
                'total_active' => 1,
            ];
        }

        $msgSenders = Message::query()
            ->whereNull('deleted_at')
            ->where('type', '!=', 'system')
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $callers = MessengerCall::query()
            ->when($from && $to, fn ($q) => $q->whereBetween('started_at', [$from, $to]))
            ->distinct()
            ->pluck('caller_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $callees = MessengerCall::query()
            ->when($from && $to, fn ($q) => $q->whereBetween('started_at', [$from, $to]))
            ->distinct()
            ->pluck('callee_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $callParticipants = array_unique(array_merge($callers, $callees));
        $allActive = array_unique(array_merge($msgSenders, $callParticipants));

        return [
            'active_senders' => count($msgSenders),
            'active_call_users' => count($callParticipants),
            'total_active' => count($allActive),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function computeDailySeries(
        ?Carbon $from,
        ?Carbon $to,
        ?int $userId,
        string $callType,
        string $callStatus,
        string $direction
    ): array {
        $seriesEnd = ($to ?? now())->copy()->endOfDay();
        $seriesStart = ($from ?? $seriesEnd->copy()->subDays(29))->copy()->startOfDay();
        if ($seriesStart->diffInDays($seriesEnd) > 90) {
            $seriesStart = $seriesEnd->copy()->subDays(89)->startOfDay();
        }

        $msgDateExpr = SqlDialect::date('created_at');
        $msgRows = Message::query()
            ->whereNull('deleted_at')
            ->where('type', '!=', 'system')
            ->whereBetween('created_at', [$seriesStart, $seriesEnd])
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->selectRaw("$msgDateExpr AS day_key, COUNT(*) AS cnt")
            ->groupByRaw($msgDateExpr)
            ->pluck('cnt', 'day_key')
            ->all();

        $callDateExpr = SqlDialect::date('started_at');
        $callRows = $this->buildFilteredCallsQuery($seriesStart, $seriesEnd, $userId, $callType, $callStatus, $direction)
            ->selectRaw("
                $callDateExpr AS day_key,
                COUNT(*) AS total_calls,
                COUNT(CASE WHEN type = 'audio' THEN 1 END) AS audio_calls,
                COUNT(CASE WHEN type = 'video' THEN 1 END) AS video_calls,
                COUNT(CASE WHEN status = 'ended' THEN 1 END) AS ended_calls
            ")
            ->groupByRaw($callDateExpr)
            ->get()
            ->keyBy('day_key');

        $out = [];
        foreach (CarbonPeriod::create($seriesStart, $seriesEnd) as $day) {
            $key = $day->format('Y-m-d');
            $callDay = $callRows->get($key);
            $out[] = [
                'date' => $key,
                'messages' => (int) ($msgRows[$key] ?? 0),
                'total_calls' => (int) ($callDay->total_calls ?? 0),
                'audio_calls' => (int) ($callDay->audio_calls ?? 0),
                'video_calls' => (int) ($callDay->video_calls ?? 0),
                'ended_calls' => (int) ($callDay->ended_calls ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function computeMessageTypes(?Carbon $from, ?Carbon $to, ?int $userId): array
    {
        return Message::query()
            ->whereNull('deleted_at')
            ->where('type', '!=', 'system')
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->selectRaw('type, COUNT(*) AS cnt')
            ->groupBy('type')
            ->orderByDesc('cnt')
            ->get()
            ->map(fn ($r) => ['type' => (string) $r->type, 'count' => (int) $r->cnt])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function computeTopMessageUsers(?Carbon $from, ?Carbon $to): array
    {
        $rows = Message::query()
            ->whereNull('deleted_at')
            ->where('type', '!=', 'system')
            ->whereNotNull('user_id')
            ->when($from && $to, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->selectRaw("
                user_id,
                COUNT(*) AS messages_count,
                COUNT(DISTINCT conversation_id) AS conversations_count,
                COUNT(CASE WHEN type IN ('photo', 'video', 'voice', 'audio', 'file', 'sticker') THEN 1 END) AS media_count,
                MAX(created_at) AS last_message_at
            ")
            ->groupBy('user_id')
            ->orderByDesc('messages_count')
            ->limit(15)
            ->get();

        $users = User::query()
            ->whereIn('id', $rows->pluck('user_id')->all())
            ->select(['id', 'first_name', 'last_name', 'username', 'profile_pic'])
            ->get()
            ->keyBy('id');

        return $rows->map(function ($r) use ($users) {
            $u = $users->get($r->user_id);

            return [
                'user_id' => (int) $r->user_id,
                'user' => $u ? $this->formatUser($u) : null,
                'messages_count' => (int) $r->messages_count,
                'conversations_count' => (int) $r->conversations_count,
                'media_count' => (int) $r->media_count,
                'last_message_at' => $r->last_message_at ? Carbon::parse($r->last_message_at)->toIso8601String() : null,
            ];
        })->values()->all();
    }

    /**
     * @return array{overall: array<int, array<string, mixed>>, outgoing: array<int, array<string, mixed>>, incoming: array<int, array<string, mixed>>}
     */
    private function computeCallLeaderboards(?Carbon $from, ?Carbon $to, string $callType, string $callStatus): array
    {
        $base = MessengerCall::query()
            ->when($from && $to, fn ($q) => $q->whereBetween('started_at', [$from, $to]))
            ->when($callType !== 'all', fn ($q) => $q->where('type', $callType))
            ->when($callStatus !== 'all', fn ($q) => $q->where('status', $callStatus));

        $callerStats = (clone $base)
            ->selectRaw("
                caller_id AS uid,
                COUNT(*) AS total,
                COUNT(CASE WHEN type = 'audio' THEN 1 END) AS audio_cnt,
                COUNT(CASE WHEN type = 'video' THEN 1 END) AS video_cnt,
                COUNT(CASE WHEN status = 'ended' THEN 1 END) AS ended_cnt,
                COUNT(CASE WHEN status = 'missed' THEN 1 END) AS missed_cnt,
                COUNT(CASE WHEN status = 'rejected' THEN 1 END) AS rejected_cnt,
                COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS cancelled_cnt,
                COALESCE(SUM(CASE WHEN status = 'ended' THEN duration_seconds ELSE 0 END), 0) AS dur_sum
            ")
            ->groupBy('caller_id')
            ->get()
            ->keyBy('uid');

        $calleeStats = (clone $base)
            ->selectRaw("
                callee_id AS uid,
                COUNT(*) AS total,
                COUNT(CASE WHEN type = 'audio' THEN 1 END) AS audio_cnt,
                COUNT(CASE WHEN type = 'video' THEN 1 END) AS video_cnt,
                COUNT(CASE WHEN status = 'ended' THEN 1 END) AS ended_cnt,
                COUNT(CASE WHEN status = 'missed' THEN 1 END) AS missed_cnt,
                COUNT(CASE WHEN status = 'rejected' THEN 1 END) AS rejected_cnt,
                COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS cancelled_cnt,
                COALESCE(SUM(CASE WHEN status = 'ended' THEN duration_seconds ELSE 0 END), 0) AS dur_sum
            ")
            ->groupBy('callee_id')
            ->get()
            ->keyBy('uid');

        $allIds = array_unique(array_merge(
            $callerStats->keys()->map(fn ($id) => (int) $id)->all(),
            $calleeStats->keys()->map(fn ($id) => (int) $id)->all()
        ));

        if (empty($allIds)) {
            return ['overall' => [], 'outgoing' => [], 'incoming' => []];
        }

        $combined = [];
        foreach ($allIds as $uid) {
            $out = $callerStats->get($uid);
            $in = $calleeStats->get($uid);

            $outTotal = (int) ($out->total ?? 0);
            $inTotal = (int) ($in->total ?? 0);
            $outEnded = (int) ($out->ended_cnt ?? 0);
            $inEnded = (int) ($in->ended_cnt ?? 0);
            $outDur = (int) ($out->dur_sum ?? 0);
            $inDur = (int) ($in->dur_sum ?? 0);
            $totalEnded = $outEnded + $inEnded;
            $totalDur = $outDur + $inDur;

            $combined[] = [
                'user_id' => $uid,
                'total_calls' => $outTotal + $inTotal,
                'outgoing_calls' => $outTotal,
                'incoming_calls' => $inTotal,
                'audio_calls' => (int) ($out->audio_cnt ?? 0) + (int) ($in->audio_cnt ?? 0),
                'video_calls' => (int) ($out->video_cnt ?? 0) + (int) ($in->video_cnt ?? 0),
                'ended_calls' => $totalEnded,
                'missed_calls' => (int) ($out->missed_cnt ?? 0) + (int) ($in->missed_cnt ?? 0),
                'rejected_calls' => (int) ($out->rejected_cnt ?? 0) + (int) ($in->rejected_cnt ?? 0),
                'cancelled_calls' => (int) ($out->cancelled_cnt ?? 0) + (int) ($in->cancelled_cnt ?? 0),
                'total_duration_seconds' => $totalDur,
                'avg_duration_seconds' => $totalEnded > 0 ? (int) round($totalDur / $totalEnded) : 0,
                'outgoing_audio_calls' => (int) ($out->audio_cnt ?? 0),
                'outgoing_video_calls' => (int) ($out->video_cnt ?? 0),
                'outgoing_ended_calls' => $outEnded,
                'outgoing_duration_seconds' => $outDur,
                'outgoing_avg_duration_seconds' => $outEnded > 0 ? (int) round($outDur / $outEnded) : 0,
                'incoming_audio_calls' => (int) ($in->audio_cnt ?? 0),
                'incoming_video_calls' => (int) ($in->video_cnt ?? 0),
                'incoming_ended_calls' => $inEnded,
                'incoming_missed_calls' => (int) ($in->missed_cnt ?? 0),
                'incoming_rejected_calls' => (int) ($in->rejected_cnt ?? 0),
                'incoming_duration_seconds' => $inDur,
                'incoming_avg_duration_seconds' => $inEnded > 0 ? (int) round($inDur / $inEnded) : 0,
            ];
        }

        $topOverall = collect($combined)->sortByDesc('total_calls')->take(15)->values();
        $topOutgoing = collect($combined)->filter(fn ($r) => $r['outgoing_calls'] > 0)->sortByDesc('outgoing_calls')->take(15)->values();
        $topIncoming = collect($combined)->filter(fn ($r) => $r['incoming_calls'] > 0)->sortByDesc('incoming_calls')->take(15)->values();

        $neededUserIds = $topOverall->pluck('user_id')
            ->merge($topOutgoing->pluck('user_id'))
            ->merge($topIncoming->pluck('user_id'))
            ->unique()
            ->all();

        $users = User::query()
            ->whereIn('id', $neededUserIds)
            ->select(['id', 'first_name', 'last_name', 'username', 'profile_pic'])
            ->get()
            ->keyBy('id');

        $attachUser = fn (array $r) => [
            ...$r,
            'user' => $users->has($r['user_id']) ? $this->formatUser($users->get($r['user_id'])) : null,
        ];

        return [
            'overall' => $topOverall->map($attachUser)->all(),
            'outgoing' => $topOutgoing->map($attachUser)->all(),
            'incoming' => $topIncoming->map($attachUser)->all(),
        ];
    }

    /**
     * @return array{current: int|float, previous: int|float, change: int|float, change_percent: float}
     */
    private function trendPayload(int|float $current, int|float $previous): array
    {
        $change = $current - $previous;
        $percent = $previous > 0
            ? round(($change / $previous) * 100, 1)
            : ($current > 0 ? 100.0 : 0.0);

        return [
            'current' => $current,
            'previous' => $previous,
            'change' => $change,
            'change_percent' => $percent,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatUser(User $u): array
    {
        return [
            'id' => (int) $u->id,
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'username' => $u->username,
            'name' => $this->userLabel($u),
            'profile_pic' => $u->profile_pic,
        ];
    }

    private function userLabel(User $u): string
    {
        $full = trim(($u->first_name ?? '').' '.($u->last_name ?? ''));

        return $full !== '' ? $full : ($u->username ?: '#'.$u->id);
    }
}
