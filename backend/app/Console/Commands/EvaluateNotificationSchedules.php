<?php

namespace App\Console\Commands;

use App\Jobs\SendHabitNotification;
use App\Models\NotificationSchedule;
use App\Services\NotificationScheduleDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class EvaluateNotificationSchedules extends Command
{
    protected $signature = 'notifications:evaluate';

    protected $description = 'Queue due habit reminders and missed-window notifications';

    public function handle(NotificationScheduleDispatcher $dispatcher): int
    {
        $now = CarbonImmutable::now();

        NotificationSchedule::query()
            ->where('is_enabled', true)
            ->where('channel', 'expo_push')
            ->whereIn('trigger_type', ['scheduled_reminder', 'missed_window'])
            ->whereRelation('habit', 'is_active', true)
            ->whereHas('user', fn ($query) => $query
                ->where('push_enabled', true)
                ->whereNotNull('expo_push_token'))
            ->with(['habit', 'user'])
            ->eachById(function (NotificationSchedule $schedule) use ($dispatcher, $now): void {
                if ($dispatcher->dueDate($schedule, $now) !== null) {
                    SendHabitNotification::dispatch($schedule->id, $now);
                }
            });

        return self::SUCCESS;
    }
}
