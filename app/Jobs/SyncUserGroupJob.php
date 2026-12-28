<?php

namespace App\Jobs;

use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SyncUserGroupJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public $tries = 3;
    public $timeout = 30;
    public $backoff = [10, 30, 60];

    public function __construct(
        private readonly array $userIds,
        private readonly int $groupId
    ) {
        $this->onQueue('node_sync');
    }

    public function handle(): void
    {
        // Recompute the authorized users on retry, including accounts unbanned meanwhile.
        NodeSyncService::notifyUsersRemovedFromGroup($this->userIds, $this->groupId, true);
    }
}
