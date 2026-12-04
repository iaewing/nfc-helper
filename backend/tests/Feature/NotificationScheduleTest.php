<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_list_update_and_delete_a_schedule(): void
    {
        $owner = User::factory()->create();
        $habit = $owner->habits()->create(['name' => 'Evening walk']);
        Sanctum::actingAs($owner);

        $path = "/api/v1/habits/{$habit->id}/notifications";
        $created = $this->postJson($path, [
            'trigger_type' => 'scheduled_reminder',
            'send_at_local_time' => '19:30',
            'days_of_week' => [5, '1'],
        ])->assertCreated()
            ->assertJsonPath('notification_schedule.channel', 'expo_push')
            ->assertJsonPath('notification_schedule.days_of_week', [1, 5])
            ->assertJsonPath('notification_schedule.is_enabled', true);

        $id = $created->json('notification_schedule.id');
        $this->getJson($path)->assertOk()
            ->assertJsonCount(1, 'notification_schedules')
            ->assertJsonPath('notification_schedules.0.id', $id);

        $this->patchJson("/api/v1/notifications/{$id}", [
            'days_of_week' => null,
            'is_enabled' => false,
        ])->assertOk()
            ->assertJsonPath('notification_schedule.days_of_week', null)
            ->assertJsonPath('notification_schedule.is_enabled', false)
            ->assertJsonPath('notification_schedule.send_at_local_time', '19:30');

        $this->deleteJson("/api/v1/notifications/{$id}")->assertOk();
        $this->assertDatabaseMissing('notification_schedules', ['id' => $id]);
    }

    public function test_schedule_routes_require_authentication_and_habit_ownership(): void
    {
        $owner = User::factory()->create();
        $habit = $owner->habits()->create(['name' => 'Evening walk']);
        $schedule = $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'scheduled_reminder',
            'send_at_local_time' => '19:30',
        ]);

        $path = "/api/v1/habits/{$habit->id}/notifications";
        $this->getJson($path)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson($path)->assertForbidden();
        $this->postJson($path)->assertForbidden();
        $this->patchJson("/api/v1/notifications/{$schedule->id}")->assertForbidden();
        $this->deleteJson("/api/v1/notifications/{$schedule->id}")->assertForbidden();
        $this->assertModelExists($schedule);
    }

    public function test_schedule_attributes_are_validated(): void
    {
        $owner = User::factory()->create();
        $habit = $owner->habits()->create(['name' => 'Evening walk']);
        Sanctum::actingAs($owner);

        $path = "/api/v1/habits/{$habit->id}/notifications";
        $this->postJson($path, [
            'channel' => 'sms',
            'trigger_type' => 'other',
            'send_at_local_time' => '24:30',
            'days_of_week' => [8],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['channel', 'trigger_type', 'send_at_local_time', 'days_of_week.0']);

        $this->postJson($path)->assertUnprocessable()
            ->assertJsonValidationErrors(['trigger_type', 'send_at_local_time']);
        $this->assertDatabaseEmpty('notification_schedules');
    }

    public function test_account_quota_applies_across_habits(): void
    {
        $owner = User::factory()->create();
        $existingHabit = $owner->habits()->create(['name' => 'Evening walk']);
        $newHabit = $owner->habits()->create(['name' => 'Morning walk']);
        $attributes = ['trigger_type' => 'scheduled_reminder', 'send_at_local_time' => '19:30'];
        $schedules = $existingHabit->notificationSchedules()->createMany(array_fill(0, 50, [
            ...$attributes,
            'user_id' => $owner->id,
        ]));
        Sanctum::actingAs($owner);

        $path = "/api/v1/habits/{$newHabit->id}/notifications";
        $this->postJson($path, $attributes)->assertUnprocessable()
            ->assertJsonValidationErrors('notification_schedule');

        $this->deleteJson("/api/v1/notifications/{$schedules->first()->id}")->assertOk();
        $this->postJson($path, $attributes)->assertCreated();
    }
}
