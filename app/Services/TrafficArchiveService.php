<?php

namespace App\Services;

use App\Models\StatServer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class TrafficArchiveService
{
    public const TABLE = 'v2_stat_traffic_archive';

    public static function detailRetentionStart(?int $now = null): int
    {
        return strtotime('-2 month', $now ?? time());
    }

    /** Move old daily server statistics into a compact, permanent site-wide archive.
     * Row locks and a single transaction preserve late arriving traffic increments.
     */
    public function archiveBefore(int $cutoff): void
    {
        do {
            $count = DB::transaction(function () use ($cutoff) {
                $rows = StatServer::query()->where('record_at', '<', $cutoff)
                    ->orderBy('id')->limit(500)->lockForUpdate()
                    ->get(['id', 'record_at', 'record_type', 'u', 'd']);
                $days = [];
                foreach ($rows as $row) {
                    // Monthly records overlap daily traffic; only daily records count.
                    if ($row->record_type !== 'd') {
                        continue;
                    }
                    $day = (int) $row->record_at;
                    $days[$day] ??= ['u' => 0, 'd' => 0];
                    $days[$day]['u'] += (int) $row->u;
                    $days[$day]['d'] += (int) $row->d;
                }
                ksort($days, SORT_NUMERIC);
                foreach ($days as $day => $totals) {
                    DB::table(self::TABLE)->insertOrIgnore(['record_at' => $day, 'u' => 0, 'd' => 0]);
                    DB::table(self::TABLE)->where('record_at', $day)->incrementEach($totals);
                }
                if ($rows->isNotEmpty()) {
                    StatServer::whereIn('id', $rows->pluck('id'))->delete();
                }
                return $rows->count();
            }, 3);
        } while ($count === 500);
    }

    /** One SQL snapshot of both raw and archived daily data avoids double-counting during migration. */
    public function dailyRows(?int $start = null, ?int $end = null): Builder
    {
        $live = DB::table((new StatServer())->getTable())->where('record_type', 'd')->select('record_at', 'u', 'd');
        $archive = DB::table(self::TABLE)->select('record_at', 'u', 'd');
        foreach ([$live, $archive] as $query) {
            if ($start !== null) {
                $query->where('record_at', '>=', $start);
            }
            if ($end !== null) {
                $query->where('record_at', '<', $end);
            }
        }
        return DB::query()->fromSub($live->unionAll($archive), 'daily_traffic');
    }
}
