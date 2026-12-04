<?php

namespace Tests\Feature;

use App\Enums\CheckInSource;
use App\Enums\CheckInStatus;
use App\Models\User;
use App\Services\NotificationScheduleDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EvaluateNotificationSchedulesTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function test_reminder_uses_the_local_weekday_and_sends_once_in_a_repeated_dst_hour(): void
    {
        config(['nfc.custom_scheme' => 'customhabit']);
        Http::preventStrayRequests();
        Http::fake([self::EXPO_ENDPOINT => Http::response(['data' => ['status' => 'ok', 'id' => 'ticket']])]);

        $owner = User::factory()->create([
            'timezone' => 'America/Toronto',
            'expo_push_token' => 'ExpoPushToken[reminder]',
        ]);
        $habit = $owner->habits()->create(['name' => 'Sunday walk', 'schedule_type' => 'custom_days', 'schedule_days' => [7]]);
        $schedule = $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'scheduled_reminder',
            'send_at_local_time' => '01:30',
            'days_of_week' => [7],
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-11-01T01:30:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse('2026-11-01T05:30:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        $this->artisan('notifications:evaluate')->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-11-01T06:30:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['to'] === 'ExpoPushToken[reminder]'
            && $request['data']['url'] === "customhabit://habits/{$habit->id}");
        $this->assertSame('2026-11-01T05:30:00+00:00', $schedule->refresh()->last_sent_at?->toIso8601String());
    }

    public function test_overnight_notifications_use_the_opening_weekday_and_skip_verified_check_ins(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::EXPO_ENDPOINT => Http::response(['data' => [['status' => 'ok', 'id' => 'ticket']]])]);

        $owner = User::factory()->create(['timezone' => 'America/Toronto', 'expo_push_token' => 'ExpoPushToken[overnight]']);
        $habits = $owner->habits()->createMany([
            ['name' => 'Missed habit'],
            ['name' => 'Completed habit'],
        ]);

        foreach ($habits as $habit) {
            $habit->update([
                'schedule_type' => 'custom_days',
                'schedule_days' => [5],
                'window_start' => '22:00',
                'window_end' => '02:00',
            ]);
            $habit->notificationSchedules()->create([
                'user_id' => $owner->id,
                'trigger_type' => 'missed_window',
                'days_of_week' => [5],
                'send_at_local_time' => '01:00',
            ]);
            $habit->notificationSchedules()->create([
                'user_id' => $owner->id,
                'trigger_type' => 'scheduled_reminder',
                'days_of_week' => [5],
                'send_at_local_time' => '01:45',
            ]);
        }

        $tappedAt = CarbonImmutable::parse('2026-12-05T06:30:00Z');
        foreach ([CheckInStatus::Rejected, CheckInStatus::Verified] as $index => $status) {
            $habits[$index]->checkIns()->create([
                'user_id' => $owner->id,
                'client_event_id' => (string) Str::uuid(),
                'source' => CheckInSource::UniversalLink,
                'tapped_at' => $tappedAt,
                'received_at' => $tappedAt,
                'status' => $status,
                'local_date' => '2026-12-04',
            ]);
        }

        $this->travelTo(CarbonImmutable::parse('2026-12-04T06:45:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse('2026-12-05T06:45:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travelTo(CarbonImmutable::parse('2026-12-05T07:00:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertSentCount(1);

        $this->travel(1)->minute();
        $this->artisan('notifications:evaluate')->assertSuccessful();

        Http::assertSentCount(2);
        $this->assertSame(['Missed habit', 'Missed habit'], Http::recorded()->map(fn (array $entry) => $entry[0]['title'])->all());
    }

    #[DataProvider('clockChanges')]
    public function test_missed_window_waits_for_the_first_valid_minute_after_the_final_close(
        string $windowEnd,
        string $before,
        string $dueAt,
    ): void {
        Http::preventStrayRequests();
        Http::fake([self::EXPO_ENDPOINT => Http::response(['data' => ['status' => 'ok', 'id' => 'ticket']])]);

        $owner = User::factory()->create(['timezone' => 'America/Toronto', 'expo_push_token' => 'ExpoPushToken[dst]']);
        $habit = $owner->habits()->create([
            'name' => 'Saturday night walk',
            'schedule_type' => 'custom_days',
            'schedule_days' => [6],
            'window_start' => '22:00',
            'window_end' => $windowEnd,
        ]);
        $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'missed_window',
            'send_at_local_time' => '01:00',
        ]);

        $this->travelTo(CarbonImmutable::parse($before));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse($dueAt));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public static function clockChanges(): array
    {
        return [
            'spring forward' => ['01:59', '2026-03-08T06:59:00Z', '2026-03-08T07:00:00Z'],
            'fall back' => ['01:30', '2026-11-01T05:31:00Z', '2026-11-01T06:31:00Z'],
        ];
    }

    public function test_evaluation_queues_delivery_without_waiting_for_expo(): void
    {
        config(['queue.default' => 'database']);
        Http::preventStrayRequests();
        Http::fake([self::EXPO_ENDPOINT => Http::response(['data' => ['status' => 'ok', 'id' => 'ticket']])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-05T08:00:00Z'));

        $owner = User::factory()->create(['timezone' => 'UTC', 'expo_push_token' => 'ExpoPushToken[queued]']);
        $habit = $owner->habits()->create(['name' => 'Morning walk']);
        $schedule = $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'scheduled_reminder',
            'send_at_local_time' => '08:00',
        ]);

        $this->artisan('notifications:evaluate')->assertSuccessful();

        $this->assertDatabaseCount('jobs', 1);
        Http::assertNothingSent();
        $this->assertNull($schedule->refresh()->last_sent_at);

        $this->travel(2)->minutes();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertDatabaseEmpty('jobs');
        $this->assertNotNull($schedule->refresh()->last_sent_at);
    }

    public function test_two_jobs_cannot_send_the_same_schedule_at_once(): void
    {
        Http::preventStrayRequests();
        $dueAt = CarbonImmutable::parse('2026-12-05T08:00:00Z');
        $this->travelTo($dueAt);

        $owner = User::factory()->create(['timezone' => 'UTC', 'expo_push_token' => 'ExpoPushToken[locked]']);
        $habit = $owner->habits()->create(['name' => 'Morning walk']);
        $schedule = $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'scheduled_reminder',
            'send_at_local_time' => '08:00',
        ]);
        $duplicateAttempted = false;
        Http::fake([self::EXPO_ENDPOINT => function () use ($schedule, $dueAt, &$duplicateAttempted) {
            if (! $duplicateAttempted) {
                $duplicateAttempted = true;
                app(NotificationScheduleDispatcher::class)->sendIfDue($schedule->id, $dueAt);
            }

            return Http::response(['data' => ['status' => 'ok', 'id' => 'ticket']]);
        }]);

        $this->artisan('notifications:evaluate')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertNotNull($schedule->refresh()->last_sent_at);
    }

    public function test_expo_ticket_rejection_keeps_schedule_unsent(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::EXPO_ENDPOINT => Http::sequence()
            ->push(['data' => ['status' => 'error']])
            ->push(['data' => ['status' => 'ok', 'id' => 'ticket']])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-05T08:00:00Z'));

        $owner = User::factory()->create(['timezone' => 'UTC', 'expo_push_token' => 'ExpoPushToken[retry]']);
        $habit = $owner->habits()->create(['name' => 'Morning walk']);
        $schedule = $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'scheduled_reminder',
            'send_at_local_time' => '08:00',
        ]);

        $this->artisan('notifications:evaluate')->assertSuccessful();
        $this->assertNull($schedule->refresh()->last_sent_at);

        $this->artisan('notifications:evaluate')->assertSuccessful();
        $this->assertNotNull($schedule->refresh()->last_sent_at);
        Http::assertSentCount(2);
    }

    public function test_all_day_miss_waits_until_the_next_day_and_respects_push_preferences(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::EXPO_ENDPOINT => Http::response(['data' => ['status' => 'ok', 'id' => 'ticket']])]);

        $owner = User::factory()->create([
            'timezone' => 'UTC',
            'expo_push_token' => 'ExpoPushToken[all-day]',
            'push_enabled' => false,
        ]);
        $habit = $owner->habits()->create(['name' => 'Daily walk']);
        $habit->notificationSchedules()->create([
            'user_id' => $owner->id,
            'trigger_type' => 'missed_window',
            'send_at_local_time' => '09:00',
            'days_of_week' => [5],
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-04T09:00:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-12-05T09:00:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertNothingSent();

        $owner->update(['push_enabled' => true]);
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertSentCount(1);
    }
}
