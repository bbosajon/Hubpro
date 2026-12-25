<?php

namespace App\Services\New;

use Illuminate\Support\Facades\Queue;

class QueueBacklogService
{
    public function hasJobs(string $connection, array $queues): bool
    {
        $queueConnection = Queue::connection($connection);

        foreach ($queues as $queue) {
            if ($queueConnection->size($queue) > 0) {
                return true;
            }
        }

        return false;
    }
}
