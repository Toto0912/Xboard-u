<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class XboardRollback extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:rollback';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'xboard 回滚';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->info('正在回滚数据库请稍等...');
            \Artisan::call("migrate:rollback");
            $this->info(\Artisan::output());
    }
}
