<?php

namespace App\Services;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Withdrawal;

class DashboardMetricsService
{
    public function trafficTotals(?int $start, int $now): array
    {
        $query = app(TrafficArchiveService::class)->dailyRows($start, $now);
        $totals = $query->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')->first();
        return [
            'upload' => $totals->upload ?? 0,
            'download' => $totals->download ?? 0,
            'total' => $totals->total ?? 0,
        ];
    }

    public function overview(int $todayStart, int $monthStart): array
    {
        $now = time();
        $online = app(DeviceStateService::class)->onlineSummary();

        return [
            'onlineNodes' => ServerService::countOnlineServers(),
            'onlineDevices' => $online['devices'],
            'onlineUsers' => $online['users'],
            'todayTraffic' => $this->trafficTotals($todayStart, $now),
            'monthTraffic' => $this->trafficTotals($monthStart, $now),
            'totalTraffic' => $this->trafficTotals(null, $now),
        ];
    }

    public function commissionPendingCount(): int
    {
        return Order::where('commission_status', 0)
            ->whereNotNull('invite_user_id')
            ->whereIn('status', Order::COMMISSION_ELIGIBLE_STATUSES)
            ->where('commission_balance', '>', 0)
            ->count();
    }

    public function paidIncome(int $start, int $end): int
    {
        return (int) Order::where('paid_at', '>=', $start)
            ->where('paid_at', '<', $end)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->sum('total_amount');
    }

    public function withdrawalTotals(int $monthStart, int $previousMonthStart, int $now): array
    {
        $paid = Withdrawal::where('status', Withdrawal::STATUS_PAID);
        return [
            'month_paid' => (int) (clone $paid)->where('paid_at', '>=', $monthStart)->where('paid_at', '<', $now)->sum('amount'),
            'last_month_paid' => (int) (clone $paid)->where('paid_at', '>=', $previousMonthStart)->where('paid_at', '<', $monthStart)->sum('amount'),
            'pending_review' => (int) Withdrawal::where('status', Withdrawal::STATUS_PENDING_REVIEW)->sum('amount'),
            'pending_payment' => (int) Withdrawal::whereIn('status', [Withdrawal::STATUS_PENDING_PAYMENT, Withdrawal::STATUS_PAYMENT_FAILED])->sum('amount'),
        ];
    }

    public function overrideData(): array
    {
        $now = time();
        $today = strtotime('today');
        $month = strtotime(date('Y-m-01', $now));
        $lastMonth = strtotime('-1 month', $month);
        $summary = $this->overview($today, $month);
        $withdrawal = $this->withdrawalTotals($month, $lastMonth, $now);

        return [
            'month_income' => $this->paidIncome($month, $now),
            'month_register_total' => User::where('created_at', '>=', $month)
                ->where('created_at', '<', $now)
                ->count(),
            'ticket_pending_total' => Ticket::where('status', 0)->count(),
            'commission_pending_total' => $this->commissionPendingCount(),
            'day_income' => $this->paidIncome($today, $now),
            'last_month_income' => $this->paidIncome($lastMonth, $month),
            'commission_month_payout' => CommissionLog::where('created_at', '>=', $month)
                ->where('created_at', '<', $now)
                ->sum('get_amount'),
            'commission_last_month_payout' => CommissionLog::where('created_at', '>=', $lastMonth)
                ->where('created_at', '<', $month)
                ->sum('get_amount'),
            // Legacy commission_*_payout fields mean credited commission, not external payment.
            'commission_month_withdrawal_paid' => $withdrawal['month_paid'],
            'commission_last_month_withdrawal_paid' => $withdrawal['last_month_paid'],
            'commission_withdrawal_pending_review' => $withdrawal['pending_review'],
            'commission_withdrawal_pending_payment' => $withdrawal['pending_payment'],
            // 新增统计数据
            'online_nodes' => $summary['onlineNodes'],
            'online_devices' => $summary['onlineDevices'],
            'online_users' => $summary['onlineUsers'],
            'today_traffic' => $summary['todayTraffic'],
            'month_traffic' => $summary['monthTraffic'],
            'total_traffic' => $summary['totalTraffic'],
        ];
    }

    public function statsData(): array
    {
        $now = time();
        $currentMonthStart = strtotime(date('Y-m-01', $now));
        $lastMonthStart = strtotime('-1 month', $currentMonthStart);
        $twoMonthsAgoStart = strtotime('-2 month', $currentMonthStart);
        $todayStart = strtotime('today');
        $yesterdayStart = strtotime('-1 day', $todayStart);

        $summary = $this->overview($todayStart, $currentMonthStart);

        // Use the same recognition date and statuses as the daily order report.
        $todayIncome = $this->paidIncome($todayStart, $now);
        $yesterdayIncome = $this->paidIncome($yesterdayStart, $todayStart);
        $currentMonthIncome = $this->paidIncome($currentMonthStart, $now);
        $lastMonthIncome = $this->paidIncome($lastMonthStart, $currentMonthStart);
        $twoMonthsAgoIncome = $this->paidIncome($twoMonthsAgoStart, $lastMonthStart);

        $lastMonthCommissionPayout = CommissionLog::where('created_at', '>=', $lastMonthStart)
            ->where('created_at', '<', $currentMonthStart)
            ->sum('get_amount');
        $currentMonthCommissionPayout = CommissionLog::where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', $now)
            ->sum('get_amount');
        $twoMonthsAgoCommission = CommissionLog::where('created_at', '>=', $twoMonthsAgoStart)
            ->where('created_at', '<', $lastMonthStart)
            ->sum('get_amount');

        $currentMonthNewUsers = User::where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', $now)
            ->count();
        $lastMonthNewUsers = User::where('created_at', '>=', $lastMonthStart)
            ->where('created_at', '<', $currentMonthStart)
            ->count();
        $totalUsers = User::count();
        $activeUsers = User::where(function ($query) use ($now) {
            $query->where('expired_at', '>=', $now)->orWhereNull('expired_at');
        })->count();

        $monthIncomeGrowth = $lastMonthIncome > 0 ? round(($currentMonthIncome - $lastMonthIncome) / $lastMonthIncome * 100, 1) : 0;
        $lastMonthIncomeGrowth = $twoMonthsAgoIncome > 0 ? round(($lastMonthIncome - $twoMonthsAgoIncome) / $twoMonthsAgoIncome * 100, 1) : 0;
        $commissionGrowth = $twoMonthsAgoCommission > 0 ? round(($lastMonthCommissionPayout - $twoMonthsAgoCommission) / $twoMonthsAgoCommission * 100, 1) : 0;
        $userGrowth = $lastMonthNewUsers > 0 ? round(($currentMonthNewUsers - $lastMonthNewUsers) / $lastMonthNewUsers * 100, 1) : 0;
        $dayIncomeGrowth = $yesterdayIncome > 0 ? round(($todayIncome - $yesterdayIncome) / $yesterdayIncome * 100, 1) : 0;

        $ticketPendingTotal = Ticket::where('status', 0)->count();
        $commissionPendingTotal = $this->commissionPendingCount();
        $withdrawal = $this->withdrawalTotals($currentMonthStart, $lastMonthStart, $now);

        return [
            // 收入相关
            'todayIncome' => $todayIncome,
            'dayIncomeGrowth' => $dayIncomeGrowth,
            'currentMonthIncome' => $currentMonthIncome,
            'lastMonthIncome' => $lastMonthIncome,
            'monthIncomeGrowth' => $monthIncomeGrowth,
            'lastMonthIncomeGrowth' => $lastMonthIncomeGrowth,

            // 佣金相关
            'currentMonthCommissionPayout' => $currentMonthCommissionPayout,
            'lastMonthCommissionPayout' => $lastMonthCommissionPayout,
            'commissionGrowth' => $commissionGrowth,
            'commissionPendingTotal' => $commissionPendingTotal,
            'currentMonthWithdrawalPaid' => $withdrawal['month_paid'],
            'lastMonthWithdrawalPaid' => $withdrawal['last_month_paid'],
            'withdrawalPendingReview' => $withdrawal['pending_review'],
            'withdrawalPendingPayment' => $withdrawal['pending_payment'],

            // 用户相关
            'currentMonthNewUsers' => $currentMonthNewUsers,
            'totalUsers' => $totalUsers,
            'activeUsers' => $activeUsers,
            'userGrowth' => $userGrowth,
            'onlineUsers' => $summary['onlineUsers'],
            'onlineDevices' => $summary['onlineDevices'],

            // 工单相关
            'ticketPendingTotal' => $ticketPendingTotal,

            // 节点相关
            'onlineNodes' => $summary['onlineNodes'],

            // 流量统计
            'todayTraffic' => $summary['todayTraffic'],
            'monthTraffic' => $summary['monthTraffic'],
            'totalTraffic' => $summary['totalTraffic'],
        ];
    }
}
