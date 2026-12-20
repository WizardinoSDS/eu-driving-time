<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\LegResult;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * simulateLeg / DriverState: leg-by-leg tachograph chaining.
 *
 * The load-bearing guarantees are EQUIVALENCE (simulating a whole route with a fresh
 * driver equals simulateEta) and CHAINING (splitting a route into legs that carry
 * DriverState reproduces the whole-route ETA). If either holds, the shared forward core
 * is behaviour-preserving and state carries correctly.
 */
class SimulatorLegTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    /**
     * Straight-line synthetic route.
     *
     * @param  array<int, array{country: string, points: int}>  $countrySplits
     * @return list<RoutePoint>
     */
    private function makeBreakdown(
        int $totalPoints = 100,
        float $totalKm = 500.0,
        float $totalMin = 300.0,
        array $countrySplits = [['country' => 'RO', 'points' => 100]],
    ): array {
        $countryPointMap = [];
        $pointIdx = 0;
        foreach ($countrySplits as $cs) {
            for ($j = 0; $j < $cs['points']; $j++) {
                $countryPointMap[$pointIdx] = $cs['country'];
                $pointIdx++;
            }
        }

        $minPerPoint = $totalMin / ($totalPoints - 1);
        $points = [];

        for ($i = 0; $i < $totalPoints; $i++) {
            $points[] = new RoutePoint(
                $i + 1,
                $i === 0 ? 0.0 : round($minPerPoint, 2),
                $countryPointMap[$i] ?? '??',
                46.0 + ($i * 0.01),
                21.0 + ($i * 0.01),
            );
        }

        return $points;
    }

    /**
     * Normalize an itinerary to a diff-friendly shape (drops Carbon identity).
     *
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return array<int, array<string, mixed>>
     */
    private function shape(array $itinerary): array
    {
        return array_map(fn ($e) => [
            'type' => $e['type'],
            'start' => $e['start']->timestamp,
            'end' => $e['end']->timestamp,
            'duration_min' => $e['duration_min'] ?? null,
            'country' => $e['country'] ?? null,
        ], $itinerary);
    }

    // ─── Equivalence: simulateLeg(fresh) === simulateEta ──────────────

    #[Test]
    public function simulate_leg_matches_simulate_eta_on_a_short_route(): void
    {
        // 180 min, single country, no bans: no breaks. Strongest exact-equality proof.
        $bd = $this->makeBreakdown(50, 300, 180, [['country' => 'RO', 'points' => 50]]);
        $now = Carbon::parse('2026-07-13 08:00:00'); // Monday

        $eta = $this->sim->simulateEta($bd, 1, $now, [], 1);
        $leg = $this->sim->simulateLeg($bd, $now, DriverState::fresh(1));

        $this->assertTrue($eta['eta']->equalTo($leg->arrival), 'Leg arrival must equal simulateEta ETA');
        $this->assertEquals($this->shape($eta['itinerary']), $this->shape($leg->itinerary));
        $this->assertEquals($eta['stats']['total_driving_min'], $leg->stats['total_driving_min']);
        $this->assertEquals($eta['stats']['final_block_remaining_min'], $leg->stats['final_block_remaining_min']);
        $this->assertEquals($eta['stats']['final_daily_remaining_min'], $leg->stats['final_daily_remaining_min']);
    }

    #[Test]
    public function simulate_leg_matches_simulate_eta_on_a_route_with_breaks(): void
    {
        // 600 min forces multiple 45-min breaks. Same code path, so still exact.
        $bd = $this->makeBreakdown(200, 800, 600, [['country' => 'RO', 'points' => 200]]);
        $now = Carbon::parse('2026-07-13 08:00:00');

        $eta = $this->sim->simulateEta($bd, 1, $now, [], 1);
        $leg = $this->sim->simulateLeg($bd, $now, DriverState::fresh(1));

        $this->assertTrue($eta['eta']->equalTo($leg->arrival));
        $this->assertEquals($this->shape($eta['itinerary']), $this->shape($leg->itinerary));
        $this->assertGreaterThan(0, $leg->stats['break_count']);
        $this->assertEquals($eta['stats']['break_count'], $leg->stats['break_count']);
    }

    #[Test]
    public function crew_leg_matches_simulate_eta(): void
    {
        $bd = $this->makeBreakdown(200, 800, 600, [['country' => 'RO', 'points' => 200]]);
        $now = Carbon::parse('2026-07-13 08:00:00');

        $eta = $this->sim->simulateEta($bd, 1, $now, [], 2);
        $leg = $this->sim->simulateLeg($bd, $now, DriverState::fresh(2));

        $this->assertTrue($eta['eta']->equalTo($leg->arrival));
        $this->assertEquals($this->shape($eta['itinerary']), $this->shape($leg->itinerary));
        $this->assertEquals(2, $leg->stats['driver_count']);
    }

    /**
     * The same leg driven with the weekly rest a week away.
     *
     * @param  list<RoutePoint>  $bd
     */
    private function restlessArrival(array $bd, Carbon $from): Carbon
    {
        return $this->sim->simulateLeg($bd, $from, DriverState::fresh(1, weeklyDeadline: $from->copy()->addWeek()))->arrival;
    }

    #[Test]
    public function a_fresh_driver_starts_his_week_at_departure(): void
    {
        // Sunday 08:00 used to sit past "Monday 00:00 + 144h", so a rested driver was handed a
        // 45h weekly rest before his first metre. An unknown week now begins when he sets off.
        $bd = $this->makeBreakdown(50, 300, 180, [['country' => 'RO', 'points' => 50]]);
        $sunday = Carbon::parse('2026-07-19 08:00:00');

        $eta = $this->sim->simulateEta($bd, 1, $sunday, [], 1);
        $leg = $this->sim->simulateLeg($bd, $sunday, DriverState::fresh(1));

        $this->assertNotContains('weekly_rest', array_column($leg->itinerary, 'type'));
        $this->assertTrue($leg->arrival->equalTo($this->restlessArrival($bd, $sunday)));
        $this->assertTrue($eta['eta']->equalTo($leg->arrival));
        $this->assertEquals($this->shape($eta['itinerary']), $this->shape($leg->itinerary));
        $this->assertTrue($sunday->copy()->addMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN)->equalTo($leg->exitState->weeklyDeadline));
    }

    #[Test]
    public function a_weekly_rest_finished_before_departure_is_not_taken_again(): void
    {
        // Due Friday 00:00, so rested by Saturday 21:00: on the road Sunday with a new week.
        $bd = $this->makeBreakdown(50, 300, 180, [['country' => 'RO', 'points' => 50]]);
        $sunday = Carbon::parse('2026-07-19 08:00:00');
        $weekStart = Carbon::parse('2026-07-11 00:00:00');

        $eta = $this->sim->simulateEta($bd, 1, $sunday, [], 1, workWeekStart: $weekStart);
        $leg = $this->sim->simulateLeg($bd, $sunday, DriverState::fresh(1), [], $weekStart);

        $this->assertNotContains('weekly_rest', array_column($leg->itinerary, 'type'));
        $this->assertTrue($leg->arrival->equalTo($this->restlessArrival($bd, $sunday)));
        $this->assertTrue($eta['eta']->equalTo($leg->arrival));
        $this->assertTrue(Carbon::parse('2026-07-24 21:00:00')->equalTo($leg->exitState->weeklyDeadline));
    }

    #[Test]
    public function an_overdue_weekly_rest_never_starts_before_departure(): void
    {
        // Due Sunday 00:00: resting since then, he is free Monday 21:00. The rest used to be drawn
        // from midnight, eight hours before the truck left, overlapping whatever came first.
        $bd = $this->makeBreakdown(50, 300, 180, [['country' => 'RO', 'points' => 50]]);
        $sunday = Carbon::parse('2026-07-19 08:00:00');
        $weekStart = Carbon::parse('2026-07-13 00:00:00');
        $free = Carbon::parse('2026-07-20 21:00:00');

        $eta = $this->sim->simulateEta($bd, 1, $sunday, [], 1, workWeekStart: $weekStart);
        $leg = $this->sim->simulateLeg($bd, $sunday, DriverState::fresh(1), [], $weekStart);

        $rest = $leg->itinerary[0];
        $this->assertSame('weekly_rest', $rest['type']);
        $this->assertTrue($rest['start']->equalTo($sunday));
        $this->assertTrue($rest['end']->equalTo($free));
        $this->assertSame((int) $sunday->diffInMinutes($free), $rest['duration_min']);
        $this->assertTrue($leg->arrival->equalTo($this->restlessArrival($bd, $free)));
        $this->assertTrue($eta['eta']->equalTo($leg->arrival));
        $this->assertEquals($this->shape($eta['itinerary']), $this->shape($leg->itinerary));
    }

    #[Test]
    public function a_carried_deadline_passed_at_a_stop_rests_from_the_leg_start(): void
    {
        $bd = $this->makeBreakdown(50, 300, 180, [['country' => 'RO', 'points' => 50]]);
        $depart = Carbon::parse('2026-07-19 08:00:00');
        $deadline = $depart->copy()->subMinutes(30);

        $leg = $this->sim->simulateLeg($bd, $depart, DriverState::fresh(1, weeklyDeadline: $deadline));

        $rest = $leg->itinerary[0];
        $this->assertSame('weekly_rest', $rest['type']);
        $this->assertTrue($rest['start']->equalTo($depart));
        $this->assertTrue($rest['end']->equalTo($deadline->copy()->addMinutes(2700)));
    }

    // ─── Chaining: legA → legB === whole route ────────────────────────

    #[Test]
    public function chaining_two_legs_equals_the_whole_route(): void
    {
        // About 600 min in one country, split mid-block so block/daily state must carry.
        $bd = $this->makeBreakdown(200, 800, 600, [['country' => 'RO', 'points' => 200]]);
        $now = Carbon::parse('2026-07-13 08:00:00');

        $whole = $this->sim->simulateEta($bd, 1, $now, [], 1);

        $legA = $this->sim->simulateLeg(array_slice($bd, 0, 100), $now, DriverState::fresh(1));
        $legB = $this->sim->simulateLeg(array_slice($bd, 100), $legA->arrival, $legA->exitState);

        $arrivalDrift = abs($legB->arrival->diffInMinutes($whole['eta']));
        $this->assertLessThanOrEqual(2, $arrivalDrift,
            "Chained arrival drifted {$arrivalDrift} min from whole-route ETA (state not carried?)");

        $chainedDriving = $legA->stats['total_driving_min'] + $legB->stats['total_driving_min'];
        $this->assertEqualsWithDelta($whole['stats']['total_driving_min'], $chainedDriving, 1.0);
    }

    #[Test]
    public function exit_state_carries_into_the_next_leg(): void
    {
        // Leg A drives about 200 min from fresh: block about 70, daily about 340 remaining.
        $bdA = $this->makeBreakdown(50, 300, 200, [['country' => 'RO', 'points' => 50]]);
        $now = Carbon::parse('2026-07-13 08:00:00');

        $legA = $this->sim->simulateLeg($bdA, $now, DriverState::fresh(1));

        $this->assertEqualsWithDelta(70, $legA->exitState->blockRemainingMin, 3.0);
        $this->assertEqualsWithDelta(340, $legA->exitState->dailyRemainingMin, 3.0);
        $this->assertEquals(0, $legA->stats['break_count'], '200 min < 270 → no break yet');

        // Leg B with only about 70 min of block left must break almost immediately.
        $bdB = $this->makeBreakdown(50, 300, 200, [['country' => 'RO', 'points' => 50]]);
        $legB = $this->sim->simulateLeg($bdB, $legA->arrival, $legA->exitState);

        $this->assertGreaterThan(0, $legB->stats['break_count'],
            'Carried partial block (about 70 min) must force an early break on leg B');
    }

    // ─── DriverState behaviour ────────────────────────────────────────

    #[Test]
    public function partial_entry_block_triggers_early_break(): void
    {
        // block=60 but daily=540: a break (not a daily rest) is expected.
        $entry = DriverState::resuming(1, blockRemainingMin: 60.0, dailyRemainingMin: 540.0);
        $bd = $this->makeBreakdown(50, 300, 225, [['country' => 'RO', 'points' => 50]]);

        $leg = $this->sim->simulateLeg($bd, Carbon::parse('2026-07-13 08:00:00'), $entry);

        $this->assertGreaterThan(0, $leg->stats['break_count'], '60 min block remaining → break needed');
        $this->assertEquals(0, $leg->stats['daily_rest_count'], '225 min < 540 daily → no daily rest');
    }

    #[Test]
    public function entry_ban_after_a_rest_is_not_reconverted_to_a_rest(): void
    {
        // A leg departing INTO an active >=8h ban in the departure country.
        $bd = $this->makeBreakdown(50, 300, 180, [['country' => 'RO', 'points' => 50]]);
        $depart = Carbon::parse('2026-07-13 08:00:00'); // Monday
        $farDeadline = $depart->copy()->addWeek();
        $bans = ['RO' => [[
            'start' => $depart->copy()->subHour(),
            'end' => $depart->copy()->addHours(9), // 10h window, at least 8h remaining at departure
        ]]];

        // Driver NOT just rested (endedOnRest=false): the >=8h ban converts to a smart daily rest.
        $legFresh = $this->sim->simulateLeg(
            $bd, $depart, DriverState::resuming(1, 270.0, 540.0, weeklyDeadline: $farDeadline), $bans
        );
        $this->assertContains('smart_daily_rest', array_column($legFresh->itinerary, 'type'),
            'A driver not just rested converts the entry ban into a rest');

        // Driver who just rested (endedOnRest=true): the ban stays a ban_wait, no redundant rest.
        $legRested = $this->sim->simulateLeg(
            $bd, $depart, DriverState::resuming(1, 270.0, 540.0, weeklyDeadline: $farDeadline, endedOnRest: true), $bans
        );
        $types = array_column($legRested->itinerary, 'type');
        $this->assertNotContains('smart_daily_rest', $types,
            'A driver who just rested must not re-convert the entry ban into a rest (leg-boundary carry)');
        $this->assertContains('ban_wait', $types, 'The entry ban should be waited out, not rested');
    }

    #[Test]
    public function driver_state_round_trips_through_the_engine_array_solo(): void
    {
        $deadline = Carbon::parse('2026-07-19 00:00:00');
        $mid = DriverState::fromEngineState(
            ['blockRemaining' => 123.4, 'dailyRemaining' => 321.0, 'reducedRestCount' => 2,
                'lastCoords' => ['lat' => 46.1, 'lng' => 21.2]],
            1, $deadline, 2700,
        );

        $back = DriverState::fromEngineState($mid->toEngineState(), 1, $deadline, 2700);

        $this->assertEqualsWithDelta(123.4, $back->blockRemainingMin, 0.001);
        $this->assertEqualsWithDelta(321.0, $back->dailyRemainingMin, 0.001);
        $this->assertEquals(2, $back->reducedRestCount);
        $this->assertEquals(46.1, $back->lastLat);
        $this->assertEquals(21.2, $back->lastLng);
    }

    #[Test]
    public function driver_state_round_trips_through_the_engine_array_crew(): void
    {
        $deadline = Carbon::parse('2026-07-19 00:00:00');
        $fresh = DriverState::fresh(2);

        $back = DriverState::fromEngineState($fresh->toEngineState(), 2, $deadline, 2700);

        $this->assertEquals(2, $back->driverCount);
        $this->assertNull($back->dailyRemainingMin);
        $this->assertEqualsWithDelta(Simulator::CREW_MAX_DRIVING_MIN, $back->crewRemainingMin, 0.001);
        $this->assertEqualsWithDelta(Simulator::DRIVING_BLOCK_MIN, $back->blockRemainingMin, 0.001);
    }

    #[Test]
    public function crew_budget_round_trips_without_truncation(): void
    {
        // Regression guard: crewRemaining must survive a leg hand-off as a float.
        $deadline = Carbon::parse('2026-07-19 00:00:00');
        $state = DriverState::resuming(2, blockRemainingMin: 130.0, crewRemainingMin: 655.5, weeklyDeadline: $deadline);

        $engine = $state->toEngineState();
        $this->assertEqualsWithDelta(655.5, $engine['crewRemaining'], 0.001,
            'crewRemaining must not be truncated to int on hand-off');

        $back = DriverState::fromEngineState($engine, 2, $deadline, 2700);
        $this->assertEqualsWithDelta(655.5, $back->crewRemainingMin, 0.001);
    }

    #[Test]
    public function driver_state_serializes_and_rehydrates(): void
    {
        $deadline = Carbon::parse('2026-07-19 00:00:00');
        $state = DriverState::fromEngineState(
            ['blockRemaining' => 200.0, 'dailyRemaining' => 400.0, 'reducedRestCount' => 1, 'lastCoords' => null],
            1, $deadline, 2700,
        );

        $rehydrated = DriverState::fromArray($state->toArray());

        $this->assertEqualsWithDelta(200.0, $rehydrated->blockRemainingMin, 0.001);
        $this->assertEqualsWithDelta(400.0, $rehydrated->dailyRemainingMin, 0.001);
        $this->assertEquals(1, $rehydrated->reducedRestCount);
        $this->assertTrue($deadline->equalTo($rehydrated->weeklyDeadline));
    }

    // ─── Edge cases ───────────────────────────────────────────────────

    #[Test]
    public function empty_leg_returns_entry_state_unchanged(): void
    {
        $now = Carbon::parse('2026-07-13 08:00:00');
        $entry = DriverState::fresh(1);

        $leg = $this->sim->simulateLeg([], $now, $entry);

        $this->assertInstanceOf(LegResult::class, $leg);
        $this->assertTrue($leg->arrival->equalTo($now));
        $this->assertEmpty($leg->itinerary);
        $this->assertSame($entry, $leg->exitState);
        $this->assertEquals(0, $leg->stats['total_driving_min']);
    }

    // ─── Crew program and reduced rests carried across legs ───────────

    #[Test]
    public function the_crew_program_carries_from_one_leg_to_the_next(): void
    {
        // Two legs of 9h driving each, with 4h of waiting between them: the driving (18h) fits the
        // crew's 18h cap, but the elapsed time (over 22h) passes the 21h program. The program carries
        // from one leg to the next, so the second leg has a crew rest; each leg used to start from zero.
        $now = Carbon::parse('2026-07-13 08:00:00');
        $leg = fn (): array => $this->makeBreakdown(totalPoints: 200, totalKm: 720.0, totalMin: 540.0);

        $first = $this->sim->simulateLeg($leg(), $now, DriverState::fresh(2));
        $second = $this->sim->simulateLeg($leg(), $first->arrival->copy()->addHours(4), $first->exitState);

        $this->assertCount(0, array_filter($first->itinerary, fn (array $e): bool => $e['type'] === 'crew_rest'));
        $this->assertCount(1, array_filter($second->itinerary, fn (array $e): bool => $e['type'] === 'crew_rest'));
    }

    #[Test]
    public function reduced_rests_already_taken_carry_into_the_simulation(): void
    {
        // The three reduced rests taken this week carry over: the fourth daily rest is 11h, not 9h.
        // A driver starting from zero has all three available.
        $now = Carbon::parse('2026-07-13 08:00:00');
        $leg = fn (): array => $this->makeBreakdown(totalPoints: 200, totalKm: 800.0, totalMin: 720.0);

        $fresh = $this->sim->simulateLeg($leg(), $now, DriverState::fresh(1));
        $spent = $this->sim->simulateLeg($leg(), $now, DriverState::fresh(1, reducedRestCount: 3));

        $durations = fn (LegResult $r): array => array_values(array_map(
            fn (array $e) => $e['duration_min'],
            array_filter($r->itinerary, fn (array $e): bool => $e['type'] === 'daily_rest'),
        ));

        $this->assertSame([540], $durations($fresh));
        $this->assertSame([660], $durations($spent));
        $this->assertSame(3, $spent->exitState->reducedRestCount);
    }

    #[Test]
    public function the_daily_rest_is_chosen_by_the_reductions_taken(): void
    {
        // One rule for the daily rest, owned by the simulator: 9h while reductions remain, 11h after the third.
        $this->assertSame(540, Simulator::dailyRestFor(0));
        $this->assertSame(540, Simulator::dailyRestFor(2));
        $this->assertSame(660, Simulator::dailyRestFor(3));
        $this->assertSame(540, DriverState::fresh(1, reducedRestCount: 2)->dailyRestMinutes());
        $this->assertSame(660, DriverState::fresh(1, reducedRestCount: 3)->dailyRestMinutes());
        $this->assertSame(540, DriverState::fresh(2, reducedRestCount: 3)->dailyRestMinutes(), 'a crew always rests 9h');
    }

    #[Test]
    public function after_a_rest_the_day_is_full_and_a_reduction_is_spent_only_by_a_nine_hour_rest(): void
    {
        $tired = DriverState::resuming(1, 30.0, 0.0, reducedRestCount: 2);
        $rested = $tired->afterDailyRest();

        $this->assertSame(270.0, $rested->blockRemainingMin);
        $this->assertSame(540.0, $rested->dailyRemainingMin);
        $this->assertSame(3, $rested->reducedRestCount, 'a 9h rest is a reduction taken, as in the simulator');

        $full = DriverState::resuming(1, 30.0, 0.0, reducedRestCount: 3)->afterDailyRest();

        $this->assertSame(3, $full->reducedRestCount, 'an 11h rest is not a reduction');

        $crew = DriverState::resuming(2, 30.0, crewRemainingMin: 100.0, crewProgramUntil: 123)->afterDailyRest();

        $this->assertSame(1080.0, $crew->crewRemainingMin);
        $this->assertNull($crew->crewProgramUntil);
        $this->assertSame(0, $crew->reducedRestCount, 'a crew does not count reductions');
    }

    /**
     * One segment of `$minutes` minutes between two points in one country.
     *
     * @return list<RoutePoint>
     */
    private function weekSegment(int $minutes): array
    {
        return [
            new RoutePoint(1, 0.0, 'DE', 50.01, 9.01),
            new RoutePoint(2, (float) $minutes, 'DE', 50.02, 9.02),
        ];
    }

    /**
     * The itinerary as type, start, end; adjoining `drive`s are merged (the cut between legs).
     *
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function timeline(array $itinerary): array
    {
        $rows = [];
        foreach ($itinerary as $event) {
            $row = [$event['type'], $event['start']->toIso8601String(), $event['end']->toIso8601String()];
            $previous = $rows === [] ? null : $rows[array_key_last($rows)];

            if ($previous !== null && $previous[0] === 'drive' && $row[0] === 'drive' && $previous[2] === $row[1]) {
                $rows[array_key_last($rows)][2] = $row[2];

                continue;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    #[Test]
    public function two_legs_give_the_same_first_moment_as_one_whole_route(): void
    {
        $departAt = Carbon::parse('2026-07-16 06:00', 'Europe/Bucharest');
        $whole = $this->sim->simulateEta(
            $this->weekSegment(720), 1, $departAt, [], 1, 270, 540, 2700, null, null, [], null, null, null, 3000, 0,
        );

        $first = $this->sim->simulateLeg(
            $this->weekSegment(300), $departAt,
            DriverState::resuming(1, 270.0, 540.0, weekDrivenMin: 3000.0, lastWeekDrivenMin: 0.0),
        );

        $this->assertNull($first->stats['weekly_limit_at']);
        $this->assertNull($first->stats['weekly_limit_kind']);
        $this->assertSame(3300.0, $first->exitState->weekDrivenMin);

        $second = $this->sim->simulateLeg($this->weekSegment(420), $first->arrival, $first->exitState);

        $this->assertSame('56h', $second->stats['weekly_limit_kind']);
        $this->assertSame('2026-07-16 12:45', Carbon::parse($second->stats['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame($whole['stats']['weekly_limit_at'], $second->stats['weekly_limit_at']);
        $this->assertSame($whole['stats']['weekly_limit_kind'], $second->stats['weekly_limit_kind']);
        $this->assertEquals($whole['eta'], $second->arrival);
        $this->assertSame(
            $this->timeline($whole['itinerary']),
            $this->timeline(array_merge($first->itinerary, $second->itinerary)),
        );
    }

    #[Test]
    public function a_leg_with_no_room_left_reports_its_own_start(): void
    {
        $leg = $this->sim->simulateLeg(
            $this->weekSegment(300), Carbon::parse('2026-07-16 06:00', 'Europe/Bucharest'),
            DriverState::resuming(1, 270.0, 540.0, weekDrivenMin: 3360.0, lastWeekDrivenMin: 0.0),
        );

        $this->assertSame('2026-07-16 06:00', Carbon::parse($leg->stats['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('56h', $leg->stats['weekly_limit_kind']);
    }

    #[Test]
    public function an_empty_leg_has_the_keys(): void
    {
        $at = Carbon::parse('2026-07-16 06:00', 'Europe/Bucharest');
        $empty = LegResult::empty($at, DriverState::fresh());

        $this->assertArrayHasKey('weekly_limit_at', $empty->stats);
        $this->assertArrayHasKey('weekly_limit_kind', $empty->stats);
        $this->assertNull($empty->stats['weekly_limit_at']);
        $this->assertNull($empty->stats['weekly_limit_kind']);

        $viaSimulator = $this->sim->simulateLeg([], $at, DriverState::fresh());
        $this->assertNull($viaSimulator->stats['weekly_limit_at']);
        $this->assertArrayHasKey('weekly_limit_kind', $viaSimulator->stats);
    }

    #[Test]
    public function an_old_state_without_figures_starts_from_zero(): void
    {
        $old = DriverState::fromArray([
            'driver_count' => 1,
            'block_remaining_min' => 270.0,
            'daily_remaining_min' => 540.0,
            'weekly_rest_minutes' => 2700,
        ]);

        $leg = $this->sim->simulateLeg($this->weekSegment(720), Carbon::parse('2026-07-16 06:00', 'Europe/Bucharest'), $old);

        $this->assertNull($leg->stats['weekly_limit_at']);
        $this->assertNull($leg->stats['weekly_limit_kind']);
    }

    #[Test]
    public function figures_not_given_stay_empty_through_the_exit_state(): void
    {
        $at = Carbon::parse('2026-07-16 06:00', 'Europe/Bucharest');
        $fresh = $this->sim->simulateLeg($this->weekSegment(720), $at, DriverState::fresh());
        $given = $this->sim->simulateLeg(
            $this->weekSegment(720), $at,
            DriverState::fresh(weekDrivenMin: 100.0, lastWeekDrivenMin: 0.0),
        );

        $this->assertNull($fresh->exitState->weekDrivenMin);
        $this->assertNull($fresh->exitState->lastWeekDrivenMin);
        $this->assertNull($fresh->exitState->weekStartTs);
        $this->assertStringEndsWith('|-|-|-', $fresh->exitState->fingerprint());
        $this->assertSame(820.0, $given->exitState->weekDrivenMin);
        $this->assertSame(0.0, $given->exitState->lastWeekDrivenMin);
        $this->assertSame(1783900800, $given->exitState->weekStartTs);
    }
}
