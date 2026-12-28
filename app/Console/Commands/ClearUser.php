<?php

namespace App\Console\Commands;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AccountLifecycleService;
use Illuminate\Console\Command;

class ClearUser extends Command
{
    protected $signature = 'clear:user {--execute : Confirm permanent deletion} {--older-than-days=30 : Minimum account age in days}';
    protected $description = '预览或清理无业务记录的空账号';

    public function handle(AccountLifecycleService $service): int
    {
        $days = filter_var($this->option('older-than-days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 36500]]);
        if ($days === false) {
            $this->error('older-than-days 必须为 1 至 36500 的整数');
            return self::FAILURE;
        }
        $cutoff = time() - $days * 86400;
        $execute = $this->option('execute');
        $eligible = $skipped = $deleted = 0;
        $operation = (string) \Illuminate\Support\Str::uuid();
        User::query()->useWritePdo()->whereNull('plan_id')->where('transfer_enable', 0)
            ->where('expired_at', 0)->whereNull('last_login_at')->where('created_at', '<=', $cutoff)
            ->chunkById(100, function ($users) use ($service, $execute, $cutoff, $operation, &$eligible, &$skipped, &$deleted) {
                foreach ($users as $user) {
                    if ($service->deletionBlockReason($user)) { $skipped++; continue; }
                    $eligible++;
                    if (!$execute) continue;
                    try {
                        $service->deleteEmptyUser($user->id, null, $cutoff);
                        $deleted++;
                        try {
                            \App\Models\AdminAuditLog::insert([
                                'admin_id' => 0, 'action' => 'user.cleanup', 'method' => 'CLI',
                                'uri' => 'console:clear:user', 'target_user_id' => $user->id,
                                'operation_id' => $operation, 'outcome' => 'success',
                                'created_at' => time(), 'updated_at' => time(),
                            ]);
                        } catch (\Throwable $e) {
                            \Log::warning('Account cleanup audit failed', ['user_id' => $user->id, 'exception' => $e::class]);
                        }
                    } catch (ApiException $e) {
                        $skipped++;
                    }
                }
            });
        if ($execute) \Log::info('Account cleanup result', compact('operation', 'eligible', 'skipped', 'deleted'));
        $this->info("模式：" . ($execute ? '执行' : '预览') . "；最短账号年龄 {$days} 天；符合 {$eligible}；跳过 {$skipped}；删除 {$deleted}");
        return self::SUCCESS;
    }
}
