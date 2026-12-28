<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AccountLifecycleService
{
    /** Acquire before reading or modifying administrator state, inside a transaction. */
    public function lock(): void
    {
        // A write also acquires SQLite's writer lock before the first read.
        DB::table('v2_account_lifecycle_lock')->where('id', 1)->update(['id' => 1]);
        if (!DB::table('v2_account_lifecycle_lock')->where('id', 1)->exists()) {
            throw new \RuntimeException('Account lifecycle lock missing');
        }
    }

    public function assertActorActive(?int $actorId): void
    {
        if ($actorId !== null && !User::query()->useWritePdo()->whereKey($actorId)->where('is_admin', true)->where('banned', false)->exists()) {
            throw new ApiException('管理员权限已失效，请重新登录', 403);
        }
    }

    public function assertCanDisableAdmins(array $ids, ?int $actorId): void
    {
        if ($actorId !== null && in_array($actorId, array_map('intval', $ids), true)) {
            throw new ApiException('不能封禁、删除或取消当前管理员的管理权限', 409);
        }
        $activeAdmins = User::query()->useWritePdo()->where('is_admin', true)->where('banned', false)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (array_intersect($activeAdmins, $ids) && !array_diff($activeAdmins, $ids)) {
            throw new ApiException('必须保留至少一个有效管理员', 409);
        }
    }

    public function deletionBlockReason(User $user): ?string
    {
        if ($user->is_admin || $user->is_staff) return '管理员或员工不能永久删除';
        foreach (['balance','commission_balance','transfer_enable','u','d','reset_count','t'] as $field) {
            if ((int) $user->{$field} !== 0) return '账号存在资金或流量数据，请停用账号';
        }
        foreach (['plan_id','group_id','invite_user_id','parent_id','telegram_id','last_login_at','last_reset_at','next_reset_at'] as $field) {
            if ($user->{$field} !== null && (int) $user->{$field} !== 0) return '账号存在订阅、身份或历史活动，请停用账号';
        }
        if ($user->expired_at !== null && (int) $user->expired_at !== 0) return '账号存在有效期记录，请停用账号';
        // A never-used account with a live authentication credential is not safe to hard-delete.
        if ($user->tokens()->exists()) return '账号存在登录凭证，请先撤销会话或停用账号';
        $references = [
            'v2_user' => ['invite_user_id','parent_id'],
            'v2_order' => ['user_id','invite_user_id'],
            'v2_commission_log' => ['user_id','invite_user_id'],
            'v2_invite_code' => ['user_id'],
            'v2_stat_user' => ['user_id'],
            'v2_ticket' => ['user_id','last_reply_user_id'],
            'v2_ticket_message' => ['user_id'],
            'v2_user_balance_log' => ['user_id'],
            'v2_commission_balance_log' => ['user_id'],
            'v2_withdrawal' => ['user_id'],
            'v2_withdrawal_message' => ['user_id'],
            'v2_gift_card_usage' => ['user_id','invite_user_id'],
            'v2_gift_card_code' => ['user_id'],
            'v2_traffic_reset_logs' => ['user_id'],
            'v2_user_login_log' => ['user_id'],
        ];
        foreach ($references as $table => $columns) {
            if (!Schema::hasTable($table)) return '关联数据结构未完整升级，暂不能删除账号';
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column) && DB::table($table)->useWritePdo()->where($column, $user->id)->exists()) {
                    return '账号存在关联业务记录，请停用账号';
                }
            }
        }
        // Third-party plugins may hold references outside core tables, even after being disabled.
        // Until a plugin explicitly confirms that its own data does not reference this account,
        // require the operator to retain/disable the account rather than guessing.
        foreach (\App\Models\Plugin::query()->useWritePdo()
            ->whereNotIn('code', \App\Models\Plugin::PROTECTED_PLUGINS)->pluck('code') as $code) {
            if (HookManager::filter('admin.user.destroy.plugin.' . $code, false, $user) !== true) {
                return '存在尚未核实账号关联数据的插件，请停用账号';
            }
        }
        if (!HookManager::filter('admin.user.destroy.allowed', true, $user)) {
            return '插件要求保留该账号';
        }
        return null;
    }

    public function deleteEmptyUser(int $id, ?Request $request = null, ?int $olderThan = null): void
    {
        DB::transaction(function () use ($id, $request, $olderThan) {
            $this->lock();
            $this->assertActorActive($request?->user()?->id);
            $this->assertCanDisableAdmins([$id], $request?->user()?->id);
            $user = User::query()->useWritePdo()->lockForUpdate()->find($id);
            if (!$user) throw new ApiException('用户不存在', 404);
            if ($olderThan !== null && ($user->created_at > $olderThan || (int) $user->expired_at !== 0 || $user->expired_at === null || $user->last_login_at !== null)) {
                throw new ApiException('账号不符合清理条件', 409);
            }
            if ($reason = $this->deletionBlockReason($user)) throw new ApiException($reason, 409);
            HookManager::call('admin.user.destroy.before', ['user' => $user, 'request' => $request]);
            // Recheck after the hook, which may create a reference.
            if ($reason = $this->deletionBlockReason($user->refresh())) throw new ApiException($reason, 409);
            $user->tokens()->delete();
            if (!$user->delete()) throw new \RuntimeException('User delete failed');
            DB::afterCommit(function () use ($user, $request) {
                try {
                    HookManager::call('admin.user.destroy.after', ['user' => $user, 'request' => $request]);
                } catch (\Throwable $e) {
                    \Log::warning('User deletion after hook failed', ['user_id' => $user->id, 'exception' => $e::class]);
                }
            });
        }, 3);
    }
}
