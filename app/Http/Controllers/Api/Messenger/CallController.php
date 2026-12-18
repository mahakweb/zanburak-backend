<?php

namespace App\Http\Controllers\Api\Messenger;

use App\Http\Controllers\Controller;
use App\Services\Messenger\CallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CallController extends Controller
{
    public function __construct(
        protected CallService $calls
    ) {}

    public function iceServers(Request $request): JsonResponse
    {
        try {
            $servers = $this->calls->getIceServers($request->user());

            return response()->json(['ice_servers' => $servers]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function initiate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => 'required|integer|exists:conversations,id',
            'type' => 'required|in:audio,video',
        ]);

        try {
            $res = $this->calls->initiateCall(
                $request->user(),
                (int) $data['conversation_id'],
                $data['type']
            );

            return response()->json($res, 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function index(Request $request): JsonResponse
    {
        $limit = (int) $request->query('limit', 30);
        $beforeId = $request->filled('before_id') ? (int) $request->query('before_id') : null;
        $result = $this->calls->listUserCalls($request->user(), $limit, $beforeId);

        return response()->json($result);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'call_uuids' => 'sometimes|array',
            'call_uuids.*' => 'string|max:64',
            'all' => 'sometimes|boolean',
            'for_everyone' => 'sometimes|boolean',
        ]);

        $res = $this->calls->deleteCalls(
            $request->user(),
            $data['call_uuids'] ?? [],
            (bool) ($data['all'] ?? false),
            (bool) ($data['for_everyone'] ?? false)
        );

        return response()->json(['ok' => true, ...$res]);
    }

    public function show(Request $request, string $callUuid): JsonResponse
    {
        try {
            $payload = $this->calls->getCallForParticipant($request->user(), $callUuid);

            return response()->json($payload);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 404));
        }
    }

    public function pushReject(Request $request, string $callUuid): JsonResponse
    {
        $uid = (int) $request->query('uid', 0);
        $expires = (int) $request->query('expires', 0);
        $sig = (string) $request->query('sig', '');

        if ($uid <= 0 || $expires < time() || $sig === '') {
            return response()->json(['message' => 'لینک نامعتبر یا منقضی شده است.'], 403);
        }

        $expected = \App\Services\Messenger\CallService::signPushReject($callUuid, $uid, $expires);
        if (! hash_equals($expected, $sig)) {
            return response()->json(['message' => 'امضای درخواست نامعتبر است.'], 403);
        }

        $user = \App\Models\User::query()->find($uid);
        if (! $user) {
            return response()->json(['message' => 'کاربر یافت نشد.'], 404);
        }

        try {
            $call = $this->calls->rejectCall($user, $callUuid, 'rejected');

            return response()->json(['ok' => true, 'call' => $call]);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], $this->statusFromException($e, 409));
        }
    }

    public function pushStatus(Request $request, string $callUuid): JsonResponse
    {
        $uid = (int) $request->query('uid', 0);
        $expires = (int) $request->query('expires', 0);
        $sig = (string) $request->query('sig', '');

        if ($uid <= 0 || $sig === '') {
            return response()->json(['alive' => false, 'status' => 'invalid'], 403);
        }

        $expected = \App\Services\Messenger\CallService::signPushStatus($callUuid, $uid, $expires);
        if (! hash_equals($expected, $sig)) {
            return response()->json(['alive' => false, 'status' => 'invalid_signature'], 403);
        }

        if ($expires < time()) {
            return response()->json(['alive' => false, 'status' => 'expired'])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        return response()->json($this->calls->getPushCallStatus($callUuid, $uid))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    public function accept(Request $request, string $callUuid): JsonResponse
    {
        try {
            $call = $this->calls->acceptCall($request->user(), $callUuid);

            return response()->json(['call' => $call]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function reject(Request $request, string $callUuid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'sometimes|string|max:64',
        ]);

        try {
            $call = $this->calls->rejectCall($request->user(), $callUuid, (string) ($data['reason'] ?? 'rejected'));

            return response()->json(['call' => $call]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function end(Request $request, string $callUuid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'sometimes|string|max:64',
        ]);

        try {
            $call = $this->calls->endCall($request->user(), $callUuid, (string) ($data['reason'] ?? 'ended'));

            return response()->json(['call' => $call]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function signal(Request $request, string $callUuid): JsonResponse
    {
        $data = $request->validate([
            'signal_type' => 'required|in:offer,answer,ice,renegotiate,network_state',
            'payload' => 'required|array',
        ]);

        try {
            $this->calls->relaySignal($request->user(), $callUuid, $data['signal_type'], $data['payload']);

            return response()->json(['ok' => true]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function mediaState(Request $request, string $callUuid): JsonResponse
    {
        $data = $request->validate([
            'muted' => 'sometimes|boolean',
            'video_enabled' => 'sometimes|boolean',
        ]);

        try {
            $this->calls->relayMediaState($request->user(), $callUuid, $data);

            return response()->json(['ok' => true]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function getPolicy(Request $request): JsonResponse
    {
        try {
            return response()->json($this->calls->getPolicy($request->user()));
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function updatePolicy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'audio' => 'required|array',
            'audio.mode' => 'required|in:none,all,allowlist,blocklist',
            'audio.user_ids' => 'sometimes|array|max:5000',
            'audio.user_ids.*' => 'integer|min:1',
            'video' => 'required|array',
            'video.mode' => 'required|in:none,all,allowlist,blocklist',
            'video.user_ids' => 'sometimes|array|max:5000',
            'video.user_ids.*' => 'integer|min:1',
        ]);

        try {
            $res = $this->calls->updatePolicy(
                $request->user(),
                $data['audio'],
                $data['video']
            );

            return response()->json($res);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    public function searchPolicyUsers(Request $request): JsonResponse
    {
        try {
            $users = $this->calls->searchPolicyUsers($request->user(), (string) $request->query('q', ''));

            return response()->json(['data' => $users]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $this->statusFromException($e, 403));
        }
    }

    protected function statusFromException(\RuntimeException $e, int $default = 403): int
    {
        $code = (int) $e->getCode();

        return in_array($code, [400, 403, 404, 409, 422], true) ? $code : $default;
    }
}
