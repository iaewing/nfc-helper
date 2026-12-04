<?php

namespace Tests\Feature;

use App\Enums\CheckInSource;
use App\Enums\CheckInStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class EvaluateNotificationSchedulesTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function test_reminder_uses_the_local_weekday_and_sends_once_in_a_repeated_dst_hour(): void
    {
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
            && $request['data']['url'] === "nfchelper://habits/{$habit->id}");
        $this->assertSame('2026-11-01T05:30:00+00:00', $schedule->refresh()->last_sent_at?->toIso8601String());
    }

    public function test_missed_overnight_window_uses_the_opening_weekday_and_skips_verified_check_ins(): void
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

        $this->travelTo(CarbonImmutable::parse('2026-12-05T07:00:00Z'));
        $this->artisan('notifications:evaluate')->assertSuccessful();
        Http::assertNothingSent();

        $this->travel(1)->minute();
        $this->artisan('notifications:evaluate')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['title'] === 'Missed habit');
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
