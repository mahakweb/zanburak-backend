<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class MailServerProvisioner
{
    public function isAvailable(): bool
    {
        $binary = (string) config('mail-inbox.provisioner.binary', '/usr/local/sbin/zanburak-mailctl');

        return PHP_OS_FAMILY === 'Linux' && $binary !== '' && file_exists($binary);
    }

    public function createOrUpdate(string $address, string $password, int $quotaMb = 1024): void
    {
        $this->run(['create', strtolower($address), (string) $quotaMb], $password);
    }

    public function updatePassword(string $address, string $password): void
    {
        $this->run(['password', strtolower($address)], $password);
    }

    public function setQuota(string $address, int $quotaMb): void
    {
        $this->run(['quota', strtolower($address), (string) $quotaMb]);
    }

    public function setActive(string $address, bool $active): void
    {
        $this->run([$active ? 'enable' : 'disable', strtolower($address)]);
    }

    public function delete(string $address): void
    {
        $this->run(['delete', strtolower($address)]);
    }

    /**
     * @return array<string, array{used_kb: int, limit_kb: int}>
     */
    public function getUsageMap(): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        try {
            $output = $this->run(['usage']);
        } catch (\Throwable $e) {
            Log::warning('Failed to read mailbox usage', ['error' => $e->getMessage()]);

            return [];
        }

        $map = [];
        foreach (preg_split('/\r?\n/', trim($output)) as $line) {
            if ($line === '' || ! str_contains($line, '|')) {
                continue;
            }
            $parts = explode('|', $line);
            if (count($parts) < 3) {
                continue;
            }
            $addr = strtolower(trim($parts[0]));
            $usedKb = is_numeric($parts[1]) ? (int) $parts[1] : 0;
            $limitKb = is_numeric($parts[2]) ? (int) $parts[2] : 0;
            $map[$addr] = [
                'used_kb' => $usedKb,
                'limit_kb' => $limitKb,
            ];
        }

        return $map;
    }

    protected function run(array $args, ?string $stdin = null): string
    {
        $binary = (string) config('mail-inbox.provisioner.binary', '/usr/local/sbin/zanburak-mailctl');

        if (! $this->isAvailable()) {
            if (app()->environment('local') && PHP_OS_FAMILY !== 'Linux') {
                Log::info('Skipping mailctl provisioning on non-Linux local environment', ['args' => $args]);

                return '';
            }

            throw new \RuntimeException('ابزار مدیریت ایمیل روی سرور نصب نشده است (zanburak-mailctl).');
        }

        $command = [$binary, ...$args];
        $useSudo = (bool) config('mail-inbox.provisioner.use_sudo', true);

        if ($useSudo && (! function_exists('posix_geteuid') || posix_geteuid() !== 0)) {
            array_unshift($command, 'sudo', '-n');
        }

        $process = new Process($command);
        $process->setTimeout(20);

        if ($stdin !== null) {
            $process->setInput($stdin."\n");
        }

        $process->run();

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput() ?: $process->getOutput());
            Log::error('Mail server provisioner failed', [
                'command' => $command,
                'exit_code' => $process->getExitCode(),
                'error' => $error,
            ]);

            throw new \RuntimeException('خطا در اعمال تغییرات روی سرور ایمیل: '.($error ?: 'دسترسی یا پیکربندی سرویس ایمیل را بررسی کنید.'));
        }

        return $process->getOutput();
    }
}
