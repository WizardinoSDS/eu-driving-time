<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\TestCase;

final class DriverStateTest extends TestCase
{
    public function test_a_fresh_solo_driver_has_a_full_block_and_day(): void
    {
        $s = DriverState::fresh(1);
        $this->assertSame(1, $s->driverCount);
        $this->assertEquals(270.0, $s->blockRemainingMin);
        $this->assertEquals(540.0, $s->dailyRemainingMin);
    }

    public function test_state_survives_an_array_round_trip(): void
    {
        $s = DriverState::fresh(2);
        $this->assertSame($s->fingerprint(), DriverState::fromArray($s->toArray())->fingerprint());
    }

    public function test_a_stay_of_nine_hours_gives_a_reduced_rest_and_counts_it(): void
    {
        $s = DriverState::resuming(1, 60.0, 100.0)->afterStay(540);
        $this->assertEquals(270.0, $s->blockRemainingMin);
        $this->assertEquals(540.0, $s->dailyRemainingMin);
        $this->assertSame(1, $s->reducedRestCount);
    }

    public function test_the_fourth_daily_rest_is_eleven_hours(): void
    {
        $this->assertSame(540, DriverState::fresh(1, null, 2700, null, 2)->dailyRestMinutes());
        $this->assertSame(660, DriverState::fresh(1, null, 2700, null, 3)->dailyRestMinutes());
    }

    public function test_a_stay_of_eleven_hours_rests_the_driver_without_using_a_reduction(): void
    {
        $state = DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 1)->afterStay(700);

        $this->assertSame(540.0, $state->dailyRemainingMin);
        $this->assertSame(1, $state->reducedRestCount);
        $this->assertSame(1, DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 1)->afterStay(660)->reducedRestCount);
        $this->assertSame(2, DriverState::resuming(1, 100.0, 100.0, reducedRestCount: 1)->afterStay(659)->reducedRestCount);
    }

    public function test_the_methods_do_not_round_the_minutes(): void
    {
        $state = DriverState::resuming(1, 123.456, 77.777, reducedRestCount: 1);
        $deadline = Carbon::parse('2026-07-20 06:00:00', 'Europe/Berlin');

        $this->assertSame(123.456, $state->withWeeklyDeadline($deadline)->blockRemainingMin);
        $this->assertSame(77.777, $state->withWeeklyDeadline($deadline)->dailyRemainingMin);
        $this->assertSame(123.456, $state->withWeeklyDeadlineIfMissing($deadline)->blockRemainingMin);
        $this->assertSame(77.777, $state->withWeeklyDeadlineIfMissing($deadline)->dailyRemainingMin);
        $this->assertSame(123.456, $state->afterStay(10)->blockRemainingMin);
    }

    public function test_a_solo_driver_keeps_the_program_at_the_deadline_and_at_a_break(): void
    {
        $state = DriverState::resuming(1, 123.456, 77.777, soloProgramUntil: 1_800_000_000);
        $deadline = Carbon::parse('2026-07-20 06:00:00', 'Europe/Berlin');

        $this->assertSame(1_800_000_000, $state->withWeeklyDeadline($deadline)->soloProgramUntil);
        $this->assertSame(1_800_000_000, $state->afterStay(60)->soloProgramUntil);
        $this->assertSame(1_800_000_000, DriverState::fromArray($state->toArray())->soloProgramUntil);
        $this->assertNull($state->afterStay(660)->soloProgramUntil);
        $this->assertNull(DriverState::resuming(2, 100.0, null, 500.0, soloProgramUntil: 1_800_000_000)->soloProgramUntil);
    }

    public function test_a_crew_keeps_its_exact_minutes_when_the_deadline_moves(): void
    {
        $state = DriverState::resuming(2, 123.456, null, 987.654, crewProgramUntil: 1_800_000_000);
        $deadline = Carbon::parse('2026-07-20 06:00:00', 'Europe/Berlin');

        $moved = $state->withWeeklyDeadline($deadline);

        $this->assertSame(123.456, $moved->blockRemainingMin);
        $this->assertSame(987.654, $moved->crewRemainingMin);
        $this->assertSame(1_800_000_000, $moved->crewProgramUntil);
    }

    public function test_the_deadline_stays_the_same_moment_in_the_same_timezone(): void
    {
        $deadline = Carbon::parse('2026-07-20 06:00:00.123456', 'Europe/Berlin');
        $state = DriverState::resuming(1, 200.0, 300.0);

        foreach ([
            $state->withWeeklyDeadline($deadline),
            $state->withWeeklyDeadlineIfMissing($deadline),
            $state->withWeeklyDeadline($deadline)->afterDailyRest(),
            $state->withWeeklyDeadline($deadline)->afterWeeklyRest(),
            $state->withWeeklyDeadline($deadline)->afterStay(2700),
        ] as $result) {
            $this->assertSame($deadline->getTimestamp(), $result->weeklyDeadline->getTimestamp());
            $this->assertSame($deadline->micro, $result->weeklyDeadline->micro);
            $this->assertSame('Europe/Berlin', $result->weeklyDeadline->getTimezone()->getName());
        }
    }

    public function test_a_rest_keeps_the_coordinates_and_everything_else_untouched(): void
    {
        $state = DriverState::fromEngineState(
            ['blockRemaining' => 12.345, 'dailyRemaining' => 50.5, 'lastCoords' => ['lat' => 46.123456789, 'lng' => 21.987654321], 'reducedRestCount' => 1],
            1,
            Carbon::parse('2026-07-20 06:00:00', 'Europe/Berlin'),
            2700,
        );

        $rested = $state->afterDailyRest();

        $this->assertSame(46.123456789, $rested->lastLat);
        $this->assertSame(21.987654321, $rested->lastLng);
        $this->assertSame(2700, $rested->weeklyRestMinutes);
        $this->assertTrue($rested->endedOnRest);
        $this->assertSame((float) Simulator::DRIVING_BLOCK_MIN, $rested->blockRemainingMin);
        $this->assertSame((float) Simulator::DAILY_DRIVING_NORMAL, $rested->dailyRemainingMin);
        $this->assertNull($rested->crewRemainingMin);
    }

    public function test_an_empty_array_for_a_solo_driver_has_the_day(): void
    {
        $state = DriverState::fromArray(['driver_count' => 1]);

        $this->assertNotNull($state->dailyRemainingMin);
        $this->assertSame(DriverState::fresh(1)->dailyRemainingMin, $state->dailyRemainingMin);
        $this->assertSame(DriverState::fresh(1)->fingerprint(), $state->fingerprint());
    }

    public function test_an_empty_array_without_a_driver_count_is_solo_with_the_day(): void
    {
        $this->assertSame(
            (float) Simulator::DAILY_DRIVING_NORMAL,
            DriverState::fromArray([])->dailyRemainingMin,
        );
    }

    public function test_from_array_for_a_crew_has_no_day_like_fresh(): void
    {
        $this->assertNull(DriverState::fromArray(['driver_count' => 2])->dailyRemainingMin);
        $this->assertNull(DriverState::fresh(2)->dailyRemainingMin);
    }

    public function test_from_array_keeps_the_day_it_is_given(): void
    {
        $this->assertSame(123.4, DriverState::fromArray(['driver_count' => 1, 'daily_remaining_min' => 123.4])->dailyRemainingMin);
    }

    public function test_the_fingerprint_of_a_state_that_never_went_through_serialisation_stays_the_same(): void
    {
        $deadline = Carbon::parse('2026-07-20 06:00:00', 'Europe/Berlin');
        $state = DriverState::resuming(1, 100.0, 200.0, reducedRestCount: 2, weeklyDeadline: $deadline);

        $this->assertSame($state->fingerprint(), $state->withWeeklyDeadline($deadline)->fingerprint());
        $this->assertSame($state->fingerprint(), $state->withWeeklyDeadlineIfMissing($deadline->copy()->addDay())->fingerprint());
        $this->assertSame($state->fingerprint(), DriverState::fromArray($state->toArray())->fingerprint());
    }

    public function test_the_serialised_form_stays_rounded(): void
    {
        $array = DriverState::resuming(1, 123.456, 77.777)->toArray();

        $this->assertSame(123.5, $array['block_remaining_min']);
        $this->assertSame(77.8, $array['daily_remaining_min']);
    }
}
