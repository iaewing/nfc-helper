<?php

namespace App\Console\Commands;

use App\Enums\CheckInStatus;
use App\Models\NotificationSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EvaluateNotificationSchedules extends Command
{
    private const EXPO_PUSH_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    protected $signature = 'notifications:evaluate';

    protected $description = 'Send due habit reminders and missed-window notifications';

    public function handle(): int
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
            ->eachById(function (NotificationSchedule $schedule) use ($now): void {
                if ($this->dueDate($schedule, $now) !== null) {
                    $this->sendIfDue($schedule->id, $now);
                }
            });

        return self::SUCCESS;
    }

    private function sendIfDue(int $id, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($id, $now): void {
            $schedule = NotificationSchedule::with(['habit', 'user'])->lockForUpdate()->find($id);
            if ($schedule === null || ($date = $this->dueDate($schedule, $now)) === null) {
                return;
            }

            $habit = $schedule->habit;
            if ($habit->checkIns()
                ->where('user_id', $schedule->user_id)
                ->whereDate('local_date', $date)
                ->where('status', CheckInStatus::Verified)
                ->exists()) {
                return;
            }

            try {
                $response = Http::acceptJson()
                    ->connectTimeout(3)
                    ->timeout(5)
                    ->post(self::EXPO_PUSH_ENDPOINT, [
                        'to' => $schedule->user->expo_push_token,
                        'title' => $habit->name,
                        'body' => $schedule->trigger_type === 'missed_window'
                            ? 'Your check-in window ended.'
                            : 'Time to check in.',
                        'data' => ['url' => "nfchelper://habits/{$habit->id}"],
                    ]);
            } catch (ConnectionException) {
                Log::warning('Could not connect to Expo for habit notification.', ['schedule_id' => $id]);

                return;
            }

            $ticket = $response->json('data');
            $ticketStatus = $ticket['status'] ?? $ticket[0]['status'] ?? null;
            if (! $response->successful() || $ticketStatus !== 'ok') {
                Log::warning('Expo declined a habit notification.', [
                    'schedule_id' => $id,
                    'http_status' => $response->status(),
                ]);

                return;
            }

            $schedule->update(['last_sent_at' => $now]);
        });
    }

    private function dueDate(NotificationSchedule $schedule, CarbonImmutable $now): ?string
    {
        $habit = $schedule->habit;
        $user = $schedule->user;
        if (! $schedule->is_enabled || $schedule->channel !== 'expo_push'
            || ! $habit?->is_active || ! $user?->push_enabled || ! $user->expo_push_token
            || $habit->user_id !== $user->id) {
            return null;
        }

        $timezone = $user->timezone ?: 'UTC';
        $localNow = $now->setTimezone($timezone);
        if ($schedule->last_sent_at?->setTimezone($timezone)->toDateString() === $localNow->toDateString()) {
            return null;
        }

        // Calculate wall-clock dates and minutes independently of DST offset changes.
        $localMinute = CarbonImmutable::parse($localNow->format('Y-m-d H:i'), 'UTC');
        $today = $localMinute->startOfDay();

        foreach ([$today, $today->subDay()] as $date) {
            $weekday = $date->dayOfWeekIso;
            $habitDays = $habit->schedule_type === 'custom_days' ? $habit->schedule_days : null;
            if (($habitDays && ! in_array($weekday, array_map('intval', $habitDays), true))
                || ($schedule->days_of_week !== null && ! in_array($weekday, array_map('intval', $schedule->days_of_week), true))) {
                continue;
            }

            if ($this->sendMinute($schedule, $date)?->equalTo($localMinute)) {
                return $date->toDateString();
            }
        }

        return null;
    }

    private function sendMinute(NotificationSchedule $schedule, CarbonImmutable $date): ?CarbonImmutable
    {
        $clock = substr($schedule->send_at_local_time, 0, 5);
        $sendAt = $date->setTimeFromTimeString($clock);
        if ($schedule->trigger_type === 'scheduled_reminder') {
            return $sendAt;
        }
        if ($schedule->trigger_type !== 'missed_window') {
            return null;
        }

        $start = $schedule->habit->window_start;
        $end = $schedule->habit->window_end;
        if ($start === null || $end === null) {
            return $sendAt->addDay();
        }

        $start = $date->setTimeFromTimeString($start);
        $close = $date->setTimeFromTimeString($end);
        if ($close->lessThan($start)) {
            $close = $close->addDay();
            if ($sendAt->lessThan($start)) {
                $sendAt = $sendAt->addDay();
            }
        }

        return $sendAt->max($close->startOfMinute()->addMinute());
    }
}
