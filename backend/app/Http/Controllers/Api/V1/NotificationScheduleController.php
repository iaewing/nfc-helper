<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Habit;
use App\Models\NotificationSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class NotificationScheduleController extends Controller
{
    public function index(Habit $habit): JsonResponse
    {
        Gate::authorize('view', $habit);

        $schedules = $habit->notificationSchedules()->orderBy('id')->get();

        return response()->json([
            'notification_schedules' => $schedules->map($this->serializeSchedule(...)),
        ]);
    }

    public function store(Request $request, Habit $habit): JsonResponse
    {
        Gate::authorize('update', $habit);

        $schedule = $habit->notificationSchedules()->create([
            ...$this->validatedAttributes($request),
            'user_id' => $habit->user_id,
        ]);

        return response()->json([
            'notification_schedule' => $this->serializeSchedule($schedule->refresh()),
        ], 201);
    }

    public function update(Request $request, NotificationSchedule $notificationSchedule): JsonResponse
    {
        $this->authorizeUpdate($notificationSchedule);

        $notificationSchedule->update($this->validatedAttributes($request));

        return response()->json([
            'notification_schedule' => $this->serializeSchedule($notificationSchedule->refresh()),
        ]);
    }

    public function destroy(NotificationSchedule $notificationSchedule): JsonResponse
    {
        $this->authorizeUpdate($notificationSchedule);

        $notificationSchedule->delete();

        return response()->json(['message' => 'Notification schedule deleted.']);
    }

    private function authorizeUpdate(NotificationSchedule $schedule): void
    {
        $habit = $schedule->habit;
        abort_if($habit === null, 404);
        Gate::authorize('update', $habit);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedAttributes(Request $request): array
    {
        $presence = $request->isMethod('PATCH') ? ['sometimes', 'required'] : ['required'];
        $attributes = $request->validate([
            'channel' => ['sometimes', Rule::in(['expo_push'])],
            'trigger_type' => [...$presence, Rule::in(['scheduled_reminder', 'missed_window'])],
            'send_at_local_time' => [...$presence, 'date_format:H:i'],
            'days_of_week' => ['nullable', 'array', 'list', 'min:1', 'max:7'],
            'days_of_week.*' => ['integer', 'between:1,7', 'distinct'],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);

        if (isset($attributes['days_of_week'])) {
            $attributes['days_of_week'] = array_map('intval', $attributes['days_of_week']);
            sort($attributes['days_of_week']);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSchedule(NotificationSchedule $schedule): array
    {
        return [
            'id' => $schedule->id,
            'habit_id' => $schedule->habit_id,
            'channel' => $schedule->channel,
            'trigger_type' => $schedule->trigger_type,
            'send_at_local_time' => substr($schedule->send_at_local_time, 0, 5),
            'days_of_week' => $schedule->days_of_week,
            'is_enabled' => $schedule->is_enabled,
            'last_sent_at' => $schedule->last_sent_at?->toIso8601String(),
        ];
    }
}
