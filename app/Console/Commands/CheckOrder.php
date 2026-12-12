<?php

namespace App\Console\Commands;

use App\Jobs\OrderHandleJob;
use Illuminate\Console\Command;
use App\Models\Order;

class CheckOrder extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:order';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '订单检查任务';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $expireBefore = time() - 3600 * 2;
        Order::where(function ($query) use ($expireBefore) {
            $query->where('status', Order::STATUS_PROCESSING)
                ->orWhere(function ($q) use ($expireBefore) {
                    $q->where('status', Order::STATUS_PENDING)
                        ->where('created_at', '<=', $expireBefore);
                });
        })
            ->lazyById(200)
            ->each(function ($order) {
                OrderHandleJob::dispatch($order->trade_no);
            });
    }
}
