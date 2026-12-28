<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\Stat;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\User;
use App\Services\DashboardMetricsService;
use App\Services\TrafficArchiveService;
use App\Services\StatisticalService;
use Illuminate\Http\Request;

class StatController extends Controller
{
    private $service;
    private $metrics;

    public function __construct(StatisticalService $service, DashboardMetricsService $metrics)
    {
        $this->service = $service;
        $this->metrics = $metrics;
    }
    public function getRanking(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:server_traffic_rank,user_consumption_rank,invite_rank',
            'limit' => 'sometimes|integer|min:1|max:100',
            'start_at' => 'required_with:end_at|integer|min:0',
            'end_at' => 'required_with:start_at|integer|gt:start_at',
        ]);
        $this->service->setStartAt($data['start_at'] ?? now()->startOfDay()->timestamp);
        $this->service->setEndAt($data['end_at'] ?? now()->tomorrow()->startOfDay()->timestamp);
        return $this->success($this->service->getRanking($data['type'], (int) ($data['limit'] ?? 20)));
    }

    public function getOverride(Request $request)
    {
        return $this->success($this->metrics->overrideData());
    }

    /**
     * Get daily aggregated server traffic for a date range.
     *
     * @param Request $request
     * @return array
     */
    public function getDailyTraffic(Request $request)
    {
        $data = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $start = \Carbon\Carbon::parse($data['start_date'])->startOfDay();
        $end = \Carbon\Carbon::parse($data['end_date'])->startOfDay()->addDay();
        if ($start->diffInDays($end) > 366) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'end_date' => 'Date range cannot exceed 366 days.',
            ]);
        }

        $records = app(TrafficArchiveService::class)->dailyRows($start->timestamp, $end->timestamp)
            ->selectRaw('record_at, SUM(u) as upload, SUM(d) as download')
            ->groupBy('record_at')->orderBy('record_at')->cursor();
        $days = [];
        foreach ($records as $record) {
            $date = date('Y-m-d', (int) $record->record_at);
            $days[$date] ??= ['upload' => 0, 'download' => 0];
            $days[$date]['upload'] += (int) $record->upload;
            $days[$date]['download'] += (int) $record->download;
        }
        $result = [];
        for ($day = $start->copy(); $day->lt($end); $day->addDay()) {
            $date = $day->toDateString();
            $upload = $days[$date]['upload'] ?? 0;
            $download = $days[$date]['download'] ?? 0;
            $result[] = ['date' => $date, 'upload' => $upload, 'download' => $download,
                'total' => $upload + $download];
        }
        return $this->success($result);
    }

    /**
     * Get order statistics with filtering and pagination
     *
     * @param Request $request
     * @return array
     */
    public function getOrder(Request $request)
    {
        $data = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'type' => 'nullable|in:paid_total,paid_count,commission_total,commission_count',
        ]);
        $now = time();
        $startDate = $data['start_date'] ?? date('Y-m-d', strtotime('-365 days', $now));
        $endDate = $data['end_date'] ?? date('Y-m-d', $now);
        if ($endDate < $startDate) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'end_date' => 'End date must be after or equal to start date.',
            ]);
        }
        $startTs = strtotime($startDate . ' 00:00:00');
        $endTs = strtotime($endDate . ' 23:59:59');
        if (($endTs - $startTs) / 86400 > 367) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'end_date' => 'Date range cannot exceed 366 days.',
            ]);
        }

        $base = Stat::where('record_type', 'd')->whereBetween('record_at', [$startTs, $endTs]);
        $totals = (clone $base)
            ->selectRaw('COALESCE(SUM(paid_total), 0) as paid_total, COALESCE(SUM(paid_count), 0) as paid_count, COALESCE(SUM(commission_total), 0) as commission_total, COALESCE(SUM(commission_count), 0) as commission_count')
            ->first();
        $statistics = (clone $base)
            ->orderBy('record_at', 'DESC')
            ->get(['record_at', 'paid_total', 'paid_count', 'commission_total', 'commission_count']);

        $summary = [
            'paid_total' => (int) ($totals->paid_total ?? 0),
            'paid_count' => (int) ($totals->paid_count ?? 0),
            'commission_total' => (int) ($totals->commission_total ?? 0),
            'commission_count' => (int) ($totals->commission_count ?? 0),
            'start_date' => $data['start_date'] ?? ($statistics->isEmpty() ? null : date('Y-m-d', $statistics->last()->record_at)),
            'end_date' => $data['end_date'] ?? ($statistics->isEmpty() ? null : date('Y-m-d', $statistics->first()->record_at)),
            'avg_paid_amount' => 0,
            'avg_commission_amount' => 0
        ];

        $dailyStats = [];
        foreach ($statistics as $statistic) {
            $date = date('Y-m-d', $statistic['record_at']);
            $dailyData = [
                'date' => $date,
                'paid_total' => $statistic['paid_total'],
                'paid_count' => $statistic['paid_count'],
                'commission_total' => $statistic['commission_total'],
                'commission_count' => $statistic['commission_count'],
                'avg_order_amount' => $statistic['paid_count'] > 0 ? round($statistic['paid_total'] / $statistic['paid_count'], 2) : 0,
                'avg_commission_amount' => $statistic['commission_count'] > 0 ? round($statistic['commission_total'] / $statistic['commission_count'], 2) : 0
            ];

            if ($data['type'] ?? null) {
                $dailyStats[] = [
                    'date' => $date,
                    'value' => $statistic[$data['type']],
                    'type' => $this->getTypeLabel($data['type'])
                ];
            } else {
                $dailyStats[] = $dailyData;
            }
        }

        // Calculate averages for summary
        if ($summary['paid_count'] > 0) {
            $summary['avg_paid_amount'] = round($summary['paid_total'] / $summary['paid_count'], 2);
        }
        if ($summary['commission_count'] > 0) {
            $summary['avg_commission_amount'] = round($summary['commission_total'] / $summary['commission_count'], 2);
        }

        // Add percentage calculations to summary
        $summary['commission_rate'] = $summary['paid_total'] > 0
            ? round(($summary['commission_total'] / $summary['paid_total']) * 100, 2)
            : 0;

        return $this->success([
            'list' => array_reverse($dailyStats),
            'summary' => $summary,
        ]);
    }

    /**
     * Get human readable label for statistic type
     *
     * @param string $type
     * @return string
     */
    private function getTypeLabel(string $type): string
    {
        return match ($type) {
            'paid_total' => '收款金额',
            'paid_count' => '收款笔数',
            'commission_total' => '佣金金额(已发放)',
            'commission_count' => '佣金笔数(已发放)',
            default => $type
        };
    }

    // 获取当日实时流量排行
    public function getServerLastRank()
    {
        $start = now()->startOfDay();
        $data = $this->service->getServerRank($start->timestamp, $start->copy()->addDay()->timestamp);
        return $this->success(data: $data);
    }
    // 获取昨日节点流量排行
    public function getServerYesterdayRank()
    {
        $data = $this->service->getServerRank('yesterday');
        return $this->success($data);
    }

    public function getStatUser(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|min:1'
        ]);
        [$page, $pageSize] = \App\Support\AdminListQuery::paginateParams($request, 'page', 'pageSize', 10, 100);

        $retentionStart = TrafficArchiveService::detailRetentionStart();
        $records = StatUser::orderBy('record_at', 'DESC')
            ->where('user_id', $request->integer('user_id'))
            ->where('record_type', 'd')
            ->where('record_at', '>=', $retentionStart)
            ->paginate($pageSize, ['*'], 'page', $page);

        $data = $records->items();
        return response()->json([
            'status' => 'success',
            'message' => '操作成功',
            'data' => $data,
            'total' => $records->total(),
            'current_page' => $records->currentPage(),
            'per_page' => $records->perPage(),
            'last_page' => $records->lastPage(),
            'retention_start' => $retentionStart,
        ]);
    }

    public function getStatRecord(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:paid_total,commission_total,register_count',
            'start_at' => 'required_with:end_at|integer|min:0',
            'end_at' => 'required_with:start_at|integer|gt:start_at',
        ]);
        $today = now()->startOfDay();
        $this->service->setStartAt($data['start_at'] ?? $today->timestamp);
        $this->service->setEndAt($data['end_at'] ?? $today->copy()->addDay()->timestamp);
        return $this->success($this->service->getStatRecord($data['type']));
    }

    /**
     * Get comprehensive statistics data including income, users, and growth rates
     */
    public function getStats()
    {
        return $this->success($this->metrics->statsData());
    }

    /**
     * Get traffic ranking data for nodes or users
     * 
     * @param Request $request
     * @return array
     */
    public function getTrafficRank(Request $request)
    {
        $request->validate([
            'type' => 'required|in:node,user',
            'start_time' => 'nullable|integer|min:1000000000|max:9999999999',
            'end_time' => 'nullable|integer|min:1000000000|max:9999999999'
        ]);

        $type = $request->input('type');
        $requestedStart = (int) $request->input('start_time', strtotime('-7 days'));
        $endDate = (int) $request->input('end_time', time());
        $retentionStart = TrafficArchiveService::detailRetentionStart();
        $startDate = max($requestedStart, $retentionStart);
        $previousStartDate = $requestedStart - ($endDate - $requestedStart);
        $previousEndDate = $requestedStart;
        $previousStart = max($previousStartDate, $retentionStart);
        $hasPrevious = $previousEndDate > $previousStart;

        $model = $type === 'node' ? StatServer::class : StatUser::class;
        $column = $type === 'node' ? 'server_id' : 'user_id';

        $currentData = $startDate <= $endDate
            ? $model::selectRaw("{$column} as id, SUM(u + d) as value")
                ->where('record_type', 'd')
                ->where('record_at', '>=', $startDate)
                ->where('record_at', '<=', $endDate)
                ->groupBy($column)
                ->orderBy('value', 'DESC')
                ->limit(10)
                ->get()
            : collect();

        $previousData = ($hasPrevious && $currentData->isNotEmpty())
            ? $model::selectRaw("{$column} as id, SUM(u + d) as value")
                ->where('record_type', 'd')
                ->where('record_at', '>=', $previousStart)
                ->where('record_at', '<', $previousEndDate)
                ->whereIn($column, $currentData->pluck('id'))
                ->groupBy($column)
                ->get()
                ->keyBy('id')
            : collect();

        $result = [];
        $ids = $currentData->pluck('id');
        $names = $type === 'node'
            ? Server::whereIn('id', $ids)->pluck('name', 'id')
            : User::whereIn('id', $ids)->pluck('email', 'id');

        foreach ($currentData as $data) {
            $previousValue = isset($previousData[$data->id]) ? $previousData[$data->id]->value : 0;
            $change = $previousValue > 0 ? round(($data->value - $previousValue) / $previousValue * 100, 1) : 0;

            $result[] = [
                'id' => (string) $data->id,
                'name' => $names[$data->id] ?? ($type === 'node' ? "Node {$data->id}" : "User {$data->id}"),
                'value' => $data->value,
                'previousValue' => $previousValue,
                'change' => $change,
                'timestamp' => date('c', $endDate)
            ];
        }

        return response()->json([
            'status' => 'success',
            'message' => '操作成功',
            'timestamp' => date('c'),
            'data' => $result,
            'retention_start' => $retentionStart,
            'truncated' => $requestedStart < $retentionStart,
        ]);
    }
}
