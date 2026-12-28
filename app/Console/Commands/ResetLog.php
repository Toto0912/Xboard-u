<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Services\TrafficArchiveService;
use App\Models\StatUser;
use Illuminate\Console\Command;

class ResetLog extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:log';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清空日志';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $cutoff = TrafficArchiveService::detailRetentionStart();
        StatUser::where('record_at', '<', $cutoff)->delete();
        app(TrafficArchiveService::class)->archiveBefore($cutoff);
        AdminAuditLog::where('created_at', '<', strtotime('-3 month', time()))->delete();
    }
}
