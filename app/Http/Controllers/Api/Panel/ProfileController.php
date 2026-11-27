<?php

namespace App\Http\Controllers\Api\Panel;

use App\Events\User\ChangeMobile;
use App\Http\Controllers\Controller;
use App\Models\ActiveCode;
use App\Models\Event;
use App\Models\NotificationChannelSetting;
use App\Models\User;
use App\Services\NotificationChannelGate;
use App\Models\EventGroup;
use App\Models\NotificationPreference;
use App\Models\UserLogin;
use App\Notifications\ActiveCodeNotification;
use App\Rules\CheckCurrentMobile;
use App\Rules\MatchOldPassword;
use App\Rules\PhoneNumberLength;
use App\Rules\UniqueMobile;
use Carbon\Carbon;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;
use Ip2location\IP2LocationLaravel\Facade\IP2LocationLaravel;
use Morilog\Jalali\Jalalian;
use App\Rules\JalalianBirthDateParts;
use App\Models\Invite;
use App\Services\ImageWebpService;

class ProfileController extends Controller
{
    public function accessTokens(Request $request)
    {
        $user = $request->user();
        $authenticatedToken = $user->currentAccessToken();

        if ($authenticatedToken instanceof PersonalAccessToken) {
            $current_token = $authenticatedToken->only('id', 'name', 'last_used_at', 'ip', 'login_type', 'created_at', 'updated_at');
        } else {
            $currentLogin = UserLogin::where('user_id', $user->id)
                ->whereNull('token_id')
                ->whereNull('logged_out_at')
                ->latest('logged_in_at')
                ->first();

            $sessionId = $request->hasSession() ? $request->session()->getId() : null;

            $current_token = [
                'id' => $sessionId ? 'session:' . $sessionId : null,
                'name' => $currentLogin?->device ?? $request->userAgent() ?? 'Unknown device',
                'last_used_at' => now(),
                'ip' => $currentLogin?->ip_address ?? $request->ip(),
                'login_type' => $currentLogin?->login_type ?? 'session',
                'created_at' => $currentLogin?->logged_in_at ?? now(),
                'updated_at' => $currentLogin?->updated_at,
            ];
        }

        $current_token['ipInfo'] = $this->resolveIpInfo($current_token['ip'] ?? null);
        $access_tokens = $this->buildSessionsList($user);

        return response()->json([
            'message' => 'success',
            'access_tokens' => $access_tokens,
            'current_token' => $current_token,
        ], 200);
    }

    public function terminateSession(Request $request)
    {
        $user = $request->user();
        $currentUserToken = $user->currentAccessToken();
        $currentTokenCreatedAt = $this->currentAuthenticationCreatedAt($user, $currentUserToken);

        $token_id = $request->input('id');
        $currentTime = Carbon::now();
        $diffInHours = $currentTime->diffInHours($currentTokenCreatedAt);

        if (is_string($token_id) && str_starts_with($token_id, 'session:')) {
            $sessionId = substr($token_id, strlen('session:'));
            if ($sessionId === '' || ($request->hasSession() && $sessionId === $request->session()->getId())) {
                return response()->json(['message' => 'Error: Cannot terminate current session'], 403);
            }

            $session = $user->sessions()->where('id', $sessionId)->first();
            if (! $session) {
                return response()->json(['message' => 'Error: Token not found'], 404);
            }

            $sessionCreatedAt = $session->created_at
                ? Carbon::parse($session->created_at)
                : Carbon::createFromTimestamp((int) $session->last_activity);

            if ($diffInHours <= 6 && $sessionCreatedAt <= $currentTokenCreatedAt) {
                return response()->json(['message' => 'Error: Please use an older session'], 403);
            }

            UserLogin::where('user_id', $user->id)
                ->whereNull('token_id')
                ->whereNull('logged_out_at')
                ->where('ip_address', $session->ip_address)
                ->latest('logged_in_at')
                ->first()
                ?->update(['logged_out_at' => now()]);

            $session->delete();

            return response()->json([
                'message' => 'success',
                'access_tokens' => $this->buildSessionsList($user),
            ], 200);
        }

        if (! is_numeric($token_id)) {
            return response()->json(['message' => 'Error: Token not found'], 404);
        }

        $token = $user->tokens()->where('id', (int) $token_id)->first();
        if (! $token) {
            return response()->json(['message' => 'Error: Token not found'], 404);
        }

        $tokenCreatedAt = Carbon::parse($token->created_at);
        if ($diffInHours <= 6 && $tokenCreatedAt <= $currentTokenCreatedAt) {
            return response()->json(['message' => 'Error: Please use an older session'], 403);
        }

        $login = UserLogin::where('token_id', $token->id)->latest()->first();
        if ($login) {
            $login->update(['logged_out_at' => now()]);
        }

        $token->delete();

        return response()->json([
            'message' => 'success',
            'access_tokens' => $this->buildSessionsList($user),
        ], 200);
    }

    public function terminateAllSession(Request $request)
    {
        $user = $request->user();
        $currentUserToken = $user->currentAccessToken();
        $currentTokenCreatedAt = $this->currentAuthenticationCreatedAt($user, $currentUserToken);

        $currentTime = Carbon::now();
        $diffInHours = $currentTime->diffInHours($currentTokenCreatedAt);

        if ($diffInHours <= 6) {
            $latestToken = $user->tokens()->latest()->first();
            $latestTokenCreatedAt = $latestToken ? Carbon::parse($latestToken->created_at) : null;

            $otherSessionsQuery = $user->sessions();
            if ($request->hasSession()) {
                $otherSessionsQuery->where('id', '!=', $request->session()->getId());
            }
            $latestSession = $otherSessionsQuery->orderByDesc('created_at')->first();
            $latestSessionCreatedAt = $latestSession?->created_at ? Carbon::parse($latestSession->created_at) : null;

            $hasNewerSession = ($latestTokenCreatedAt && $latestTokenCreatedAt > $currentTokenCreatedAt)
                || ($latestSessionCreatedAt && $latestSessionCreatedAt > $currentTokenCreatedAt);

            if (! $hasNewerSession) {
                return response()->json(['message' => 'Error: Please use an older session'], 403);
            }
        }

        $tokensQuery = $user->tokens();
        if ($currentUserToken instanceof PersonalAccessToken) {
            $tokensQuery->whereNot('id', $currentUserToken->id);
        }

        foreach ($tokensQuery->get() as $token) {
            $login = UserLogin::where('token_id', $token->id)->latest()->first();
            if ($login) {
                $login->update(['logged_out_at' => now()]);
            }
            $token->delete();
        }

        $sessionsQuery = $user->sessions();
        if ($request->hasSession()) {
            $sessionsQuery->where('id', '!=', $request->session()->getId());
        }
        $sessionsQuery->delete();

        return response()->json([
            'message' => 'success',
            'access_tokens' => $this->buildSessionsList($user),
        ], 200);
    }

    private function buildSessionsList(User $user): array
    {
        $tokens = $user->tokens()
            ->select('id', 'name', 'last_used_at', 'ip', 'login_type', 'created_at', 'updated_at')
            ->get()
            ->map(function ($accessToken) {
                $item = $accessToken->toArray();
                $item['ipInfo'] = $this->resolveIpInfo($item['ip'] ?? null);
                return $item;
            })
            ->all();

        $sessions = [];
        try {
            $sessions = $user->sessions()
                ->orderByDesc('last_activity')
                ->get()
                ->map(function ($session) {
                    return [
                        'id' => 'session:' . $session->id,
                        'name' => $session->user_agent ?: 'Unknown device',
                        'last_used_at' => $session->last_activity
                            ? Carbon::createFromTimestamp((int) $session->last_activity)->toISOString()
                            : null,
                        'ip' => $session->ip_address,
                        'login_type' => 'session',
                        'created_at' => $session->created_at ? Carbon::parse($session->created_at)->toISOString() : null,
                        'updated_at' => null,
                        'ipInfo' => $this->resolveIpInfo($session->ip_address),
                    ];
                })
                ->all();
        } catch (\Throwable) {
            $sessions = [];
        }

        return array_values(array_merge($tokens, $sessions));
    }

    private function resolveIpInfo(?string $ip): array
    {
        $default = [
            'countryName' => '',
            'countryCode' => '',
            'cityName' => '',
            'regionName' => '',
        ];

        if (! $ip) {
            return $default;
        }

        try {
            $record = IP2LocationLaravel::get($ip);
            if (! is_array($record)) {
                return $default;
            }

            return [
                'countryName' => (string) ($record['countryName'] ?? ''),
                'countryCode' => (string) ($record['countryCode'] ?? ''),
                'cityName' => (string) ($record['cityName'] ?? ''),
                'regionName' => (string) ($record['regionName'] ?? ''),
            ];
        } catch (\Throwable) {
            return $default;
        }
    }

    private function currentAuthenticationCreatedAt(User $user, PersonalAccessToken|TransientToken|null $currentToken): Carbon
    {
        if ($currentToken instanceof PersonalAccessToken) {
            return Carbon::parse($currentToken->created_at);
        }

        $currentLogin = UserLogin::where('user_id', $user->id)
            ->whereNull('token_id')
            ->whereNull('logged_out_at')
            ->latest('logged_in_at')
            ->first();

        return Carbon::parse($currentLogin?->logged_in_at ?? now());
    }


    public function getMobileInfo()
    {
        $user = auth('api')->user();
        $userData = $user->only('id', 'mobile', 'mobile_verified_at');
        return response()->json(['message' => 'success', 'data' => $userData], 200);
    }

    public function sendOtp(Request $request)
    {
        $user = auth('api')->user();
        $country_dial_code = $request->input('country_dial_code');
        $mobile = $request->input('mobile');
        $verifyCurrentMobile = $request->input('is_verifying_current_mobile', false);
        $fullMobile = $verifyCurrentMobile ? $user->mobile : $country_dial_code . $mobile;
        if (!$verifyCurrentMobile) {
            $country_code = $request->input('country_code');
            $validData = Validator::make($request->all(), [
                'country_code' => ['required', 'string'],
                'mobile' => [
                    'required',
                    'string',
                    new UniqueMobile($user->id, $country_dial_code),
                    new CheckCurrentMobile($user->mobile, $country_dial_code),
                    new PhoneNumberLength($country_code),
                ],
            ]);
            if (!$validData->passes()) {
                return response()->json(['message' => 'Error', 'errors' => $validData->errors()->toArray()], 422);
            }
        }

        // $remainingTime = 0;
        $isNewCode = false;
        if ($activeCode = (new ActiveCode())->getAliveCodeForUser($fullMobile)) {
            // $remainingTime = $activeCode->expired_at->diffInSeconds(Carbon::now());
            return response()->json([
                'message' => 'OTP already sent for your number',
                // 'remaining_time' => $remainingTime,
                'expired_at' => $activeCode->expired_at,
                'is_new_code' => $isNewCode,
            ], 200);
        }
        $code = ActiveCode::genereteCode($fullMobile, 3); // for 3 minute
        $isNewCode = true;
        $user->notify(new ActiveCodeNotification($code, $fullMobile));
        return response()->json([
            'message' => 'New OTP was sent to your number',
            // 'remaining_time' => 180, // for 3 minute
            'expired_at' => Carbon::now()->addMinutes(3), // for 3 minute
            'is_new_code' => $isNewCode,
        ], 200);

    }

    public function verifyOtp(Request $request)
    {
        $user = auth('api')->user();
        $country_dial_code = $request->input('country_dial_code');
        $mobile = $request->input('mobile');
        $verifyCurrentMobile = $request->input('is_verifying_current_mobile', false);
        $fullMobile = $verifyCurrentMobile ? $user->mobile : $country_dial_code . $mobile;
        if ($verifyCurrentMobile) {
            $validData = Validator::make($request->all(), [
                'otp' => ['required', 'numeric', 'digits:6'],
            ]);
        } else {
            $country_code = $request->input('country_code');
            $validData = Validator::make($request->all(), [
                'otp' => ['required', 'numeric', 'digits:6'],
                'country_code' => ['required', 'string'],
                'mobile' => [
                    'required',
                    'string',
                    new UniqueMobile($user->id, $country_dial_code),
                    new CheckCurrentMobile($user->mobile, $country_dial_code),
                    new PhoneNumberLength($country_code),
                ],
            ]);
        }

        if (!$validData->passes()) {
            return response()->json(['message' => 'Error in validation parameters!', 'errors' => $validData->errors()->toArray()], 422);
        } else {
            $validData = $validData->validated();

            $status = ActiveCode::verifyCode($fullMobile, $validData['otp']);

            if (!$status) {
                return response()->json(['message' => 'Error!', 'errors' => ['otp' => ['کد وارد شده صحیح نیست.']]], 422);
            }

            $wasVerifiedBefore = $user->mobile_verified_at;
            
            $update = $user->update([
                'mobile' => $fullMobile,
                'mobile_verified_at' => now()
            ]);

            ActiveCode::where('user_phone', $fullMobile)->delete();

            event(new ChangeMobile($user));
            
            // Fire event for points if this is first time verification
            if (!$wasVerifiedBefore) {
                event(new \App\Events\Score\User\MobileVerified($user));
            }

            return response()->json(['message' => 'Mobile number was successfully changed', 'new_mobile' => $fullMobile, 'mobile_verified_at' => now()], 200);
        }
    }

    public function changePassword(Request $request)
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validData = Validator::make($request->all(), [
            'oldPassword' => ['required', new MatchOldPassword],
            'newPassword' => ['required', 'regex:/^(?=.*?[A-Z])(?=.*?[a-z])(?=.*?[0-9])(?=.*?[#?!@$%^&*-]).{8,}$/', 'different:oldPassword'],
        ]);

        if (!$validData->passes()) {
            return response()->json(['message' => 'Error', 'errors' => $validData->errors()->toArray()], 422);
        } else {
            $updateData = $user->update([
                'password' => Hash::make($request->input('newPassword')),
            ]);
            if ($updateData) {
                event(new PasswordReset($user));
                return response()->json(['message' => 'Success: Password has been updated.'], 200);
            }

        }
    }

    public function getUserData()
    {
        $current_user = auth('api')->user();
        $user = $current_user->only(['first_name', 'last_name', 'username', 'email', 'profile_pic', 'cover_pic']);
        $userInfo = $current_user->info
            ? $current_user->info->only(['birth_date', 'job', 'about', 'website', 'github', 'linkedin', 'telegram', 'instagram', 'twitter'])
            : array_fill_keys(['birth_date', 'job', 'about', 'website', 'github', 'linkedin', 'telegram', 'instagram', 'twitter'], null);
        // $userData['info'] = $userInfo;
        if (!empty($userInfo['birth_date'])) {
            $userInfo['birth_date'] = Jalalian::fromCarbon(new \Carbon\Carbon($userInfo['birth_date']))->format('Y/m/d');
        } else {
            $userInfo['birth_date'] = null;
        }

        return response()->json(['message' => 'Success', 'user' => $user, 'info' => $userInfo], 200);
    }
    public function updateProfile(Request $request)
    {
        $current_user = auth('api')->user();
        if (! $current_user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validData = Validator::make($request->all(), [
            'user.first_name' => ['required', 'string', 'max:255', 'min:3'],
            'user.last_name' => ['required', 'string', 'max:255', 'min:3'],
            'user.username' => ['required', 'string', 'max:50', Rule::unique('users', 'username')->ignore($current_user->id)],
            'info.birth_date' => ['required', new JalalianBirthDateParts()],
            'info.job' => ['required', 'string', 'max:255', 'min:3'],
            'info.about' => ['required', 'string', 'max:1000', 'min:10'],
            'info.website' => ['nullable', 'url', 'max:500'],
            'info.github' => ['nullable', 'max:255'],
            'info.telegram' => ['nullable', 'max:255'],
            'info.instagram' => ['nullable', 'max:255'],
            'info.linkedin' => ['nullable', 'max:255'],
            'info.twitter' => ['nullable', 'max:255'],
        ]);
        if (!$validData->passes()) {
            return response()->json(['message' => 'Error', 'errors' => $validData->errors()->toArray()], 422);
        } else {
            $validatedData = $validData->validated();
            $userData = $validatedData['user'];
            $infoData = $validatedData['info'];

            if ($infoData['birth_date']) {
                $infoData['birth_date'] = Jalalian::fromFormat('Y/m/d', $infoData['birth_date'])->toCarbon()->format('Y-m-d');
            }

            $current_user->update($userData);
            $current_user->info()->updateOrCreate([], $infoData);

            try {
                app(\App\Services\Messenger\MessengerService::class)
                    ->broadcastUserProfileUpdated($current_user->fresh());
            } catch (\Throwable $e) {
                report($e);
            }

            return response()->json(['message' => 'Success: Data has been updated.'], 200);
        }
    }

    public function changeProfilePic(Request $request)
    {
        return $this->uploadPanelImage(
            $request,
            'profilePic',
            'images/avatar',
            'profile_pic',
            'https://static.zanburak.ir/images/avatar/default.png',
            'Success: Profile picture has been updated.',
            'profilePic'
        );
    }

    public function deleteProfilePic(Request $request)
    {
        return $this->deletePanelImage(
            $request,
            'profile_pic',
            'https://static.zanburak.ir/images/avatar/default.png',
            'Success: Profile picture has been removed.',
            'profilePic'
        );
    }

    public function changeCoverPic(Request $request)
    {
        return $this->uploadPanelImage(
            $request,
            'coverPic',
            'images/cover',
            'cover_pic',
            'https://static.zanburak.ir/images/cover/default.png',
            'Success: Cover picture has been updated.',
            'coverPic'
        );
    }

    private function deletePanelImage(
        Request $request,
        string $userColumn,
        string $defaultPic,
        string $successMessage,
        string $responseKey
    ) {
        $user = auth('api')->user();
        $prevPic = $user->{$userColumn};

        if ($prevPic && $prevPic !== $defaultPic) {
            app(ImageWebpService::class)->safeDeleteStoredMedia($prevPic);
        }

        $user->update([$userColumn => $defaultPic]);

        if ($userColumn === 'profile_pic') {
            try {
                app(\App\Services\Messenger\MessengerService::class)
                    ->broadcastUserProfileUpdated($user->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'message' => $successMessage,
            $responseKey => $defaultPic,
        ], 200);
    }

    private function uploadPanelImage(
        Request $request,
        string $field,
        string $folder,
        string $userColumn,
        string $defaultPic,
        string $successMessage,
        string $responseKey
    ) {
        $user = auth('api')->user();

        $validData = Validator::make($request->all(), [
            $field => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,gif,webp,bmp', 'max:10240'],
        ]);

        if (!$validData->passes()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validData->errors()->toArray(),
            ], 422);
        }

        try {
            $disk = 'static';
            $directory = trim($folder, '/') . '/' . now()->year . '/' . now()->month . '/' . now()->day;
            $file = $request->file($field);
            $path = Storage::disk($disk)->putFile($directory, $file);

            if (!$path || !is_string($path)) {
                return response()->json([
                    'message' => 'خطا در ذخیره‌سازی تصویر روی سرور استاتیک.',
                ], 500);
            }

            $webp = app(ImageWebpService::class)->ensureSibling($disk, $path, $file->getRealPath());

            $newPic = $this->staticPublicUrl($path);
            $prevPic = $user->{$userColumn};

            if ($prevPic && $prevPic !== $defaultPic) {
                app(ImageWebpService::class)->safeDeleteStoredMedia($prevPic);
            }

            $user->update([$userColumn => $newPic]);

            if ($userColumn === 'profile_pic') {
                try {
                    app(\App\Services\Messenger\MessengerService::class)
                        ->broadcastUserProfileUpdated($user->fresh());
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return response()->json([
                'message' => $successMessage,
                $responseKey => $newPic,
                'webp_created' => (bool) ($webp['ok'] ?? false) && empty($webp['skipped']),
                'webp_status' => $webp,
            ], 200);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'خطا در آپلود تصویر. اتصال FTP یا تنظیمات static را بررسی کنید.',
            ], 500);
        }
    }

    private function staticPublicUrl(string $path): string
    {
        $baseUrl = rtrim((string) config('filesystems.disks.static.url', 'https://static.zanburak.ir'), '/');

        return $baseUrl . '/' . ltrim($path, '/');
    }

    private function staticRelativePathFromUrl(?string $url): ?string
    {
        if (!$url) {
            return null;
        }

        $baseUrl = rtrim((string) config('filesystems.disks.static.url', 'https://static.zanburak.ir'), '/');

        if (str_starts_with($url, $baseUrl)) {
            return ltrim(substr($url, strlen($baseUrl)), '/');
        }

        $parsed = parse_url($url);

        return isset($parsed['path']) ? ltrim($parsed['path'], '/') : null;
    }

    public function getUserPreferences()
    {
        $user = auth('api')->user();
        $userId = $user->id;
        $adminChannels = NotificationChannelSetting::current()->flags();
        $eventGroups = EventGroup::with(['events'])->get();

        $groupedPreferences = [];

        foreach ($eventGroups as $group) {
            $groupData = [
                'group_title' => $group->title,
                'group_english_title' => $group->english_title,
                'group_slug' => $group->slug,
                'group_icon' => $group->icon,
                'group_description' => $group->description,
                'events' => []
            ];

            foreach ($group->events as $event) {
                $preference = NotificationPreference::where('user_id', $userId)
                    ->where('event_id', $event->id)
                    ->first();

                $groupData['events'][] = [
                    'event_id' => $event->id,
                    'event_title' => $event->title,
                    'event_english_title' => $event->english_title,
                    'event_slug' => $event->slug,
                    'event_icon' => $event->icon,
                    'event_description' => $event->description,
                    'via_email' => $preference->via_email ?? $event->is_email_enabled,
                    'via_sms' => $preference->via_sms ?? $event->is_sms_enabled,
                    'via_telegram' => $preference->via_telegram ?? $event->is_telegram_enabled,
                    'via_site' => $preference->via_site ?? $event->is_site_enabled,
                    'is_email_enabled' => $event->is_email_enabled && $adminChannels['email'],
                    'is_sms_enabled' => $event->is_sms_enabled && $adminChannels['sms'],
                    'is_telegram_enabled' => $event->is_telegram_enabled && $adminChannels['telegram'],
                    'is_site_enabled' => $event->is_site_enabled && $adminChannels['site']
                ];
            }

            $groupedPreferences[] = $groupData;
        }

        // اگر notifications_enabled null باشد، به صورت پیش‌فرض true در نظر می‌گیریم
        $notificationsEnabled = $user->notifications_enabled !== null ? (bool)$user->notifications_enabled : true;
        
        return response()->json([
            'message' => 'Success', 
            'grouped_preferences' => $groupedPreferences,
            'notifications_enabled' => $notificationsEnabled,
            'user_channels' => [
                'via_email' => $user->notify_email !== false,
                'via_sms' => $user->notify_sms !== false,
                'via_telegram' => $user->notify_telegram !== false,
                'via_site' => $user->notify_site !== false,
            ],
            'admin_channels' => $adminChannels,
        ], 200);
    }

    public function updateSinglePreference(Request $request)
    {
        $user = auth('api')->user();
        $userId = $user->id;
        $eventId = $request->input('eventId');
        $field = $request->input('field');
        $value = $request->input('value');

        // تبدیل value به boolean
        $boolValue = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolValue === null) {
            $boolValue = (bool)$value;
        }

        $event = Event::findOrFail($eventId);
        $gate = app(NotificationChannelGate::class);
        $channelKey = $gate->keyForPreferenceField($field);

        if (!$event->isChannelEnabled($field) || ($channelKey && !$gate->adminEnabled($channelKey))) {
            return response()->json(['message' => 'این کانال توسط مدیر غیرفعال شده است.'], 403);
        }

        if ($boolValue === true && $channelKey) {
            $user->{'notify_'.$channelKey} = true;
            $user->save();
        }

        // بررسی اعتبارسنجی برای فعال‌سازی ایمیل یا پیامک
        if ($boolValue === true) {
            if ($field === 'via_email') {
                if (!$user->email) {
                    return response()->json([
                        'message' => 'برای فعال‌سازی اطلاع‌رسانی از طریق ایمیل، باید ایمیل شما ثبت شده باشد.'
                    ], 422);
                }
                if (!$user->email_verified_at) {
                    return response()->json([
                        'message' => 'برای فعال‌سازی اطلاع‌رسانی از طریق ایمیل، باید ایمیل شما تایید شده باشد.'
                    ], 422);
                }
            } elseif ($field === 'via_sms') {
                if (!$user->mobile) {
                    return response()->json([
                        'message' => 'برای فعال‌سازی اطلاع‌رسانی از طریق پیامک، باید شماره موبایل شما ثبت شده باشد.'
                    ], 422);
                }
                if (!$user->mobile_verified_at) {
                    return response()->json([
                        'message' => 'برای فعال‌سازی اطلاع‌رسانی از طریق پیامک، باید شماره موبایل شما تایید شده باشد.'
                    ], 422);
                }
            }
        }

        $notificationPreference = NotificationPreference::where('user_id', $userId)
            ->where('event_id', $eventId)
            ->first();

        if (!$notificationPreference) {
            $preferencesData = [
                'user_id' => $userId,
                'event_id' => $eventId,
                'via_email' => $event->is_email_enabled ? true : false,
                'via_sms' => $event->is_sms_enabled ? true : false,
                'via_telegram' => $event->is_telegram_enabled ? true : false,
                'via_site' => $event->is_site_enabled ? true : false,
            ];

            $notificationPreference = NotificationPreference::create($preferencesData);

            $notificationPreference->$field = $boolValue;
            $notificationPreference->save();

            return response()->json(['message' => 'Record created and updated', 'notification_preference' => $notificationPreference], 201);
        } else {
            $notificationPreference->$field = $boolValue;
            $notificationPreference->save();

            return response()->json(['message' => 'Record updated', 'notification_preference' => $notificationPreference], 200);
        }
    }

    /**
     * Toggle کردن همه اطلاع‌رسانی‌ها (Global Toggle)
     */
    public function toggleAllNotifications(Request $request)
    {
        $user = auth('api')->user();
        
        // اگر null باشد، به صورت پیش‌فرض true در نظر می‌گیریم
        $currentValue = $user->notifications_enabled !== null ? (bool)$user->notifications_enabled : true;
        $user->notifications_enabled = !$currentValue;
        $user->save();

        return response()->json([
            'message' => $user->notifications_enabled ? 'All notifications enabled' : 'All notifications disabled',
            'notifications_enabled' => (bool)$user->notifications_enabled
        ], 200);
    }

    /**
     * به‌روزرسانی دسته‌جمعی تنظیمات (Bulk Update)
     */
    public function bulkUpdatePreferences(Request $request)
    {
        $user = auth('api')->user();
        $userId = $user->id;
        
        $validData = Validator::make($request->all(), [
            'action' => ['required', 'in:enable_all,disable_all,enable_channel,disable_channel,reset_to_default'],
            'channel' => ['required_if:action,enable_channel,disable_channel', 'in:via_email,via_sms,via_telegram,via_site'],
            'event_ids' => ['nullable', 'array'],
            'event_ids.*' => ['exists:events,id']
        ]);

        if (!$validData->passes()) {
            return response()->json(['message' => 'Error', 'errors' => $validData->errors()->toArray()], 422);
        }

        $action = $request->input('action');
        $channel = $request->input('channel');
        $eventIds = $request->input('event_ids', []);
        $gate = app(NotificationChannelGate::class);
        $channelKey = $channel ? $gate->keyForPreferenceField($channel) : null;

        if ($action === 'enable_channel' && $channelKey && !$gate->adminEnabled($channelKey)) {
            return response()->json(['message' => 'این کانال توسط مدیر برای همه غیرفعال شده است.'], 403);
        }

        // بررسی اعتبارسنجی اولیه برای enable_channel (قبل از حلقه)
        // اما بررسی کامل در داخل حلقه انجام می‌شود

        // دریافت همه Event ها
        $events = Event::when(!empty($eventIds), function($query) use ($eventIds) {
            return $query->whereIn('id', $eventIds);
        })->get();

        $updatedCount = 0;
        $validationErrors = [];

        foreach ($events as $event) {
            $preference = NotificationPreference::where('user_id', $userId)
                ->where('event_id', $event->id)
                ->first();

            if (!$preference) {
                $preference = NotificationPreference::create([
                    'user_id' => $userId,
                    'event_id' => $event->id,
                    'via_email' => $event->is_email_enabled,
                    'via_sms' => $event->is_sms_enabled,
                    'via_telegram' => $event->is_telegram_enabled,
                    'via_site' => $event->is_site_enabled,
                ]);
            }

            switch ($action) {
                case 'enable_all':
                    // بررسی برای ایمیل
                    if ($event->is_email_enabled) {
                        if (!$user->email) {
                            $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق ایمیل، باید ایمیل شما ثبت شده باشد.';
                            break 2;
                        }
                        if (!$user->email_verified_at) {
                            $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق ایمیل، باید ایمیل شما تایید شده باشد.';
                            break 2;
                        }
                    }
                    // بررسی برای پیامک
                    if ($event->is_sms_enabled) {
                        if (!$user->mobile) {
                            $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق پیامک، باید شماره موبایل شما ثبت شده باشد.';
                            break 2;
                        }
                        if (!$user->mobile_verified_at) {
                            $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق پیامک، باید شماره موبایل شما تایید شده باشد.';
                            break 2;
                        }
                    }
                    $preference->via_email = $event->is_email_enabled ? true : $preference->via_email;
                    $preference->via_sms = $event->is_sms_enabled ? true : $preference->via_sms;
                    $preference->via_telegram = $event->is_telegram_enabled ? true : $preference->via_telegram;
                    $preference->via_site = $event->is_site_enabled ? true : $preference->via_site;
                    break;

                case 'disable_all':
                    $preference->via_email = false;
                    $preference->via_sms = false;
                    $preference->via_telegram = false;
                    $preference->via_site = false;
                    break;

                case 'enable_channel':
                    if ($event->isChannelEnabled($channel)) {
                        // بررسی اعتبارسنجی برای فعال‌سازی ایمیل یا پیامک
                        if ($channel === 'via_email') {
                            if (!$user->email) {
                                $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق ایمیل، باید ایمیل شما ثبت شده باشد.';
                                break 2;
                            }
                            if (!$user->email_verified_at) {
                                $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق ایمیل، باید ایمیل شما تایید شده باشد.';
                                break 2;
                            }
                        } elseif ($channel === 'via_sms') {
                            if (!$user->mobile) {
                                $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق پیامک، باید شماره موبایل شما ثبت شده باشد.';
                                break 2;
                            }
                            if (!$user->mobile_verified_at) {
                                $validationErrors[] = 'برای فعال‌سازی اطلاع‌رسانی از طریق پیامک، باید شماره موبایل شما تایید شده باشد.';
                                break 2;
                            }
                        }
                        $preference->$channel = true;
                    }
                    break;

                case 'disable_channel':
                    $preference->$channel = false;
                    break;

                case 'reset_to_default':
                    // برای ایمیل: اگر event فعال است و کاربر email دارد و verified است، فعال کن
                    if ($event->is_email_enabled) {
                        $preference->via_email = ($user->email && $user->email_verified_at) ? true : false;
                    } else {
                        $preference->via_email = false;
                    }
                    
                    // برای پیامک: اگر event فعال است و کاربر mobile دارد و verified است، فعال کن
                    if ($event->is_sms_enabled) {
                        $preference->via_sms = ($user->mobile && $user->mobile_verified_at) ? true : false;
                    } else {
                        $preference->via_sms = false;
                    }
                    
                    // برای تلگرام و سایت: بدون شرط، اگر event فعال است، فعال کن
                    $preference->via_telegram = $event->is_telegram_enabled ? true : false;
                    $preference->via_site = $event->is_site_enabled ? true : false;
                    break;
            }

            if (empty($validationErrors)) {
                $preference->save();
                $updatedCount++;
            }
        }

        if (!empty($validationErrors)) {
            return response()->json([
                'message' => implode(' ', array_unique($validationErrors))
            ], 422);
        }

        if ($channelKey && in_array($action, ['enable_channel', 'disable_channel'], true)) {
            $user->{'notify_'.$channelKey} = $action === 'enable_channel';
            $user->save();
        }

        if ($action === 'disable_all') {
            $user->notify_email = false;
            $user->notify_sms = false;
            $user->notify_telegram = false;
            $user->notify_site = false;
            $user->save();
        }

        if (in_array($action, ['enable_all', 'reset_to_default'], true)) {
            $flags = NotificationChannelSetting::current()->flags();
            $user->notify_email = $flags['email'];
            $user->notify_sms = $flags['sms'];
            $user->notify_telegram = $flags['telegram'];
            $user->notify_site = $flags['site'];
            $user->save();
        }

        return response()->json([
            'message' => 'Bulk update completed successfully',
            'updated_count' => $updatedCount,
            'action' => $action
        ], 200);
    }

    /**
     * ارسال اطلاع‌رسانی تستی (Test Notification)
     */
    public function testNotification(Request $request)
    {
        $user = auth('api')->user();
        
        $validData = Validator::make($request->all(), [
            'event_id' => ['required', 'exists:events,id'],
            'channels' => ['required', 'array'],
            'channels.*' => ['in:email,sms,site,telegram']
        ]);

        if (!$validData->passes()) {
            return response()->json(['message' => 'Error', 'errors' => $validData->errors()->toArray()], 422);
        }

        $event = Event::findOrFail($request->input('event_id'));
        $channels = $request->input('channels');
        
        // تبدیل channels به فرمت مورد نیاز
        $notificationChannels = [];
        foreach ($channels as $channel) {
            switch ($channel) {
                case 'email':
                    if ($event->is_email_enabled) {
                        $notificationChannels[] = 'mail';
                    }
                    break;
                case 'sms':
                    if ($event->is_sms_enabled) {
                        $notificationChannels[] = \App\Notifications\Channels\SmsChannel::class;
                    }
                    break;
                case 'site':
                    if ($event->is_site_enabled) {
                        $notificationChannels[] = 'database';
                    }
                    break;
                case 'telegram':
                    if ($event->is_telegram_enabled) {
                        // Telegram فعلا غیرفعال است
                        // $notificationChannels[] = 'telegram';
                    }
                    break;
            }
        }

        if (empty($notificationChannels)) {
            return response()->json([
                'message' => 'No valid channels available for this event',
                'available_channels' => [
                    'email' => $event->is_email_enabled,
                    'sms' => $event->is_sms_enabled,
                    'site' => $event->is_site_enabled,
                    'telegram' => $event->is_telegram_enabled
                ]
            ], 400);
        }

        try {
            $notificationData = [
                'event_id' => $event->id,
                'event_title' => $event->title,
                'event_slug' => $event->slug,
                'message' => 'این یک اطلاع‌رسانی تستی است. تنظیمات شما به درستی کار می‌کند.',
                'is_test' => true
            ];

            $user->notify(new \App\Notifications\CustomEventNotification($event, $notificationData, $notificationChannels));

            return response()->json([
                'message' => 'Test notification sent successfully',
                'channels' => $channels,
                'event' => [
                    'id' => $event->id,
                    'title' => $event->title
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error sending test notification',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * دریافت اطلاعات دعوت کاربر (کد دعوت و لیست دعوت‌شدگان)
     */
    public function getInviteInfo(Request $request)
    {
        $user = auth('api')->user();
        
        $perPage = (int) $request->input('per_page', 15);
        $page = (int) $request->input('page', 1);
        
        // دریافت کد دعوت کاربر
        $referralCode = $user->referral_code;
        
        // ساخت لینک دعوت
        $inviteLink = config('app.frontend_url', 'https://zanburak.ir') . '/auth/register?ref=' . $referralCode;
        
        // دریافت لیست دعوت‌شدگان
        $invites = $user->invites()
            ->with(['invitee' => function($query) {
                $query->select('id', 'first_name', 'last_name', 'username', 'profile_pic', 'created_at');
            }])
            ->where('invite_status', 'active')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage, ['*'], 'page', $page);
        
        // فرمت کردن داده‌های دعوت‌شدگان
        $invitedUsers = $invites->map(function($invite) {
            return [
                'id' => $invite->invitee->id,
                'first_name' => $invite->invitee->first_name,
                'last_name' => $invite->invitee->last_name,
                'username' => $invite->invitee->username,
                'profile_pic' => $invite->invitee->profile_pic,
                'joined_at' => $invite->created_at->format('Y-m-d H:i:s'),
                'joined_at_jalali' => Jalalian::fromCarbon($invite->created_at)->format('Y/m/d'),
            ];
        });
        
        // تعداد کل دعوت‌شدگان
        $totalInvited = $user->invites()->where('invite_status', 'active')->count();
        
        return response()->json([
            'message' => 'Success',
            'referral_code' => $referralCode,
            'invite_link' => $inviteLink,
            'total_invited' => $totalInvited,
            'invited_users' => $invitedUsers,
            'pagination' => [
                'current_page' => $invites->currentPage(),
                'last_page' => $invites->lastPage(),
                'per_page' => $invites->perPage(),
                'total' => $invites->total(),
            ]
        ], 200);
    }

}
