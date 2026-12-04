<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SaveNotificationScheduleRequest;
use App\Models\Habit;
use App\Models\NotificationSchedule;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class NotificationScheduleController extends Controller
{
    private const MAX_SCHEDULES_PER_ACCOUNT = 50;

    public function index(Habit $habit): JsonResponse
    {
        Gate::authorize('view', $habit);

        $schedules = $habit->notificationSchedules()->orderBy('id')->get();

        return response()->json([
            'notification_schedules' => $schedules->map($this->serializeSchedule(...)),
        ]);
    }

    public function store(SaveNotificationScheduleRequest $request, Habit $habit): JsonResponse
    {
        $schedule = DB::transaction(function () use ($request, $habit): NotificationSchedule {
            $owner = User::query()->lockForUpdate()->findOrFail($habit->user_id);
            if ($owner->notificationSchedules()->whereHas('habit')->count() >= self::MAX_SCHEDULES_PER_ACCOUNT) {
                throw ValidationException::withMessages([
                    'notification_schedule' => 'An account can have up to 50 notification schedules.',
                ]);
            }

            return $habit->notificationSchedules()->create([
                ...$request->scheduleAttributes(),
                'user_id' => $owner->id,
            ]);
        });

        return response()->json([
            'notification_schedule' => $this->serializeSchedule($schedule->refresh()),
        ], 201);
    }

    public function update(SaveNotificationScheduleRequest $request, NotificationSchedule $notificationSchedule): JsonResponse
    {
        $notificationSchedule->update($request->scheduleAttributes());

        return response()->json([
            'notification_schedule' => $this->serializeSchedule($notificationSchedule->refresh()),
        ]);
    }

    public function destroy(NotificationSchedule $notificationSchedule): JsonResponse
    {
        $habit = $notificationSchedule->habit;
        abort_if($habit === null, 404);
        Gate::authorize('update', $habit);

        $notificationSchedule->delete();

        return response()->json(['message' => 'Notification schedule deleted.']);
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
