<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use Closure;
use EuDrivingTime\DriverState;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_an_empty_array_for_a_crew_has_the_whole_window_like_fresh(): void
    {
        $state = DriverState::fromArray(['driver_count' => 2]);

        $this->assertSame((float) Simulator::CREW_MAX_DRIVING_MIN, $state->crewRemainingMin);
        $this->assertSame(DriverState::fresh(2)->crewRemainingMin, $state->crewRemainingMin);
        $this->assertSame(DriverState::fresh(2)->fingerprint(), $state->fingerprint());
        $this->assertSame(DriverState::fresh(2)->toEngineState()['crewRemaining'], $state->toEngineState()['crewRemaining']);
        $this->assertNull(DriverState::fromArray(['driver_count' => 1])->crewRemainingMin);
        $this->assertSame(123.4, DriverState::fromArray(['driver_count' => 2, 'crew_remaining_min' => 123.4])->crewRemainingMin);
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

    public function test_an_old_state_without_the_week_keys_loads(): void
    {
        $state = DriverState::fromArray(['driver_count' => 1, 'block_remaining_min' => 100.0]);

        $this->assertNull($state->weekDrivenMin);
        $this->assertNull($state->lastWeekDrivenMin);
        $this->assertNull($state->weekStartTs);
    }

    public function test_the_week_goes_through_to_array_and_from_array_unrounded_on_the_way(): void
    {
        $state = DriverState::resuming(1, 200.0, 300.0, weekDrivenMin: 3000.0, lastWeekDrivenMin: 1800.0);

        $back = DriverState::fromArray($state->toArray());
        $this->assertSame(3000.0, $back->weekDrivenMin);
        $this->assertSame(1800.0, $back->lastWeekDrivenMin);
        $this->assertNull($back->weekStartTs);

        $engine = $state->toEngineState();
        $this->assertSame(3000.0, $engine['weekDriven']);
        $this->assertSame(1800.0, $engine['lastWeekDriven']);
        $this->assertNull($engine['weekStartTs']);

        $this->assertSame(3000.0, $state->withWeeklyDeadline(Carbon::parse('2026-07-20 06:00:00'))->weekDrivenMin);
    }

    public function test_the_anchored_week_goes_through_to_array_from_array_and_the_engine_state(): void
    {
        $engine = DriverState::resuming(1, 200.0, 300.0, weekDrivenMin: 3000.0, lastWeekDrivenMin: 1800.0)->toEngineState();
        $engine['weekStartTs'] = 1784505600;

        $state = DriverState::fromEngineState($engine, 1, Carbon::parse('2026-07-20 06:00:00'), 2700);
        $this->assertSame(1784505600, $state->weekStartTs);
        $this->assertSame(3000.0, $state->weekDrivenMin);

        $array = $state->toArray();
        $this->assertSame('2026-07-20T00:00:00+00:00', Carbon::createFromTimestampUTC($state->weekStartTs)->toIso8601String());
        $this->assertSame(1784505600, DriverState::fromArray($array)->weekStartTs);
        $this->assertSame(1784505600, DriverState::fromArray($array)->toEngineState()['weekStartTs']);

        $crew = DriverState::fromEngineState(
            ['blockRemaining' => 100.0, 'weekDriven' => 10.0, 'lastWeekDriven' => 20.0, 'weekStartTs' => 1784505600],
            2, Carbon::parse('2026-07-20 06:00:00'), 2700,
        );
        $this->assertSame([10.0, 20.0, 1784505600], [$crew->weekDrivenMin, $crew->lastWeekDrivenMin, $crew->weekStartTs]);
    }

    public function test_without_figures_the_engine_state_stays_without_and_comes_back_the_same(): void
    {
        foreach ([1, 2] as $count) {
            $engine = DriverState::resuming($count, 100.0)->toEngineState();

            $this->assertArrayHasKey('weekDriven', $engine);
            $this->assertNull($engine['weekDriven']);
            $this->assertNull($engine['lastWeekDriven']);
            $this->assertNull($engine['weekStartTs']);

            $back = DriverState::fromEngineState($engine, $count, Carbon::parse('2026-07-20 06:00:00'), 2700);
            $this->assertNull($back->weekDrivenMin);
            $this->assertNull($back->lastWeekDrivenMin);
            $this->assertNull($back->weekStartTs);
        }
    }

    public function test_the_week_figures_round_trip_through_the_engine_state_unchanged(): void
    {
        foreach ([1, 2] as $count) {
            $state = DriverState::resuming($count, 100.0, weekDrivenMin: 0.0, lastWeekDrivenMin: 1800.0);
            $back = DriverState::fromEngineState($state->toEngineState(), $count, Carbon::parse('2026-07-20 06:00:00'), 2700);

            $this->assertSame(0.0, $back->weekDrivenMin);
            $this->assertSame(1800.0, $back->lastWeekDrivenMin);
        }
    }

    public function test_fresh_takes_the_week_figures(): void
    {
        $solo = DriverState::fresh(1, weekDrivenMin: 100.0, lastWeekDrivenMin: 200.0);
        $crew = DriverState::fresh(2, weekDrivenMin: 100.0, lastWeekDrivenMin: 200.0);

        $this->assertSame([100.0, 200.0], [$solo->weekDrivenMin, $solo->lastWeekDrivenMin]);
        $this->assertSame([100.0, 200.0], [$crew->weekDrivenMin, $crew->lastWeekDrivenMin]);

        $resumed = DriverState::resuming(2, 100.0, null, 500.0, weekDrivenMin: 100.0, lastWeekDrivenMin: 200.0);
        $this->assertSame([100.0, 200.0], [$resumed->weekDrivenMin, $resumed->lastWeekDrivenMin]);
    }

    /**
     * @return array<string, array{0: int, 1: Closure(DriverState): DriverState}>
     */
    public static function derivationsThatKeepTheWeek(): array
    {
        $deadline = Carbon::parse('2026-07-27 06:00:00', 'Europe/Bucharest');

        return [
            'solo daily rest' => [1, fn (DriverState $s) => $s->afterDailyRest()],
            'solo weekly rest' => [1, fn (DriverState $s) => $s->afterWeeklyRest()],
            'solo stay 540' => [1, fn (DriverState $s) => $s->afterStay(540)],
            'solo stay 660' => [1, fn (DriverState $s) => $s->afterStay(660)],
            'solo stay 2700' => [1, fn (DriverState $s) => $s->afterStay(2700)],
            'solo stay 45' => [1, fn (DriverState $s) => $s->afterStay(45)],
            'solo deadline' => [1, fn (DriverState $s) => $s->withWeeklyDeadline($deadline)],
            'solo deadline if missing' => [1, fn (DriverState $s) => $s->withWeeklyDeadlineIfMissing($deadline)],
            'solo capped to normal' => [1, fn (DriverState $s) => $s->cappedToNormal()],
            'crew daily rest' => [2, fn (DriverState $s) => $s->afterDailyRest()],
            'crew weekly rest' => [2, fn (DriverState $s) => $s->afterWeeklyRest()],
            'crew stay 540' => [2, fn (DriverState $s) => $s->afterStay(540)],
            'crew stay 660' => [2, fn (DriverState $s) => $s->afterStay(660)],
            'crew stay 2700' => [2, fn (DriverState $s) => $s->afterStay(2700)],
            'crew stay 45' => [2, fn (DriverState $s) => $s->afterStay(45)],
            'crew deadline' => [2, fn (DriverState $s) => $s->withWeeklyDeadline($deadline)],
            'crew deadline if missing' => [2, fn (DriverState $s) => $s->withWeeklyDeadlineIfMissing($deadline)],
            'crew capped to normal' => [2, fn (DriverState $s) => $s->cappedToNormal()],
        ];
    }

    #[DataProvider('derivationsThatKeepTheWeek')]
    public function test_no_derivation_empties_the_week(int $driverCount, Closure $derive): void
    {
        $base = DriverState::resuming(
            $driverCount, 9999.0, $driverCount === 1 ? 9999.0 : null, $driverCount === 2 ? 9999.0 : null,
            weekDrivenMin: 3000.0, lastWeekDrivenMin: 1800.0,
        );
        $engine = $base->toEngineState();
        $engine['weekStartTs'] = 1784505600;
        $state = DriverState::fromEngineState($engine, $driverCount, Carbon::parse('2026-07-20 06:00:00'), 2700);

        $result = $derive($state);

        $this->assertSame(3000.0, $result->weekDrivenMin);
        $this->assertSame(1800.0, $result->lastWeekDrivenMin);
        $this->assertSame(1784505600, $result->weekStartTs);
    }

    public function test_the_fingerprint_changes_with_the_week_figures(): void
    {
        $a = DriverState::resuming(1, 100.0, 200.0, weekDrivenMin: 3000.0, lastWeekDrivenMin: 1800.0);
        $b = DriverState::resuming(1, 100.0, 200.0, weekDrivenMin: 3001.0, lastWeekDrivenMin: 1800.0);
        $c = DriverState::resuming(1, 100.0, 200.0, weekDrivenMin: 3000.0, lastWeekDrivenMin: 1801.0);

        $this->assertNotSame($a->fingerprint(), $b->fingerprint());
        $this->assertNotSame($a->fingerprint(), $c->fingerprint());
        $this->assertSame($a->fingerprint(), DriverState::resuming(1, 100.0, 200.0, weekDrivenMin: 3000.0, lastWeekDrivenMin: 1800.0)->fingerprint());
        $this->assertNotSame($a->fingerprint(), DriverState::resuming(1, 100.0, 200.0)->fingerprint());
    }
}
