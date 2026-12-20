<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The solo driver's daily program, 13 / 15 h (Regulation 561/2006 art. 8(2)): the daily rest must start within 24 h
 * of the end of the one before, so after 15 h when a 9 h rest follows and after 13 h when an 11 h one does. Everything
 * the driver spends time on counts against it, as against the crew's 21 h program ({@see Simulator::soloProgramFor()}).
 */
class SimulatorSoloProgramTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    private function at(string $time, string $date = '2026-07-13'): Carbon
    {
        return Carbon::parse($date.' '.$time);
    }

    /**
     * Points in Germany, one leg of the given duration between consecutive points; the first point has sequence 1.
     *
     * @return list<RoutePoint>
     */
    private function route(float ...$legMinutes): array
    {
        return $this->routeFrom(1, ...$legMinutes);
    }

    /**
     * @return list<RoutePoint>
     */
    private function routeFrom(int $firstSequence, float ...$legMinutes): array
    {
        $rows = [new RoutePoint($firstSequence, 0.0, 'DE', 50.0, 10.0)];

        foreach ($legMinutes as $i => $minutes) {
            $rows[] = new RoutePoint($firstSequence + $i + 1, $minutes, 'DE', 50.0 + ($i + 1) * 0.1, 10.0 + ($i + 1) * 0.1);
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return list<string>
     */
    private function shape(array $itinerary): array
    {
        return array_map(
            fn (array $event): string => $event['type'].' '.$event['start']->format('H:i').'-'.$event['end']->format('H:i'),
            $itinerary
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return list<array<string, mixed>>
     */
    private function ofType(array $itinerary, string $type): array
    {
        return array_values(array_filter($itinerary, fn (array $event): bool => $event['type'] === $type));
    }

    /**
     * @return array<string, mixed>
     */
    private function unload(int $afterSequence, int $minutes): array
    {
        return ['after_sequence' => $afterSequence, 'minutes' => $minutes, 'type' => 'unload', 'stop_id' => 1, 'stop_sequence' => 1];
    }

    #[Test]
    public function the_solo_program_is_15_hours_while_reductions_are_left_and_13_after_three(): void
    {
        $this->assertSame(1440, Simulator::DAILY_WINDOW_MIN);
        $this->assertSame(900, Simulator::SOLO_PROGRAM_MAX_MIN);
        $this->assertSame(900, Simulator::soloProgramFor(0));
        $this->assertSame(900, Simulator::soloProgramFor(2));
        $this->assertSame(780, Simulator::soloProgramFor(3));
        $this->assertSame(780, Simulator::soloProgramFor(5));
    }

    #[Test]
    public function an_unknown_program_is_the_whole_one_from_the_first_move(): void
    {
        $result = $this->sim->simulateEta(
            $this->route(240, 240),
            1,
            $this->at('06:00'),
            [],
            stopovers: [$this->unload(2, 480)],
        );

        $this->assertSame(
            ['drive 06:00-10:00', 'unload 10:00-18:00', 'drive 18:00-21:00', 'daily_rest 21:00-06:00', 'drive 06:00-07:00'],
            $this->shape($result['itinerary'])
        );
        $this->assertSame('2026-07-14 07:00', $result['eta']->format('Y-m-d H:i'));
        $this->assertSame(1, $result['stats']['daily_rest_count']);
    }

    /**
     * @return array<string, array{int, string, int}>
     */
    public static function restsAfterTheReductions(): array
    {
        return [
            'after three reductions the program is 13 hours and the rest 11' => [3, '19:00', 660],
            'with no reductions taken the program is 15 hours and the rest 9' => [0, '21:00', 540],
        ];
    }

    #[Test]
    #[DataProvider('restsAfterTheReductions')]
    public function after_three_reductions_the_program_is_13_hours(int $reducedRestCount, string $restStart, int $restMinutes): void
    {
        $ban = ['start' => $this->at('08:00'), 'end' => $this->at('15:00')];
        $entry = DriverState::resuming(1, 270.0, 540.0, reducedRestCount: $reducedRestCount, weeklyDeadline: $this->at('06:00', '2026-07-23'));

        $leg = $this->sim->simulateLeg($this->route(480), $this->at('06:00'), $entry, ['DE' => [$ban]]);

        $rest = $this->ofType($leg->itinerary, 'daily_rest')[0];

        $this->assertSame($restStart, $rest['start']->format('H:i'));
        $this->assertSame($restMinutes, $rest['duration_min']);
    }

    #[Test]
    public function with_no_reductions_and_the_block_on_the_road_the_break_shows_before_the_rest(): void
    {
        $ban = ['start' => $this->at('08:00'), 'end' => $this->at('15:00')];
        $entry = DriverState::resuming(1, 270.0, 540.0, reducedRestCount: 0, weeklyDeadline: $this->at('06:00', '2026-07-23'));

        $leg = $this->sim->simulateLeg($this->route(480), $this->at('06:00'), $entry, ['DE' => [$ban]]);

        $this->assertSame(
            ['drive 06:00-08:00', 'ban_wait 08:00-15:00', 'drive 15:00-19:30', 'break_45min 19:30-20:15', 'drive 20:15-21:00', 'daily_rest 21:00-06:00', 'drive 06:00-06:45'],
            $this->shape($leg->itinerary)
        );
    }

    #[Test]
    public function the_program_the_caller_gives_cuts_the_day(): void
    {
        $cut = $this->sim->simulateEta($this->route(240), 1, $this->at('06:00'), [], soloProgramMinutes: 120);

        $this->assertSame(
            ['drive 06:00-08:00', 'daily_rest 08:00-17:00', 'drive 17:00-19:00'],
            $this->shape($cut['itinerary'])
        );

        $spent = $this->sim->simulateEta($this->route(240), 1, $this->at('06:00'), [], soloProgramMinutes: 0);

        $this->assertSame('daily_rest', $spent['itinerary'][0]['type']);
        $this->assertSame('06:00', $spent['itinerary'][0]['start']->format('H:i'));
        $this->assertSame(1, $spent['stats']['daily_rest_count']);
        $this->assertCount(1, $this->ofType($spent['itinerary'], 'daily_rest'));

        $capped = $this->sim->simulateEta($this->route(1200), 1, $this->at('06:00'), [], soloProgramMinutes: 5000);
        $whole = $this->sim->simulateEta($this->route(1200), 1, $this->at('06:00'), []);

        $this->assertSame($this->shape($whole['itinerary']), $this->shape($capped['itinerary']));
    }

    #[Test]
    public function a_crew_ignores_the_solo_program(): void
    {
        $withParam = $this->sim->simulateEta($this->route(240), 1, $this->at('06:00'), [], driverCount: 2, soloProgramMinutes: 0);
        $without = $this->sim->simulateEta($this->route(240), 1, $this->at('06:00'), [], driverCount: 2);

        $this->assertSame($this->shape($without['itinerary']), $this->shape($withParam['itinerary']));
        $this->assertSame('drive', $withParam['itinerary'][0]['type']);
    }

    #[Test]
    public function a_program_that_ends_during_a_stop_puts_the_rest_once(): void
    {
        $result = $this->sim->simulateEta(
            $this->route(60, 60),
            1,
            $this->at('06:00'),
            [],
            stopovers: [$this->unload(2, 300)],
            soloProgramMinutes: 120,
        );

        $this->assertSame(
            ['drive 06:00-07:00', 'unload 07:00-12:00', 'daily_rest 12:00-21:00', 'drive 21:00-22:00'],
            $this->shape($result['itinerary'])
        );
        $this->assertSame('2026-07-13 22:00', $result['eta']->format('Y-m-d H:i'));
        $this->assertCount(4, $result['itinerary']);
    }

    #[Test]
    public function two_legs_carry_the_program(): void
    {
        $ban = ['start' => $this->at('08:00'), 'end' => $this->at('15:00')];
        $entry = DriverState::resuming(1, 270.0, 540.0, weeklyDeadline: $this->at('06:00', '2026-07-23'));

        $whole = $this->sim->simulateLeg($this->route(480), $this->at('06:00'), $entry, ['DE' => [$ban]]);

        $first = $this->sim->simulateLeg($this->route(120), $this->at('06:00'), $entry, ['DE' => [$ban]]);
        $second = $this->sim->simulateLeg($this->routeFrom(10, 360), $first->arrival, $first->exitState, ['DE' => [$ban]]);

        $this->assertNotNull($first->exitState->soloProgramUntil);
        $this->assertSame($this->at('21:00')->getTimestamp(), $first->exitState->soloProgramUntil);

        $restsOf = fn (array $itinerary): array => $this->shape(array_values(array_filter(
            $itinerary,
            fn (array $event): bool => $event['type'] !== 'drive'
        )));

        $this->assertSame($restsOf($whole->itinerary), $restsOf(array_merge($first->itinerary, $second->itinerary)));
        $this->assertSame($whole->arrival->format('c'), $second->arrival->format('c'));
        $this->assertSame($whole->exitState->soloProgramUntil, $second->exitState->soloProgramUntil);
    }

    #[Test]
    public function an_old_state_without_the_key_loads_and_the_program_is_carried(): void
    {
        $old = DriverState::fromArray(['driver_count' => 1, 'block_remaining_min' => 100.0]);

        $this->assertNull($old->soloProgramUntil);

        $until = $this->at('21:00')->getTimestamp();
        $state = DriverState::resuming(1, 100.0, 200.0, soloProgramUntil: $until);

        $this->assertSame($until, $state->soloProgramUntil);
        $this->assertSame($until, DriverState::fromArray($state->toArray())->soloProgramUntil);
        $this->assertNotNull($state->toArray()['solo_program_until']);
        $this->assertNull($old->toArray()['solo_program_until']);

        $this->assertNotSame($state->fingerprint(), DriverState::resuming(1, 100.0, 200.0)->fingerprint());
        $this->assertNotSame($state->fingerprint(), DriverState::resuming(1, 100.0, 200.0, soloProgramUntil: $until + 60)->fingerprint());

        $this->assertNull($state->afterDailyRest()->soloProgramUntil);
        $this->assertNull($state->afterWeeklyRest()->soloProgramUntil);
        $this->assertNull($state->afterStay(2700)->soloProgramUntil);
        $this->assertNull($state->afterStay(660)->soloProgramUntil);
    }

    #[Test]
    public function a_break_and_a_short_stay_leave_the_program_alone(): void
    {
        $until = $this->at('21:00')->getTimestamp();
        $state = DriverState::resuming(1, 100.0, 200.0, reducedRestCount: 1, weeklyDeadline: $this->at('06:00', '2026-07-23'), soloProgramUntil: $until);

        $this->assertSame($until, $state->afterStay(60)->soloProgramUntil);
        $this->assertSame($until, $state->afterStay(10)->soloProgramUntil);
        $this->assertSame($until, $state->withWeeklyDeadline($this->at('06:00', '2026-07-25'))->soloProgramUntil);
        $this->assertSame($until, $state->withWeeklyDeadlineIfMissing($this->at('06:00', '2026-07-25'))->soloProgramUntil);
        $this->assertSame($until, $state->cappedToNormal()->soloProgramUntil);
        $this->assertSame($until, DriverState::fromEngineState($state->toEngineState(), 1, $this->at('06:00', '2026-07-23'), 2700)->soloProgramUntil);
        $this->assertArrayHasKey('soloProgramUntil', $state->toEngineState());
    }

    #[Test]
    public function a_rest_sized_stay_in_the_middle_of_the_tour_restarts_the_program(): void
    {
        $result = $this->sim->simulateEta(
            $this->route(240, 240, 240),
            1,
            $this->at('06:00'),
            [],
            stopovers: [$this->unload(2, 660), $this->unload(3, 60)],
        );

        $this->assertSame(
            ['drive 06:00-10:00', 'unload 10:00-21:00', 'drive 21:00-01:00', 'unload 01:00-02:00', 'drive 02:00-06:00'],
            $this->shape($result['itinerary'])
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function etdRoutes(): array
    {
        return [
            'a route of 480 minutes' => [480],
            'a route of 540 minutes, a day longer than the program' => [540],
        ];
    }

    /**
     * The minutes of each working day of an itinerary: from its start (or the end of a daily rest) to the start of
     * the next rest (or to the arrival).
     *
     * @param  list<array<string, mixed>>  $itinerary
     * @return list<int>
     */
    private function workingDays(array $itinerary, Carbon $departure, Carbon $arrival): array
    {
        $days = [];
        $dayStart = $departure->copy();

        foreach ($itinerary as $event) {
            if (in_array($event['type'], ['daily_rest', 'smart_daily_rest'], true)) {
                $days[] = (int) $dayStart->diffInMinutes($event['start'], true);
                $dayStart = $event['end']->copy();
            }
        }

        $days[] = (int) $dayStart->diffInMinutes($arrival, true);

        return $days;
    }

    #[Test]
    #[DataProvider('etdRoutes')]
    public function the_etd_leaves_no_working_day_over_the_solo_program(int $driveMinutes): void
    {
        $arrival = Carbon::parse('2026-03-02 22:00', 'Europe/Berlin');
        $banEnd = $arrival->copy()->subMinutes($driveMinutes / 2);
        $bans = ['DE' => [['start' => $banEnd->copy()->subHours(7), 'end' => $banEnd]]];
        $route = $this->route($driveMinutes / 2, $driveMinutes / 2);

        $etd = $this->sim->simulateEtd($route, $arrival, $bans);

        foreach ($this->workingDays($etd['itinerary'], $etd['etd'], $arrival) as $minutes) {
            $this->assertLessThanOrEqual(Simulator::SOLO_PROGRAM_MAX_MIN, $minutes, 'a working day is over the solo program');
        }

        $forward = $this->sim->simulateEta($route, 1, $etd['etd'], $bans);

        $this->assertTrue($forward['eta']->lessThanOrEqualTo($arrival), 'from the etd the driver arrives by the requested time at the latest');
    }

    /**
     * With the program given as 120 minutes, every event that clears the program lets the driver drive a whole new
     * program: no extra daily rest after it.
     *
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function eventsThatClearTheProgram(): array
    {
        return [
            'a 9 h ban absorbed into a rest' => [
                ['route' => [240], 'bans' => [['06:00', '15:00']]],
                ['smart_daily_rest 06:00-15:00', 'drive 15:00-19:00'],
            ],
            'the weekly rest' => [
                ['route' => [240], 'weekStart' => '2026-07-07 07:00'],
                ['drive 06:00-08:00', 'weekly_rest 08:00-05:00', 'drive 05:00-07:00'],
            ],
            'a 9 h stop, a reduced rest' => [
                ['route' => [60, 240], 'stopovers' => [[2, 540]]],
                ['drive 06:00-07:00', 'unload 07:00-16:00', 'drive 16:00-20:00'],
            ],
            'a stop with resets_crew' => [
                ['route' => [60, 240], 'stopovers' => [[2, 90, true]]],
                ['drive 06:00-07:00', 'unload 07:00-08:30', 'drive 08:30-12:30'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('eventsThatClearTheProgram')]
    public function an_event_that_is_a_rest_clears_the_program(array $scenario, array $expected): void
    {
        $bans = array_map(
            fn (array $ban): array => ['start' => $this->at($ban[0]), 'end' => $this->at($ban[1])],
            $scenario['bans'] ?? []
        );
        $stopovers = array_map(
            fn (array $stop): array => $this->unload($stop[0], $stop[1]) + (($stop[2] ?? false) ? ['resets_crew' => true] : []),
            $scenario['stopovers'] ?? []
        );

        $result = $this->sim->simulateEta(
            $this->route(...$scenario['route']),
            1,
            $this->at('06:00'),
            $bans === [] ? [] : ['DE' => $bans],
            workWeekStart: isset($scenario['weekStart']) ? Carbon::parse($scenario['weekStart']) : null,
            stopovers: $stopovers,
            soloProgramMinutes: 120,
        );

        $this->assertSame($expected, $this->shape($result['itinerary']));
    }

    #[Test]
    public function two_legs_with_the_stop_between_them_give_what_the_simulator_gives_with_the_stop_inside(): void
    {
        $inside = $this->sim->simulateEta(
            $this->route(60, 60),
            1,
            $this->at('06:00'),
            [],
            stopovers: [$this->unload(2, 300)],
            soloProgramMinutes: 120,
        );

        $entry = DriverState::resuming(1, 270.0, 540.0, weeklyDeadline: $this->at('06:00', '2026-07-23'), soloProgramUntil: $this->at('08:00')->getTimestamp());
        $first = $this->sim->simulateLeg($this->route(60), $this->at('06:00'), $entry);
        $stay = $first->exitState->afterStay(300);
        $second = $this->sim->simulateLeg($this->route(60), $first->arrival->copy()->addMinutes(300), $stay);

        $this->assertSame($inside['eta']->format('c'), $second->arrival->format('c'));
        $this->assertSame('2026-07-13 22:00', $second->arrival->format('Y-m-d H:i'));
        $this->assertSame(['daily_rest 12:00-21:00', 'drive 21:00-22:00'], $this->shape($second->itinerary));
    }
}
