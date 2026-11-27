<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailAccount;
use App\Services\Mail\ImapMailboxService;
use App\Services\Mail\MailOutboundService;
use App\Services\Mail\MailServerProvisioner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MailInboxController extends Controller
{
    public function __construct(
        protected ImapMailboxService $mailbox,
        protected MailOutboundService $outbound,
        protected MailServerProvisioner $provisioner,
    ) {}

    public function accounts(Request $request)
    {
        $includeInactive = $request->boolean('all') || $request->boolean('include_inactive');

        if ($includeInactive) {
            $user = $request->user();
            $canManageAccounts = $user && $user->hasAnyPermissionName([
                'mail_accounts.view',
                'mail_accounts.create',
                'mail_accounts.update',
                'mail_accounts.avatar',
                'mail_accounts.delete',
                'support.inbox.manage',
            ]);
            if (! $canManageAccounts) {
                return response()->json([
                    'message' => 'شما دسترسی مدیریت صندوق‌های ایمیل را ندارید.',
                ], 403);
            }
        }

        return $this->success([
            'accounts' => $this->mailbox->listAccounts($includeInactive),
            'domain' => config('mail-inbox.domain', 'zanburak.ir'),
        ]);
    }

    public function storeAccount(Request $request)
    {
        $validated = $request->validate([
            'local_part' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]{0,62}$/i'],
            'label' => ['required', 'string', 'max:100'],
            'from_name' => ['nullable', 'string', 'max:150'],
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'is_active' => ['nullable', 'boolean'],
            'quota_mb' => ['nullable', 'integer', 'min:50', 'max:51200'],
        ], [
            'local_part.regex' => 'نام کاربری ایمیل فقط می‌تواند شامل حروف انگلیسی، اعداد، نقطه، خط تیره و زیرخط باشد.',
            'password.min' => 'رمز عبور ایمیل باید حداقل ۸ کاراکتر باشد.',
        ]);

        $localPart = strtolower(trim($validated['local_part']));
        $domain = strtolower((string) config('mail-inbox.domain', 'zanburak.ir'));
        $address = "{$localPart}@{$domain}";
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;
        $quotaMb = (int) ($validated['quota_mb'] ?? 1024);

        $exists = MailAccount::query()
            ->whereRaw('LOWER(key) = ?', [$localPart])
            ->orWhereRaw('LOWER(address) = ?', [$address])
            ->exists();

        if ($exists) {
            return response()->json([
                'message' => "ایمیل {$address} قبلاً ثبت شده است.",
            ], 422);
        }

        try {
            $this->provisioner->createOrUpdate($address, $validated['password'], $quotaMb);
            if (! $isActive) {
                $this->provisioner->setActive($address, false);
            }

            $mailAccount = DB::transaction(function () use ($localPart, $address, $validated, $isActive, $quotaMb) {
                return MailAccount::create([
                    'key' => $localPart,
                    'address' => $address,
                    'label' => trim($validated['label']),
                    'username' => $address,
                    'password' => $validated['password'],
                    'from_name' => isset($validated['from_name']) && trim($validated['from_name']) !== ''
                        ? trim($validated['from_name'])
                        : null,
                    'is_active' => $isActive,
                    'quota_mb' => $quotaMb,
                ]);
            });

            return response()->json([
                'message' => "صندوق ایمیل {$address} با موفقیت ساخته شد.",
                'account' => $this->mailbox->serializeAccount($mailAccount),
            ], 201);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => $e->getMessage() ?: 'ساخت صندوق ایمیل ناموفق بود.',
            ], 500);
        }
    }

    public function updateAccount(Request $request, string $account)
    {
        $mailAccount = MailAccount::query()->where('key', $account)->first();
        if (! $mailAccount) {
            return response()->json(['message' => 'صندوق ایمیل پیدا نشد.'], 404);
        }

        $validated = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'max:100'],
            'from_name' => ['nullable', 'string', 'max:150'],
            'password' => ['nullable', 'string', 'min:8', 'max:128'],
            'is_active' => ['nullable', 'boolean'],
            'quota_mb' => ['nullable', 'integer', 'min:50', 'max:51200'],
        ], [
            'password.min' => 'رمز عبور ایمیل باید حداقل ۸ کاراکتر باشد.',
        ]);

        try {
            if (! empty($validated['password'])) {
                $this->provisioner->updatePassword($mailAccount->address, $validated['password']);
                $mailAccount->password = $validated['password'];
                if (! $mailAccount->username) {
                    $mailAccount->username = $mailAccount->address;
                }
            }

            if (array_key_exists('is_active', $validated)) {
                $nextActive = (bool) $validated['is_active'];
                if ($nextActive !== (bool) $mailAccount->is_active) {
                    $this->provisioner->setActive($mailAccount->address, $nextActive);
                }
                $mailAccount->is_active = $nextActive;
            }

            if (array_key_exists('label', $validated)) {
                $mailAccount->label = trim($validated['label']);
            }

            if (array_key_exists('from_name', $validated)) {
                $fromName = trim((string) ($validated['from_name'] ?? ''));
                $mailAccount->from_name = $fromName !== '' ? $fromName : null;
            }

            if (array_key_exists('quota_mb', $validated) && $validated['quota_mb'] !== null) {
                $quotaMb = (int) $validated['quota_mb'];
                $this->provisioner->setQuota($mailAccount->address, $quotaMb);
                $mailAccount->quota_mb = $quotaMb;
            }

            $mailAccount->save();

            return $this->success([
                'account' => $this->mailbox->serializeAccount($mailAccount),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => $e->getMessage() ?: 'به‌روزرسانی صندوق ایمیل ناموفق بود.',
            ], 500);
        }
    }

    public function uploadAvatar(Request $request, string $account)
    {
        $mailAccount = MailAccount::query()->where('key', $account)->first();
        if (! $mailAccount) {
            return response()->json(['message' => 'صندوق ایمیل پیدا نشد.'], 404);
        }

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'],
        ], [
            'avatar.required' => 'فایل تصویر الزامی است.',
            'avatar.image' => 'فایل باید یک تصویر باشد.',
            'avatar.max' => 'حجم تصویر نباید بیشتر از ۲ مگابایت باشد.',
        ]);

        try {
            // Delete old avatar if exists
            if ($mailAccount->avatar_path) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($mailAccount->avatar_path);
            }

            $file = $request->file('avatar');
            $ext = $file->getClientOriginalExtension() ?: 'jpg';
            $path = $file->storeAs('mail-avatars', "{$account}.{$ext}", 'public');

            $mailAccount->avatar_path = $path;
            $mailAccount->save();

            return $this->success([
                'avatar_url' => $mailAccount->avatarUrl(),
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'آپلود تصویر ناموفق بود.'], 500);
        }
    }

    public function destroyAccount(string $account)
    {
        $mailAccount = MailAccount::query()->where('key', $account)->first();
        if (! $mailAccount) {
            return response()->json(['message' => 'صندوق ایمیل پیدا نشد.'], 404);
        }

        if (strtolower($mailAccount->address) === strtolower((string) config('mail.from.address'))) {
            return response()->json([
                'message' => 'امکان حذف ایمیل اصلی سیستم وجود ندارد؛ می‌توانید آن را ویرایش یا غیرفعال کنید.',
            ], 422);
        }

        try {
            $this->provisioner->delete($mailAccount->address);
            // Delete avatar file if exists
            if ($mailAccount->avatar_path) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($mailAccount->avatar_path);
            }
            $mailAccount->delete();

            return $this->success([
                'deleted' => true,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => $e->getMessage() ?: 'حذف صندوق ایمیل ناموفق بود.',
            ], 500);
        }
    }

    public function folders(string $account)
    {
        return $this->imap(fn () => [
            'folders' => $this->mailbox->listFolders($this->mailbox->resolveAccount($account)),
        ], $account);
    }

    public function stats(string $account)
    {
        return $this->imap(fn () => $this->mailbox->folderStats($this->mailbox->resolveAccount($account)), $account);
    }

    public function index(Request $request, string $account)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
            'filter' => ['nullable', 'in:all,read,unread'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->imap(function () use ($account, $validated) {
            $result = $this->mailbox->listMessages(
                $this->mailbox->resolveAccount($account),
                $validated['folder'],
                $validated,
            );

            return $result;
        }, $account);
    }

    public function show(Request $request, string $account, int $uid)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
            'mark_read' => ['nullable', 'boolean'],
        ]);

        return $this->imap(function () use ($account, $uid, $validated) {
            return $this->mailbox->getMessage(
                $this->mailbox->resolveAccount($account),
                $validated['folder'],
                $uid,
                (bool) ($validated['mark_read'] ?? true),
            );
        }, $account);
    }

    public function markRead(Request $request, string $account, int $uid)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
        ]);

        return $this->imap(function () use ($account, $uid, $validated) {
            $this->mailbox->markRead(
                $this->mailbox->resolveAccount($account),
                $validated['folder'],
                $uid,
                true,
            );

            return ['marked' => 'read'];
        }, $account);
    }

    public function markUnread(Request $request, string $account, int $uid)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
        ]);

        return $this->imap(function () use ($account, $uid, $validated) {
            $this->mailbox->markRead(
                $this->mailbox->resolveAccount($account),
                $validated['folder'],
                $uid,
                false,
            );

            return ['marked' => 'unread'];
        }, $account);
    }

    public function move(Request $request, string $account, int $uid)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
            'target_folder' => ['required', 'string', 'max:255'],
        ]);

        return $this->imap(function () use ($account, $uid, $validated) {
            $this->mailbox->moveMessage(
                $this->mailbox->resolveAccount($account),
                $validated['folder'],
                $uid,
                $validated['target_folder'],
            );

            return ['moved' => true];
        }, $account);
    }

    public function destroy(Request $request, string $account, int $uid)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
            'permanent' => ['nullable', 'boolean'],
        ]);

        return $this->imap(function () use ($account, $uid, $validated) {
            $this->mailbox->deleteMessage(
                $this->mailbox->resolveAccount($account),
                $validated['folder'],
                $uid,
                (bool) ($validated['permanent'] ?? false),
            );

            return ['deleted' => true];
        }, $account);
    }

    public function reply(Request $request, string $account, int $uid)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:50000', 'required_without:body_html'],
            'body_html' => ['nullable', 'string', 'max:200000', 'required_without:body'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        return $this->imap(function () use ($account, $uid, $validated, $request) {
            $mailAccount = $this->mailbox->resolveAccount($account);
            $detail = $this->mailbox->getMessage($mailAccount, $validated['folder'], $uid, false);
            $message = $detail['message'];

            $replyToEmail = $message['is_outgoing']
                ? ($message['to_addresses'][0]['email'] ?? null)
                : $message['from_email'];

            if (! $replyToEmail) {
                throw new \RuntimeException('Could not determine reply recipient.');
            }

            $this->outbound->sendReply(
                account: $mailAccount,
                toEmail: $replyToEmail,
                toName: $message['is_outgoing']
                    ? ($message['to_addresses'][0]['name'] ?? null)
                    : $message['from_name'],
                subject: $message['subject'],
                body: $validated['body'] ?? '',
                bodyHtml: $validated['body_html'] ?? null,
                uploadedFiles: $request->file('attachments', []),
                inReplyTo: $message['message_id'],
                references: trim(($message['references'] ?? '').' '.($message['message_id'] ?? '')),
            );

            return [
                'sent' => true,
                'replied_by' => [
                    'id' => $request->user()->id,
                    'name' => trim($request->user()->first_name.' '.$request->user()->last_name) ?: $request->user()->username,
                ],
            ];
        }, $account);
    }

    public function compose(Request $request, string $account)
    {
        $validated = $request->validate([
            'to' => ['required', 'email', 'max:255'],
            'to_name' => ['nullable', 'string', 'max:255'],
            'cc' => ['nullable', 'array'],
            'cc.*' => ['email'],
            'subject' => ['required', 'string', 'max:500'],
            'body' => ['nullable', 'string', 'max:50000', 'required_without:body_html'],
            'body_html' => ['nullable', 'string', 'max:200000', 'required_without:body'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        return $this->imap(function () use ($account, $validated, $request) {
            $this->outbound->sendCompose(
                account: $this->mailbox->resolveAccount($account),
                toEmail: $validated['to'],
                toName: $validated['to_name'] ?? null,
                subject: $validated['subject'],
                body: $validated['body'] ?? '',
                bodyHtml: $validated['body_html'] ?? null,
                cc: $validated['cc'] ?? [],
                uploadedFiles: $request->file('attachments', []),
            );

            return ['sent' => true];
        }, $account);
    }

    public function downloadAttachment(Request $request, string $account, int $uid, string $part)
    {
        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:255'],
        ]);

        try {
            $mailAccount = $this->mailbox->resolveAccount($account);
            $file = $this->mailbox->downloadAttachment(
                $mailAccount,
                $validated['folder'],
                $uid,
                $part,
            );

            return response($file['content'], 200, [
                'Content-Type' => $file['mime'],
                'Content-Disposition' => 'attachment; filename="'.addslashes($file['filename']).'"',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['message' => 'Mailbox not found.'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    protected function imap(callable $callback, string $accountKey)
    {
        try {
            $this->mailbox->resolveAccount($accountKey);

            return $this->success($callback());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['message' => 'Mailbox not found.'], 404);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            $message = $e->getMessage();
            if (stripos($message, 'connection failed') !== false) {
                $imap = config('mail-inbox.imap');
                $message = "اتصال IMAP به {$imap['host']}:{$imap['port']} ناموفق بود. "
                    .'روی لوکال معمولاً پورت ۹۹۳ بسته است — بک‌اند را روی سرور اصلی سایت اجرا کنید.';
            }

            return response()->json(['message' => $message], 500);
        }
    }

    protected function success(array $data)
    {
        return response()->json(array_merge(['message' => 'Success'], $data), 200);
    }
}
