<?php

namespace App\Services;

use App\Enums\CheckInStatus;
use App\Models\NotificationSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NotificationScheduleDispatcher
{
    private const EXPO_PUSH_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function sendIfDue(int $id, CarbonImmutable $dueAt): void
    {
        Cache::lock("habit-notification:{$id}", 30)->get(function () use ($id, $dueAt): void {
            $schedule = NotificationSchedule::with(['habit', 'user'])->find($id);
            if ($schedule === null || ($date = $this->dueDate($schedule, $dueAt)) === null) {
                return;
            }

            $habit = $schedule->habit;
            if ($habit->checkIns()
                ->where('user_id', $schedule->user_id)
                ->where('local_date', '>=', $date)
                ->where('local_date', '<', CarbonImmutable::parse($date)->addDay()->toDateString())
                ->where('status', CheckInStatus::Verified)
                ->exists()) {
                return;
            }

            $scheme = config('nfc.custom_scheme', 'nfchelper');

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
                        'data' => ['url' => "{$scheme}://habits/{$habit->id}"],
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

            $schedule->update(['last_sent_at' => $dueAt]);
        });
    }

    public function dueDate(NotificationSchedule $schedule, CarbonImmutable $now): ?string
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
        if ($schedule->last_sent_at !== null
            && $schedule->last_sent_at->setTimezone($timezone)->toDateString() >= $localNow->toDateString()) {
            return null;
        }

        // Calculate wall-clock dates and minutes independently of DST offset changes.
        $localMinute = CarbonImmutable::parse($localNow->format('Y-m-d H:i'), 'UTC');
        $previousMinute = CarbonImmutable::parse($now->subMinute()->setTimezone($timezone)->format('Y-m-d H:i'), 'UTC');
        $today = $localMinute->startOfDay();
        $habitDays = $habit->schedule_type === 'custom_days' ? $habit->schedule_days : null;

        foreach ([$today, $today->subDay()] as $date) {
            $weekday = $date->dayOfWeekIso;
            if (($habitDays && ! in_array($weekday, array_map('intval', $habitDays), true))
                || ($schedule->days_of_week !== null && ! in_array($weekday, array_map('intval', $schedule->days_of_week), true))) {
                continue;
            }

            $sendMinute = $this->sendMinute($schedule, $date);
            if ($sendMinute === null || $sendMinute->greaterThan($localMinute)
                || ($sendMinute->lessThan($localMinute) && $sendMinute->lessThanOrEqualTo($previousMinute))) {
                continue;
            }

            if ($schedule->trigger_type === 'missed_window' && $this->willRepeat($localNow)) {
                continue;
            }

            return $date->toDateString();
        }

        return null;
    }

    private function willRepeat(CarbonImmutable $localNow): bool
    {
        $timestamp = $localNow->getTimestamp();
        $transitions = $localNow->getTimezone()->getTransitions($timestamp, $timestamp + 86400);
        $next = $transitions[1] ?? null;

        if ($next === null || $next['offset'] >= $localNow->offset) {
            return false;
        }

        return $timestamp + $localNow->offset - $next['offset'] >= $next['ts'];
    }

    private function sendMinute(NotificationSchedule $schedule, CarbonImmutable $date): ?CarbonImmutable
    {
        $sendAt = $date->setTimeFromTimeString($schedule->send_at_local_time)->startOfMinute();
        $habit = $schedule->habit;
        $start = $habit->window_start === null ? null : $date->setTimeFromTimeString($habit->window_start);
        $close = $habit->window_end === null ? null : $date->setTimeFromTimeString($habit->window_end);
        $overnight = $start !== null && $close !== null && $start->greaterThan($close);

        if ($schedule->trigger_type === 'scheduled_reminder') {
            return $overnight && $sendAt->lessThanOrEqualTo($close)
                ? $sendAt->addDay()
                : $sendAt;
        }
        if ($schedule->trigger_type !== 'missed_window') {
            return null;
        }
        if ($start === null || $close === null) {
            return $sendAt->addDay();
        }

        if ($overnight) {
            $close = $close->addDay();
            if ($sendAt->lessThan($start)) {
                $sendAt = $sendAt->addDay();
            }
        }

        return $sendAt->max($close->startOfMinute()->addMinute());
    }
}
