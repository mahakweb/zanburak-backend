<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class MailAccount extends Model
{
    protected $fillable = [
        'key',
        'address',
        'label',
        'username',
        'password',
        'from_name',
        'avatar_path',
        'quota_mb',
        'is_active',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'quota_mb' => 'integer',
        'password' => 'encrypted',
    ];

    public function avatarUrl(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        return Storage::disk('public')->url($this->avatar_path);
    }

    public function credentials(): ?array
    {
        $config = config("mail-inbox.accounts.{$this->key}");
        $config = is_array($config) ? $config : [];

        $username = $this->username ?: ($config['username'] ?? $this->address);
        $password = $this->password ?: ($config['password'] ?? config('mail-inbox.default_password'));

        if (! $username || ! $password) {
            return null;
        }

        return [
            'address' => $this->address,
            'label' => $this->label,
            'username' => $username,
            'password' => $password,
        ];
    }

    public function isConfigured(): bool
    {
        return $this->credentials() !== null && ! empty(config('mail-inbox.imap.host'));
    }

    public function displayFromName(): string
    {
        if (is_string($this->from_name) && trim($this->from_name) !== '') {
            return trim($this->from_name);
        }

        $configured = config("mail-inbox.accounts.{$this->key}.from_name");
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $label = trim((string) $this->label);
        $brand = 'زنبورک';

        if ($label === '') {
            $local = strtok((string) $this->address, '@');

            return $local ?: $brand;
        }

        if (str_contains($label, $brand)) {
            return $label;
        }

        return $label.' '.$brand;
    }
}
