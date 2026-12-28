<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\TrafficResetLog;
use App\Services\TrafficResetService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class ResetTraffic extends Command
{
  protected $signature = 'reset:traffic {--fix-null : 修正模式，重新计算next_reset_at为null的用户} {--force : 强制模式，重新计算所有用户的重置时间} {--all : 存量修复模式，重算所有有套餐用户的next_reset_at（含封禁与已过期用户）}';

  protected $description = '流量重置 - 处理所有需要重置的用户';

  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
    parent::__construct();
  }

  public function handle(): int
  {
    $fixNull = $this->option('fix-null');
    $force = $this->option('force');
    $all = $this->option('all');

    $this->info('🚀 开始执行流量重置任务...');

    if ($all) {
      $this->warn('🩹 存量修复模式 - 将重新计算所有有套餐用户的重置时间（含封禁与已过期用户）');
    } elseif ($fixNull) {
      $this->warn('🔧 修正模式 - 将重新计算next_reset_at为null的用户');
    } elseif ($force) {
      $this->warn('⚡ 强制模式 - 将重新计算所有用户的重置时间');
    }

    try {
      $result = $all ? $this->recalculate(false, true)
        : (($fixNull || $force) ? $this->recalculate($fixNull) : $this->performReset());
      $this->displayResults($result, $all || $fixNull || $force);
      return self::SUCCESS;

    } catch (\Exception $e) {
      $this->error("❌ 任务执行失败: {$e->getMessage()}");

      Log::error('流量重置命令执行失败', [
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);

      return self::FAILURE;
    }
  }

  private function displayResults(array $result, bool $isSpecialMode): void
  {
    $this->info("✅ 任务完成！\n");

    if ($isSpecialMode) {
      $this->displayFixResults($result);
    } else {
      $this->displayExecutionResults($result);
    }
  }

  private function displayFixResults(array $result): void
  {
    $this->info("📊 修正结果统计:");
    $this->info("🔍 发现用户总数: {$result['total_found']}");
    $this->info("✅ 成功修正数量: {$result['total_fixed']}");
    $this->info("⏱️  总执行时间: {$result['duration']} 秒");

    if ($result['error_count'] > 0) {
      $this->warn("⚠️  错误数量: {$result['error_count']}");
      $this->warn("详细错误信息请查看日志");
    } else {
      $this->info("✨ 无错误发生");
    }

    if ($result['total_found'] > 0) {
      $avgTime = round($result['duration'] / $result['total_found'], 4);
      $this->info("⚡ 平均处理速度: {$avgTime} 秒/用户");
    }
  }

  private function displayExecutionResults(array $result): void
  {
    $this->info("📊 执行结果统计:");
    $this->info("👥 处理用户总数: {$result['total_processed']}");
    $this->info("🔄 重置用户数量: {$result['total_reset']}");
    $this->info("⏱️  总执行时间: {$result['duration']} 秒");

    if ($result['error_count'] > 0) {
      $this->warn("⚠️  错误数量: {$result['error_count']}");
      $this->warn("详细错误信息请查看日志");
    } else {
      $this->info("✨ 无错误发生");
    }

    if ($result['total_processed'] > 0) {
      $avgTime = round($result['duration'] / $result['total_processed'], 4);
      $this->info("⚡ 平均处理速度: {$avgTime} 秒/用户");
    }
  }

  private function eligibleUsers(int $now): Builder
  {
    return User::whereNotNull('plan_id')
      ->where('banned', 0)
      ->where(function ($query) use ($now) {
        $query->where('expired_at', '>', $now)->orWhereNull('expired_at');
      });
  }

  private function performReset(): array
  {
    $startTime = microtime(true);
    $now = time();
    $query = $this->eligibleUsers($now)->where('next_reset_at', '<=', $now);
    $total = $query->count();
    $processed = $reset = $errors = 0;

    if ($total === 0) {
      $this->info("😴 当前没有需要重置的用户");
    } else {
      $this->info("找到 {$total} 个需要重置的用户");
      // Each reset changes the predicate. Advance by primary key, not offset.
      foreach ($query->lazyById(200) as $user) {
        $processed++;
        try {
          $reset += (int) $this->trafficResetService->checkAndReset($user, TrafficResetLog::SOURCE_CRON);
        } catch (\Exception $e) {
          $errors++;
          Log::error('用户流量重置失败', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
      }
    }

    return [
      'total_processed' => $processed,
      'total_reset' => $reset,
      'error_count' => $errors,
      'duration' => round(microtime(true) - $startTime, 2),
    ];
  }

  private function recalculate(bool $onlyMissing, bool $includeInactive = false): array
  {
    $startTime = microtime(true);
    $query = ($includeInactive ? User::whereNotNull('plan_id') : $this->eligibleUsers(time()))
      ->with('plan:id,name,reset_traffic_method');
    if ($onlyMissing) {
      $query->whereNull('next_reset_at');
    }
    $users = $query->get();
    $total = $users->count();
    if (!$total) {
      $this->info($onlyMissing ? "✅ 没有发现next_reset_at为null的用户" : "✅ 没有发现需要处理的用户");
    } else {
      $this->info($onlyMissing
        ? "🔧 发现 {$total} 个next_reset_at为null的用户，开始修正..."
        : "⚡ 发现 {$total} 个用户，开始重新计算重置时间...");
    }

    $fixed = $errors = 0;
    foreach ($users as $user) {
      try {
        $next = $this->trafficResetService->calculateNextResetTime($user);
        $target = $next ? $next->timestamp : null;
        if ($target !== null && (int) $user->next_reset_at === $target) {
          continue;
        }
        $user->next_reset_at = $target;
        $user->save();
        $fixed++;
      } catch (\Exception $e) {
        $errors++;
        Log::error($onlyMissing ? '修正用户next_reset_at失败' : '强制重新计算用户next_reset_at失败',
          ['user_id' => $user->id, 'error' => $e->getMessage()]);
      }
    }

    return [
      'total_found' => $total,
      'total_fixed' => $fixed,
      'error_count' => $errors,
      'duration' => round(microtime(true) - $startTime, 2),
    ];
  }
}
