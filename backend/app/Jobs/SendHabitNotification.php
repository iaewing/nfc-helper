<?php

namespace App\Jobs;

use App\Services\NotificationScheduleDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendHabitNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $scheduleId,
        public CarbonImmutable $dueAt,
    ) {}

    public function handle(NotificationScheduleDispatcher $dispatcher): void
    {
        $dispatcher->sendIfDue($this->scheduleId, $this->dueAt);
    }
}
