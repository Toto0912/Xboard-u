<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Models\Coupon;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\NodeSyncService;
use App\Services\PlanReferenceService;
use App\Services\PlanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PlanController extends Controller
{
    public function fetch(Request $request)
    {
        $plans = Plan::orderBy('sort', 'ASC')
            ->with([
                'group:id,name'
            ])
            ->withCount([
                'users',
                'users as active_users_count' => function ($query) {
                    $query->where(function ($q) {
                        $q->where('expired_at', '>', time())
                          ->orWhereNull('expired_at');
                    });
                }
            ])
            ->get();

        return $this->success($plans);
    }

    public function save(PlanSave $request)
    {
        $params = $request->planAttributes();
        
        if ($request->input('id')) {
            try {
                return DB::transaction(function () use ($request, $params) {
                    $plan = Plan::query()->lockForUpdate()->find($params['id']);
                    if (!$plan) {
                        return $this->fail([400202, '该订阅不存在']);
                    }
                    $plan->fill($params);
                    if ($plan->sell && $plan->isDirty(['group_id', 'prices'])
                        && ($error = PlanService::saleConfigurationError($plan, true))) {
                        return $this->fail([422, $error]);
                    }
                    if ($request->boolean('force_update')) {
                        $this->updatePlanUsers($plan);
                    }
                    $plan->save();
                    return $this->success(true);
                }, 3);
            } catch (\Exception $e) {
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }
        if (!Plan::create($params)) {
            return $this->fail([500, '创建失败']);
        }
        return $this->success(true);
    }

    private function updatePlanUsers(Plan $plan): void
    {
        $updates = [
            'group_id' => $plan->group_id,
            'transfer_enable' => $plan->transfer_enable * 1073741824,
            'speed_limit' => $plan->speed_limit,
            'device_limit' => $plan->device_limit,
        ];
        $groups = [];
        User::where('plan_id', $plan->id)->select('id', 'group_id')->lockForUpdate()
            ->chunkById(500, function ($users) use ($updates, &$groups) {
                foreach ($users as $user) {
                    $groups[(int) $user->group_id] = true;
                }
                $groups[(int) $updates['group_id']] = true;
                User::whereIntegerInRaw('id', $users->modelKeys())->update($updates);
            });
        unset($groups[0]);
        if ($groups) {
            DB::afterCommit(fn () => NodeSyncService::queueRosterRefreshes(array_keys($groups)));
        }
    }

    public function drop(Request $request)
    {
        $id = $request->validate(['id' => 'required|integer|min:1'])['id'];

        return DB::transaction(function () use ($id) {
            // SQLite ignores row locks; acquire its writer lock before reading references.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('v2_plan')->where('id', $id)->update(['id' => DB::raw('id')]);
            }
            $plan = Plan::lockForUpdate()->find($id);
            if (!$plan) {
                return $this->fail([400202, '该订阅不存在']);
            }
            if (Order::where('plan_id', $id)->exists()) {
                return $this->fail([400201, '该订阅下存在订单无法删除']);
            }
            if (User::where('plan_id', $id)->exists()) {
                return $this->fail([400201, '该订阅下存在用户无法删除']);
            }
            $trial = \App\Models\Setting::query()->useWritePdo()->where('name', 'try_out_plan_id')->first();
            if ((int) ($trial?->value ?? config('v2board.try_out_plan_id', 0)) === (int) $id) {
                return $this->fail([400201, '该订阅正在作为试用套餐使用，无法删除']);
            }
            if ($this->isReferencedByCouponOrGiftCard($id)) {
                return $this->fail([400201, '该订阅仍被优惠券或礼品卡引用，无法删除']);
            }
            return $this->success($plan->delete());
        }, 3);
    }

    private function isReferencedByCouponOrGiftCard($planId): bool
    {
        $planId = (int) $planId;
        foreach (Coupon::whereNotNull('limit_plan_ids')->get(['id', 'limit_plan_ids']) as $coupon) {
            $limitPlanIds = is_array($coupon->limit_plan_ids) ? $coupon->limit_plan_ids : [];
            foreach ($limitPlanIds as $limitPlanId) {
                if (is_numeric($limitPlanId) && (int) $limitPlanId === $planId) {
                    return true;
                }
            }
        }
        foreach (GiftCardTemplate::all(['id', 'rewards', 'conditions']) as $template) {
            if (in_array($planId, $this->giftCardPlanIds($template), true)) {
                return true;
            }
        }
        return false;
    }

    private function giftCardPlanIds(GiftCardTemplate $template): array
    {
        return PlanReferenceService::giftIds($template->rewards ?? [], $template->conditions ?? []);
    }

    public function update(Request $request)
    {
        $updateData = $request->only([
            'show',
            'renew',
            'sell'
        ]);

        $id = $request->validate(['id' => 'required|integer|min:1'])['id'];
        foreach ($updateData as $field => $value) {
            $parsed = is_array($value) ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                return $this->fail([422, '参数错误']);
            }
            $updateData[$field] = $parsed;
        }

        try {
            return DB::transaction(function () use ($id, $updateData) {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    DB::table('v2_plan')->where('id', $id)->update(['id' => DB::raw('id')]);
                }
                $plan = Plan::lockForUpdate()->find($id);
                if (!$plan) {
                    return $this->fail([400202, '该订阅不存在']);
                }
                $plan->fill($updateData);
                if ($plan->sell && (($updateData['sell'] ?? false) || ($updateData['show'] ?? false))
                    && ($error = PlanService::saleConfigurationError($plan, true))) {
                    return $this->fail([422, $error]);
                }
                $plan->save();
                return $this->success(true);
            }, 3);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array|list',
            'ids.*' => 'integer|min:1|distinct'
        ]);

        try {
            DB::beginTransaction();
            foreach ($params['ids'] as $k => $v) {
                $plan = Plan::find($v);
                if (!$plan || !$plan->update(['sort' => $k + 1])) {
                    throw new \Exception();
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }
}
