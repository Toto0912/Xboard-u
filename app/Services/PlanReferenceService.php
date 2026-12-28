<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

/** Keep configuration references and plan deletion mutually exclusive. */
class PlanReferenceService
{
    public static function lock(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids,
            fn ($id) => is_numeric($id) && (int) $id > 0))));
        sort($ids, SORT_NUMERIC);

        foreach ($ids as $id) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('v2_plan')->where('id', $id)->update(['id' => DB::raw('id')]);
            }
            if (!Plan::query()->sharedLock()->find($id, ['id'])) {
                throw new ApiException('引用的订阅不存在，请重新选择');
            }
        }
    }

    public static function giftIds(array $rewards = [], array $conditions = []): array
    {
        $ids = [];
        array_walk_recursive($rewards, function ($value, $key) use (&$ids) {
            if ($key === 'plan_id' && is_numeric($value)) {
                $ids[] = (int) $value;
            }
        });
        foreach ((array) ($conditions['allowed_plans'] ?? []) as $id) {
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        return $ids;
    }
}
