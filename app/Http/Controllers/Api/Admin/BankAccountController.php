<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserBankAccount;
use App\Services\Bank\IranianBankInspector;
use App\Support\IranianBanks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankAccountController extends Controller
{
    public function __construct(private IranianBankInspector $inspector)
    {
    }

    public function allAccounts(Request $request)
    {
        $perPage = min(max((int) $request->input('perPage', 20), 1), 100);
        $page = max((int) $request->input('page', 1), 1);
        $search = trim((string) $request->input('search', ''));
        $kind = $request->input('kind');
        $bankCode = $request->input('bank_code');
        $isVerified = $request->input('is_verified');
        $isDefault = $request->input('is_default');
        $userId = $request->input('user_id');

        $query = UserBankAccount::query()
            ->with(['user:id,username,first_name,last_name,email,mobile,profile_pic'])
            ->when($userId, fn ($q) => $q->where('user_id', (int) $userId))
            ->when($kind && in_array($kind, ['sheba', 'card', 'account'], true), fn ($q) => $q->where('kind', $kind))
            ->when($bankCode, fn ($q) => $q->where('bank_code', $bankCode))
            ->when($isVerified !== null && $isVerified !== '', fn ($q) => $q->where('is_verified', (bool) (int) $isVerified))
            ->when($isDefault !== null && $isDefault !== '', fn ($q) => $q->where('is_default', (bool) (int) $isDefault))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('number', 'like', "%{$search}%")
                        ->orWhere('owner_name', 'like', "%{$search}%")
                        ->orWhere('bank_name', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($uq) use ($search) {
                            $uq->where('username', 'like', "%{$search}%")
                                ->orWhere('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%")
                                ->orWhere('mobile', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('id');

        $paginated = $query->paginate($perPage, ['*'], 'page', $page);

        $stats = [
            'total' => UserBankAccount::count(),
            'sheba_count' => UserBankAccount::where('kind', 'sheba')->count(),
            'card_count' => UserBankAccount::where('kind', 'card')->count(),
            'account_count' => UserBankAccount::where('kind', 'account')->count(),
            'verified_count' => UserBankAccount::where('is_verified', true)->count(),
            'unverified_count' => UserBankAccount::where('is_verified', false)->count(),
            'users_count' => UserBankAccount::distinct('user_id')->count('user_id'),
        ];

        return response()->json([
            'message' => 'Success',
            'accounts' => $paginated->getCollection()->map(fn (UserBankAccount $account) => $this->adminPayload($account))->values(),
            'pagination' => [
                'total' => $paginated->total(),
                'per_page' => $paginated->perPage(),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
            ],
            'stats' => $stats,
            'banks' => array_values(array_filter(array_map(
                fn ($code) => IranianBanks::find($code),
                array_keys(IranianBanks::all())
            ))),
        ]);
    }

    public function searchUsers(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        $users = User::query()
            ->select('id', 'username', 'first_name', 'last_name', 'email', 'mobile', 'profile_pic')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('username', 'like', "%{$q}%")
                        ->orWhere('first_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('mobile', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return response()->json(['message' => 'Success', 'users' => $users]);
    }

    public function storeForAny(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'kind' => 'required|in:sheba,card,account',
            'number' => 'required|string|max:40',
            'owner_name' => 'required|string|min:3|max:80',
            'bank_code' => 'nullable|string|max:3',
            'is_default' => 'nullable|boolean',
            'is_verified' => 'nullable|boolean',
        ]);

        $result = $this->inspector->inspect($data['number'], $data['kind'], $data['bank_code'] ?? null);
        if (! $result['valid'] || ! $result['bank']) {
            return response()->json(['message' => $result['message']], 422);
        }

        $userId = (int) $data['user_id'];
        if ($this->duplicate($userId, $result['normalized'])) {
            return response()->json(['message' => 'این شماره قبلاً برای این کاربر ذخیره شده است.'], 422);
        }

        $makeDefault = (bool) ($data['is_default'] ?? false)
            || ! UserBankAccount::query()->where('user_id', $userId)->exists();
        $isVerified = array_key_exists('is_verified', $data) ? (bool) $data['is_verified'] : true;

        $account = DB::transaction(function () use ($userId, $data, $result, $makeDefault, $isVerified) {
            if ($makeDefault) {
                UserBankAccount::query()->where('user_id', $userId)->update(['is_default' => false]);
            }

            return UserBankAccount::create([
                'user_id' => $userId,
                'kind' => $result['kind'],
                'bank_code' => $result['bank']['code'],
                'bank_name' => $result['bank']['name'],
                'number' => $result['normalized'],
                'owner_name' => trim($data['owner_name']),
                'is_default' => $makeDefault,
                'is_verified' => $isVerified,
            ]);
        });

        $account->load('user:id,username,first_name,last_name,email,mobile,profile_pic');

        return response()->json([
            'message' => 'حساب بانکی با موفقیت ثبت شد.',
            'account' => $this->adminPayload($account),
        ]);
    }

    public function updateAny(Request $request, UserBankAccount $bankAccount)
    {
        $data = $request->validate([
            'kind' => 'required|in:sheba,card,account',
            'number' => 'required|string|max:40',
            'owner_name' => 'required|string|min:3|max:80',
            'bank_code' => 'nullable|string|max:3',
            'is_default' => 'nullable|boolean',
            'is_verified' => 'nullable|boolean',
        ]);

        $result = $this->inspector->inspect($data['number'], $data['kind'], $data['bank_code'] ?? null);
        if (! $result['valid'] || ! $result['bank']) {
            return response()->json(['message' => $result['message']], 422);
        }
        if ($this->duplicate($bankAccount->user_id, $result['normalized'], $bankAccount->id)) {
            return response()->json(['message' => 'این شماره قبلاً برای این کاربر ذخیره شده است.'], 422);
        }

        $makeDefault = (bool) ($data['is_default'] ?? false) || $bankAccount->is_default;
        $isVerified = array_key_exists('is_verified', $data) ? (bool) $data['is_verified'] : $bankAccount->is_verified;

        DB::transaction(function () use ($bankAccount, $data, $result, $makeDefault, $isVerified) {
            if ($makeDefault) {
                UserBankAccount::query()->where('user_id', $bankAccount->user_id)->update(['is_default' => false]);
            }
            $bankAccount->update([
                'kind' => $result['kind'],
                'bank_code' => $result['bank']['code'],
                'bank_name' => $result['bank']['name'],
                'number' => $result['normalized'],
                'owner_name' => trim($data['owner_name']),
                'is_default' => $makeDefault,
                'is_verified' => $isVerified,
            ]);
        });

        $bankAccount->load('user:id,username,first_name,last_name,email,mobile,profile_pic');

        return response()->json([
            'message' => 'حساب بانکی به‌روزرسانی شد.',
            'account' => $this->adminPayload($bankAccount->fresh('user:id,username,first_name,last_name,email,mobile,profile_pic')),
        ]);
    }

    public function toggleVerify(UserBankAccount $bankAccount)
    {
        $bankAccount->update(['is_verified' => ! $bankAccount->is_verified]);
        $bankAccount->load('user:id,username,first_name,last_name,email,mobile,profile_pic');

        return response()->json([
            'message' => $bankAccount->is_verified ? 'حساب بانکی تایید شد.' : 'تایید حساب بانکی لغو شد.',
            'account' => $this->adminPayload($bankAccount),
        ]);
    }

    public function makeDefaultAny(UserBankAccount $bankAccount)
    {
        DB::transaction(function () use ($bankAccount) {
            UserBankAccount::query()->where('user_id', $bankAccount->user_id)->update(['is_default' => false]);
            $bankAccount->update(['is_default' => true]);
        });

        return response()->json(['message' => 'حساب به‌عنوان پیش‌فرض کاربر تنظیم شد.']);
    }

    public function destroyAny(UserBankAccount $bankAccount)
    {
        $wasDefault = $bankAccount->is_default;
        $userId = $bankAccount->user_id;
        $bankAccount->delete();
        if ($wasDefault) {
            $next = UserBankAccount::query()->where('user_id', $userId)->orderByDesc('id')->first();
            $next?->update(['is_default' => true]);
        }

        return response()->json(['message' => 'حساب بانکی حذف شد.']);
    }

    public function index(Request $request)
    {
        $accounts = UserBankAccount::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'message' => 'Success',
            'accounts' => $accounts->map(fn (UserBankAccount $account) => $this->payload($account))->values(),
            'banks' => array_values(array_filter(array_map(
                fn ($code) => IranianBanks::find($code),
                array_keys(IranianBanks::all())
            ))),
        ]);
    }

    public function forUser(User $username)
    {
        $accounts = UserBankAccount::query()
            ->where('user_id', $username->id)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'message' => 'Success',
            'accounts' => $accounts->map(fn (UserBankAccount $account) => $this->payload($account))->values(),
            'banks' => array_values(array_filter(array_map(
                fn ($code) => IranianBanks::find($code),
                array_keys(IranianBanks::all())
            ))),
        ]);
    }

    public function updateForUser(Request $request, User $username, UserBankAccount $bankAccount)
    {
        $this->belongsTo($username, $bankAccount);
        $data = $request->validate([
            'kind' => 'required|in:sheba,card,account',
            'number' => 'required|string|max:40',
            'owner_name' => 'required|string|min:3|max:80',
            'bank_code' => 'nullable|string|max:3',
            'is_default' => 'nullable|boolean',
        ]);

        $result = $this->inspector->inspect($data['number'], $data['kind'], $data['bank_code'] ?? null);
        if (! $result['valid'] || ! $result['bank']) {
            return response()->json(['message' => $result['message']], 422);
        }
        if ($this->duplicate($username->id, $result['normalized'], $bankAccount->id)) {
            return response()->json(['message' => 'این شماره قبلاً ذخیره شده است.'], 422);
        }

        $makeDefault = (bool) ($data['is_default'] ?? false);
        DB::transaction(function () use ($username, $bankAccount, $data, $result, $makeDefault) {
            if ($makeDefault) {
                UserBankAccount::query()->where('user_id', $username->id)->update(['is_default' => false]);
            }
            $bankAccount->update([
                'kind' => $result['kind'],
                'bank_code' => $result['bank']['code'],
                'bank_name' => $result['bank']['name'],
                'number' => $result['normalized'],
                'owner_name' => trim($data['owner_name']),
                'is_default' => $makeDefault,
                'is_verified' => true,
            ]);
            if (! $makeDefault && ! UserBankAccount::query()->where('user_id', $username->id)->where('is_default', true)->exists()) {
                $bankAccount->update(['is_default' => true]);
            }
        });

        return response()->json([
            'message' => 'حساب بانکی ویرایش شد.',
            'account' => $this->payload($bankAccount->fresh()),
        ]);
    }

    public function destroyForUser(User $username, UserBankAccount $bankAccount)
    {
        $this->belongsTo($username, $bankAccount);
        $wasDefault = $bankAccount->is_default;
        $userId = $bankAccount->user_id;
        $bankAccount->delete();
        if ($wasDefault) {
            $next = UserBankAccount::query()->where('user_id', $userId)->orderByDesc('id')->first();
            $next?->update(['is_default' => true]);
        }

        return response()->json(['message' => 'حساب حذف شد.']);
    }

    public function inspect(Request $request)
    {
        $data = $request->validate([
            'kind' => 'required|in:sheba,card,account',
            'number' => 'nullable|string|max:40',
            'bank_code' => 'nullable|string|max:3',
        ]);

        return response()->json([
            'message' => 'Success',
            'result' => $this->inspector->inspect(
                (string) ($data['number'] ?? ''),
                $data['kind'],
                $data['bank_code'] ?? null
            ),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'kind' => 'required|in:sheba,card,account',
            'number' => 'required|string|max:40',
            'owner_name' => 'required|string|min:3|max:80',
            'bank_code' => 'nullable|string|max:3',
            'is_default' => 'nullable|boolean',
        ]);

        $result = $this->inspector->inspect($data['number'], $data['kind'], $data['bank_code'] ?? null);
        if (! $result['valid'] || ! $result['bank']) {
            return response()->json(['message' => $result['message']], 422);
        }

        $user = $request->user();
        if ($this->duplicate($user->id, $result['normalized'])) {
            return response()->json(['message' => 'این شماره قبلاً ذخیره شده است.'], 422);
        }

        $makeDefault = (bool) ($data['is_default'] ?? false)
            || ! UserBankAccount::query()->where('user_id', $user->id)->exists();

        $account = DB::transaction(function () use ($user, $data, $result, $makeDefault) {
            if ($makeDefault) {
                UserBankAccount::query()->where('user_id', $user->id)->update(['is_default' => false]);
            }

            return UserBankAccount::create([
                'user_id' => $user->id,
                'kind' => $result['kind'],
                'bank_code' => $result['bank']['code'],
                'bank_name' => $result['bank']['name'],
                'number' => $result['normalized'],
                'owner_name' => trim($data['owner_name']),
                'is_default' => $makeDefault,
                'is_verified' => true,
            ]);
        });

        return response()->json([
            'message' => 'حساب بانکی ذخیره شد.',
            'account' => $this->payload($account),
        ]);
    }

    public function update(Request $request, UserBankAccount $bankAccount)
    {
        $this->owns($request, $bankAccount);
        $data = $request->validate([
            'kind' => 'required|in:sheba,card,account',
            'number' => 'required|string|max:40',
            'owner_name' => 'required|string|min:3|max:80',
            'bank_code' => 'nullable|string|max:3',
            'is_default' => 'nullable|boolean',
        ]);

        $result = $this->inspector->inspect($data['number'], $data['kind'], $data['bank_code'] ?? null);
        if (! $result['valid'] || ! $result['bank']) {
            return response()->json(['message' => $result['message']], 422);
        }
        if ($this->duplicate($request->user()->id, $result['normalized'], $bankAccount->id)) {
            return response()->json(['message' => 'این شماره قبلاً ذخیره شده است.'], 422);
        }

        $makeDefault = (bool) ($data['is_default'] ?? false) || $bankAccount->is_default;
        DB::transaction(function () use ($request, $bankAccount, $data, $result, $makeDefault) {
            if ($makeDefault) {
                UserBankAccount::query()->where('user_id', $request->user()->id)->update(['is_default' => false]);
            }
            $bankAccount->update([
                'kind' => $result['kind'],
                'bank_code' => $result['bank']['code'],
                'bank_name' => $result['bank']['name'],
                'number' => $result['normalized'],
                'owner_name' => trim($data['owner_name']),
                'is_default' => $makeDefault,
                'is_verified' => true,
            ]);
        });

        return response()->json([
            'message' => 'حساب بانکی ویرایش شد.',
            'account' => $this->payload($bankAccount->fresh()),
        ]);
    }

    public function makeDefault(Request $request, UserBankAccount $bankAccount)
    {
        $this->owns($request, $bankAccount);
        DB::transaction(function () use ($request, $bankAccount) {
            UserBankAccount::query()->where('user_id', $request->user()->id)->update(['is_default' => false]);
            $bankAccount->update(['is_default' => true]);
        });

        return response()->json(['message' => 'حساب پیش‌فرض شد.']);
    }

    public function destroy(Request $request, UserBankAccount $bankAccount)
    {
        $this->owns($request, $bankAccount);
        $wasDefault = $bankAccount->is_default;
        $userId = $bankAccount->user_id;
        $bankAccount->delete();
        if ($wasDefault) {
            $next = UserBankAccount::query()->where('user_id', $userId)->orderByDesc('id')->first();
            $next?->update(['is_default' => true]);
        }

        return response()->json(['message' => 'حساب حذف شد.']);
    }

    private function duplicate(int $userId, string $number, ?int $exceptId = null): bool
    {
        return UserBankAccount::query()
            ->where('user_id', $userId)
            ->where('number', $number)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists();
    }

    private function belongsTo(User $user, UserBankAccount $account): void
    {
        if ((int) $account->user_id !== (int) $user->id) {
            abort(404);
        }
    }

    private function owns(Request $request, UserBankAccount $account): void
    {
        if ((int) $account->user_id !== (int) $request->user()->id) {
            abort(403, 'این حساب متعلق به شما نیست.');
        }
    }

    private function payload(UserBankAccount $account): array
    {
        $bank = IranianBanks::find($account->bank_code);

        return [
            'id' => $account->id,
            'kind' => $account->kind,
            'number' => $account->number,
            'formatted' => $this->inspector->format($account->kind, $account->number),
            'owner_name' => $account->owner_name,
            'is_default' => (bool) $account->is_default,
            'is_verified' => (bool) $account->is_verified,
            'bank' => $bank,
        ];
    }

    private function adminPayload(UserBankAccount $account): array
    {
        return array_merge($this->payload($account), [
            'user_id' => $account->user_id,
            'user' => $account->user ? [
                'id' => $account->user->id,
                'username' => $account->user->username,
                'first_name' => $account->user->first_name,
                'last_name' => $account->user->last_name,
                'full_name' => trim(($account->user->first_name ?? '') . ' ' . ($account->user->last_name ?? '')),
                'email' => $account->user->email,
                'mobile' => $account->user->mobile,
                'profile_pic' => $account->user->profile_pic,
            ] : null,
            'created_at' => $account->created_at,
            'updated_at' => $account->updated_at,
        ]);
    }
}
