<?php

namespace App\Console\Commands;

use App\Models\MailLog;
use Illuminate\Console\Command;

class CleanupHistory extends Command
{
    protected $signature = 'cleanup:history';
    protected $description = 'Prune old mail delivery logs, failed jobs and expired API sessions';

    public function handle(): int
    {
        $mailDays = (int) admin_setting('mail_log_retention_days', 90);
        if ($mailDays > 0) {
            $cutoff = time() - $mailDays * 86400;
            do {
                $ids = MailLog::where('created_at', '<', $cutoff)->orderBy('id')->limit(1000)->pluck('id');
                if ($ids->isNotEmpty()) {
                    MailLog::whereIn('id', $ids)->delete();
                }
            } while ($ids->count() === 1000);
        }

        $result = self::SUCCESS;
        $failedDays = (int) admin_setting('failed_jobs_retention_days', 30);
        if ($failedDays > 0 && $this->call('queue:prune-failed', ['--hours' => $failedDays * 24]) !== self::SUCCESS) {
            $result = self::FAILURE;
        }
        $expiredDays = (int) admin_setting('expired_token_retention_days', 1);
        if ($expiredDays > 0 && $this->call('sanctum:prune-expired', ['--hours' => $expiredDays * 24]) !== self::SUCCESS) {
            $result = self::FAILURE;
        }
        return $result;
    }
}
