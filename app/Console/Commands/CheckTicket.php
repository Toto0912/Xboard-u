<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use Illuminate\Console\Command;

class CheckTicket extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:ticket';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '工单检查任务';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $eligible = Ticket::where('status', Ticket::STATUS_OPENING)
            ->where('updated_at', '<=', time() - 24 * 3600)
            ->where('reply_status', Ticket::REPLY_STATUS_REPLIED)
            ->whereColumn('user_id', '!=', 'last_reply_user_id');

        foreach ((clone $eligible)->select('id')->lazyById(200) as $ticket) {
            (clone $eligible)->whereKey($ticket->id)->update(['status' => Ticket::STATUS_CLOSED]);
        }
    }
}
