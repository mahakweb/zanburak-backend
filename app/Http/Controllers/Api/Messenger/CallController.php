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
            'signal_type' => 'required|in:offer,answer,ice,renegotiate',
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
