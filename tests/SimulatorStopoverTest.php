<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use EuDrivingTime\StayRest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Stopovers ({@see Simulator::simulateEta()}, parameter `$stopovers`): the weekly deadline, stops without an id,
 * and reduced rests counted the same way as in {@see DriverState::afterStay()}. Also the shape of the itinerary
 * around a long stop: no phantom break, no drive of a few seconds.
 */
class SimulatorStopoverTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    /**
     * Points in one country, `$minutesPerStep` minutes apart.
     *
     * @return list<RoutePoint>
     */
    private function makeBreakdown(int $points = 11, int $minutesPerStep = 30, string $country = 'DE'): array
    {
        $rows = [];

        for ($i = 0; $i < $points; $i++) {
            $rows[] = new RoutePoint($i + 1, $i === 0 ? 0.0 : (float) $minutesPerStep, $country, 50.0 + ($i * 0.01), 9.0 + ($i * 0.01));
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function unloadStop(array $overrides = []): array
    {
        return array_merge([
            'after_sequence' => 5,
            'minutes' => 120,
            'type' => 'unload',
            'stop_id' => 7,
            'stop_sequence' => 1,
        ], $overrides);
    }

    /**
     * @param  array<int, array<string, mixed>>  $stopovers
     * @param  list<RoutePoint>|null  $breakdown
     * @return array{eta: CarbonInterface, itinerary: array, stats: array}
     */
    private function runWithStops(array $stopovers, string $workWeekStart = '2026-07-07 08:49:00', ?array $breakdown = null): array
    {
        return $this->sim->simulateEta(
            $breakdown ?? $this->makeBreakdown(),
            1,
            Carbon::parse('2026-07-13 06:00:00'),
            [],
            1,
            270,
            540,
            2700,
            Carbon::parse($workWeekStart),
            null,
            $stopovers,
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

    #[Test]
    public function a_stop_across_the_weekly_deadline_takes_exactly_one_weekly_rest(): void
    {
        $result = $this->runWithStops([$this->unloadStop()]);

        $weeklyRests = $this->ofType($result['itinerary'], 'weekly_rest');

        $this->assertSame(1, $result['stats']['weekly_rest_count']);
        $this->assertCount(1, $weeklyRests);
        $this->assertSame(2700, $weeklyRests[0]['duration_min']);
        $this->assertSame('2026-07-15 10:00:00', $result['eta']->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function with_resets_crew_the_new_crew_has_no_weekly_rest_and_nothing_is_doubled(): void
    {
        $result = $this->runWithStops([$this->unloadStop(['resets_crew' => true])]);

        $this->assertSame(0, $result['stats']['weekly_rest_count']);
        $this->assertSame([], $this->ofType($result['itinerary'], 'weekly_rest'));
        $this->assertSame('2026-07-13 10:30:00', $result['eta']->copy()->subMinutes(150)->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_stop_without_an_id_raises_no_warning(): void
    {
        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $result = $this->runWithStops([[
                'after_sequence' => 5,
                'minutes' => 120,
                'type' => 'unload',
            ]]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);

        $unload = $this->ofType($result['itinerary'], 'unload')[0];

        $this->assertArrayHasKey('stop_id', $unload);
        $this->assertArrayHasKey('stop_sequence', $unload);
        $this->assertNull($unload['stop_id']);
        $this->assertNull($unload['stop_sequence']);
    }

    /**
     * The driver's state after the engine has gone through the stops. simulateLeg takes no stopovers, so the
     * forward core ({@see Simulator::runForward()}) is called directly, on its own working state.
     *
     * Also returns the weekly deadline at the end, under the key `weeklyDeadline`.
     *
     * @param  array<int, array<string, mixed>>  $stopovers
     * @param  list<RoutePoint>|null  $breakdown
     * @return array<string, mixed>
     */
    private function engineStateAfterStops(array $stopovers, int $reducedRestCount, int $driverCount = 1, string $weeklyDeadline = '2026-07-20 06:00:00', ?array $breakdown = null): array
    {
        $engine = new ReflectionClass(Simulator::class);

        $state = $engine->getMethod('initDriverState')->invoke($this->sim, $driverCount);
        $state['reducedRestCount'] = $reducedRestCount;

        $result = $engine->getMethod('runForward')->invoke(
            $this->sim,
            $breakdown ?? $this->makeBreakdown(),
            Carbon::parse('2026-07-13 06:00:00'),
            [],
            $state,
            Carbon::parse($weeklyDeadline),
            2700,
            $driverCount,
            [],
            false,
            $stopovers,
        );

        return $result['state'] + ['weeklyDeadline' => $result['weeklyDeadline']];
    }

    #[Test]
    public function a_nine_hour_stop_counts_the_reduction_like_after_stay(): void
    {
        $state = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 540])], 0);

        $this->assertSame(1, DriverState::fresh(1)->afterStay(540)->reducedRestCount);
        $this->assertSame(1, $state['reducedRestCount']);
    }

    #[Test]
    public function a_nine_hour_stop_after_three_reductions_counts_no_more(): void
    {
        $state = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 540])], 3);

        $this->assertSame(3, $state['reducedRestCount']);
    }

    #[Test]
    public function a_short_stop_does_not_count_a_reduction(): void
    {
        $state = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 120])], 0);

        $this->assertSame(0, $state['reducedRestCount']);
    }

    #[Test]
    public function a_crew_keeps_no_count_of_reductions_at_a_stop(): void
    {
        $state = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 540])], 0, 2);

        $this->assertSame(0, $state['reducedRestCount']);
    }

    #[Test]
    public function a_stop_as_long_as_a_weekly_rest_gives_the_reductions_back_like_after_stay(): void
    {
        $state = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 2700])], 2);

        $this->assertSame(0, DriverState::fresh(1, reducedRestCount: 2)->afterStay(2700)->reducedRestCount);
        $this->assertSame(0, $state['reducedRestCount']);
    }

    #[Test]
    public function an_eleven_hour_stop_resets_the_day_but_does_not_use_a_reduction(): void
    {
        $this->assertSame(1, $this->engineStateAfterStops([$this->unloadStop(['minutes' => 700])], 1)['reducedRestCount']);
        $this->assertSame(1, $this->engineStateAfterStops([$this->unloadStop(['minutes' => 660])], 1)['reducedRestCount']);
        $this->assertSame(2, $this->engineStateAfterStops([$this->unloadStop(['minutes' => 659])], 1)['reducedRestCount']);
        $this->assertSame(1, DriverState::fresh(1, reducedRestCount: 1)->afterStay(700)->reducedRestCount);
    }

    #[Test]
    public function a_45_hour_stop_across_the_deadline_is_the_weekly_rest(): void
    {
        $stopovers = [$this->unloadStop(['minutes' => 2700])];

        $result = $this->runWithStops($stopovers, '2026-07-07 08:49:00');

        $this->assertSame([], $this->ofType($result['itinerary'], 'weekly_rest'));
        $this->assertSame(0, $result['stats']['weekly_rest_count']);
        $this->assertSame('2026-07-15 08:00:00', $result['eta']->format('Y-m-d H:i:s'));

        $state = $this->engineStateAfterStops($stopovers, 2, 1, '2026-07-13 08:49:00');

        $this->assertSame('2026-07-21 05:00:00', $state['weeklyDeadline']->format('Y-m-d H:i:s'));
        $this->assertSame(0, $state['reducedRestCount']);
        $this->assertSame(0, $state['weeklyRestCount'] ?? 0);
    }

    #[Test]
    public function a_45_hour_stop_that_does_not_reach_the_deadline_moves_it(): void
    {
        $stopovers = [$this->unloadStop(['minutes' => 2700])];

        $result = $this->runWithStops($stopovers, '2026-07-12 06:00:00');

        $this->assertSame([], $this->ofType($result['itinerary'], 'weekly_rest'));
        $this->assertSame('2026-07-15 08:00:00', $result['eta']->format('Y-m-d H:i:s'));

        $state = $this->engineStateAfterStops($stopovers, 2, 1, '2026-07-18 06:00:00');

        $this->assertSame(0, $state['reducedRestCount']);
        $this->assertSame('2026-07-21 05:00:00', $state['weeklyDeadline']->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_ten_hour_stop_over_the_deadline_stays_a_daily_rest_and_the_weekly_one_follows(): void
    {
        $result = $this->runWithStops([$this->unloadStop(['minutes' => 600])], '2026-07-07 08:49:00');

        $weeklyRests = $this->ofType($result['itinerary'], 'weekly_rest');

        $this->assertCount(1, $weeklyRests);
        $this->assertSame(2700, $weeklyRests[0]['duration_min']);
        $this->assertSame('2026-07-13 18:00:00', $weeklyRests[0]['start']->format('Y-m-d H:i:s'));
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
    }

    #[Test]
    public function waiting_until_the_until_time_counts_as_the_stay(): void
    {
        $withUntil = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 120, 'until' => '2026-07-13 20:00:00'])], 0);
        $withoutUntil = $this->engineStateAfterStops([$this->unloadStop(['minutes' => 120])], 0);

        $this->assertSame(360.0, (float) $withUntil['dailyRemaining']);
        $this->assertSame(0, $withUntil['reducedRestCount']);
        $this->assertSame(240.0, (float) $withoutUntil['dailyRemaining']);
    }

    #[Test]
    public function any_stay_of_45_minutes_resets_the_block(): void
    {
        $breakdown = $this->makeBreakdown(15);

        $reset = $this->runWithStops([$this->unloadStop(['after_sequence' => 7, 'minutes' => 45])], '2026-07-12 06:00:00', $breakdown);
        $short = $this->runWithStops([$this->unloadStop(['after_sequence' => 7, 'minutes' => 44])], '2026-07-12 06:00:00', $breakdown);

        $this->assertSame([], $this->ofType($reset['itinerary'], 'break_45min'));
        $this->assertSame('2026-07-13 13:45:00', $reset['eta']->format('Y-m-d H:i:s'));
        $this->assertCount(1, $this->ofType($short['itinerary'], 'break_45min'));
        $this->assertSame('2026-07-13 14:29:00', $short['eta']->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function the_thresholds_of_the_daily_rest_at_a_stop(): void
    {
        $this->assertSame(StayRest::None, Simulator::restOfStay(44, 0, 2700, 1));
        $this->assertSame(StayRest::Break, Simulator::restOfStay(45, 0, 2700, 1));
        $this->assertSame(StayRest::Break, Simulator::restOfStay(539, 0, 2700, 1));
        $this->assertSame(StayRest::ReducedDaily, Simulator::restOfStay(540, 0, 2700, 1));
        $this->assertSame(StayRest::ReducedDaily, Simulator::restOfStay(659, 0, 2700, 1));
        $this->assertSame(StayRest::Daily, Simulator::restOfStay(660, 0, 2700, 1));
        $this->assertSame(StayRest::Break, Simulator::restOfStay(659, 3, 2700, 1));
        $this->assertSame(StayRest::Daily, Simulator::restOfStay(660, 3, 2700, 1));
        $this->assertSame(StayRest::Daily, Simulator::restOfStay(2699, 0, 2700, 1));
        $this->assertSame(StayRest::Weekly, Simulator::restOfStay(2700, 0, 2700, 1));
        $this->assertSame(StayRest::Daily, Simulator::restOfStay(540, 0, 2700, 2));
        $this->assertSame(StayRest::Break, Simulator::restOfStay(539, 0, 2700, 2));
        $this->assertSame(StayRest::None, Simulator::restOfStay(44, 0, 2700, 2));
    }

    /**
     * @param  array<int, array<string, mixed>>  $stopovers
     * @param  array<string, list<array{start: CarbonInterface, end: CarbonInterface}>>  $bans
     * @param  list<RoutePoint>  $breakdown
     * @return array{eta: CarbonInterface, itinerary: array, stats: array}
     */
    private function runRoute(array $breakdown, array $stopovers = [], int $driverCount = 1, array $bans = []): array
    {
        return $this->sim->simulateEta(
            $breakdown,
            1,
            Carbon::parse('2026-07-13 06:00:00'),
            $bans,
            $driverCount,
            270,
            540,
            2700,
            null,
            null,
            $stopovers,
        );
    }

    #[Test]
    public function no_phantom_break_appears_after_a_fifteen_hour_stop(): void
    {
        $result = $this->runRoute(
            $this->makeBreakdown(21, 20),
            [$this->unloadStop(['after_sequence' => 10, 'minutes' => 900])],
        );

        $this->assertCount(0, $this->ofType($result['itinerary'], 'break_45min'));
        $this->assertSame(0, $result['stats']['break_count']);
        $this->assertSame(
            $result['eta']->format('Y-m-d H:i:s'),
            end($result['itinerary'])['end']->format('Y-m-d H:i:s'),
        );
    }

    #[Test]
    public function a_short_stop_with_resets_crew_leaves_no_phantom_break(): void
    {
        $result = $this->runRoute(
            $this->makeBreakdown(21, 20),
            [$this->unloadStop(['after_sequence' => 10, 'minutes' => 120, 'resets_crew' => true])],
        );

        $this->assertCount(0, $this->ofType($result['itinerary'], 'break_45min'));
        $this->assertSame(0, $result['stats']['break_count']);
        $this->assertSame(
            $result['eta']->format('Y-m-d H:i:s'),
            end($result['itinerary'])['end']->format('Y-m-d H:i:s'),
        );
    }

    /**
     * @return array<string, array{0: int, 1: array<int, array<string, mixed>>, 2: int, 3: bool}>
     */
    public static function itineraryScenarios(): array
    {
        return [
            'short solo' => [11, [], 1, false],
            'long solo, with a 45 min break' => [21, [], 1, false],
            'solo with a short stop' => [21, [['after_sequence' => 10, 'minutes' => 120, 'type' => 'unload']], 1, false],
            'solo with a 15 hour stop' => [21, [['after_sequence' => 10, 'minutes' => 900, 'type' => 'unload']], 1, false],
            'crew with a crew reset' => [31, [['after_sequence' => 15, 'minutes' => 120, 'type' => 'unload', 'resets_crew' => true]], 2, false],
            'solo with a ban' => [21, [], 1, true],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $stopovers
     */
    #[Test]
    #[DataProvider('itineraryScenarios')]
    public function the_itinerary_and_the_eta_say_the_same_thing(int $points, array $stopovers, int $driverCount, bool $withBan): void
    {
        $bans = $withBan
            ? ['DE' => [['start' => Carbon::parse('2026-07-13 08:00:00'), 'end' => Carbon::parse('2026-07-13 11:00:00')]]]
            : [];

        $result = $this->runRoute($this->makeBreakdown($points, 20), $stopovers, $driverCount, $bans);

        $this->assertSame(
            $result['eta']->format('Y-m-d H:i:s'),
            end($result['itinerary'])['end']->format('Y-m-d H:i:s'),
        );

        $pauses = $this->ofType($result['itinerary'], 'break_45min');
        $restTypes = ['break_45min', 'daily_rest', 'smart_daily_rest', 'weekly_rest', 'crew_rest'];
        $rests = array_filter($result['itinerary'], fn (array $event): bool => in_array($event['type'], $restTypes, true));

        $this->assertSame(count($pauses) * 45, array_sum(array_column($pauses, 'duration_min')));
        $this->assertSame($result['stats']['break_count'], count($rests));
    }

    /**
     * Routes with fractional segments, start times and bans with seconds, like real data: at borders, stops
     * or bans a drive of a few tenths of a second used to be left over.
     *
     * @return list<RoutePoint>
     */
    private function fractionalRoute(int $points): array
    {
        $rows = [];

        for ($i = 0; $i < $points; $i++) {
            $rows[] = new RoutePoint($i + 1, $i === 0 ? 0.0 : mt_rand(1, 999) / 100, $i * 2 >= $points ? 'AT' : 'DE', 50.0 + ($i * 0.01), 9.0 + ($i * 0.01));
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $itinerary
     */
    private function assertNoTinyDrive(array $itinerary, string $label): void
    {
        foreach ($itinerary as $event) {
            if ($event['type'] === 'drive') {
                $this->assertGreaterThanOrEqual(0.05, $event['duration_min'], $label.': drive of '.$event['duration_min'].' min');
            }
        }
    }

    #[Test]
    public function the_itinerary_has_no_drive_shorter_than_three_seconds(): void
    {
        mt_srand(5);

        for ($run = 0; $run < 150; $run++) {
            $points = mt_rand(8, 100);
            $breakdown = $this->fractionalRoute($points);
            $start = Carbon::parse('2026-07-13 06:00:17')->addMinutes(mt_rand(0, 7 * 1440))->addSeconds(mt_rand(0, 59));
            $bans = [];

            foreach (['DE', 'AT'] as $country) {
                for ($ban = mt_rand(0, 3); $ban > 0; $ban--) {
                    $banStart = $start->copy()->addMinutes(mt_rand(0, 3 * 1440))->addSeconds(mt_rand(0, 59));
                    $bans[$country][] = ['start' => $banStart, 'end' => $banStart->copy()->addMinutes([60, 180, 400][mt_rand(0, 2)])];
                }
            }

            $crew = mt_rand(0, 3) === 0 ? 2 : 1;
            $stopovers = mt_rand(0, 1) === 1
                ? [$this->unloadStop(['after_sequence' => mt_rand(1, $points), 'minutes' => [5, 300, 700][mt_rand(0, 2)]])]
                : [];

            $eta = $this->sim->simulateEta($breakdown, 1, $start, $bans, $crew, 270, 540, 2700, null, null, $stopovers);
            $this->assertNoTinyDrive($eta['itinerary'], "ETA #$run");
            $this->assertSame($eta['eta']->getTimestamp(), end($eta['itinerary'])['end']->getTimestamp(), "ETA #$run: last end");

            $etd = $this->sim->simulateEtd($breakdown, $start->copy()->addMinutes(mt_rand(60, 6000)), $bans, $crew);
            $this->assertNoTinyDrive($etd['itinerary'], "ETD #$run");
            $this->assertSame($etd['etd']->getTimestamp(), $etd['itinerary'][0]['start']->getTimestamp(), "ETD #$run: first start");

            $leg = $this->sim->simulateLeg($breakdown, $start, DriverState::fresh($crew), $bans);
            $legItinerary = $leg->itinerary;
            $this->assertNoTinyDrive($legItinerary, "Leg #$run");
            $this->assertSame($leg->arrival->getTimestamp(), end($legItinerary)['end']->getTimestamp(), "Leg #$run: last end");
        }
    }

    #[Test]
    public function a_ban_that_starts_seconds_after_departure_leaves_no_empty_drive(): void
    {
        $route = $this->makeBreakdown(3, 100);
        $start = Carbon::parse('2026-07-13 06:00:00');
        $bans = ['DE' => [['start' => $start->copy()->addSeconds(2), 'end' => $start->copy()->addSeconds(2)->addHour()]]];

        $eta = $this->sim->simulateEta($route, 1, $start, $bans);
        $leg = $this->sim->simulateLeg($route, $start, DriverState::fresh(1), $bans);

        foreach (['ETA' => $eta['itinerary'], 'Leg' => $leg->itinerary] as $label => $itinerary) {
            $this->assertNoTinyDrive($itinerary, $label);
            $this->assertTrue($itinerary[0]['start']->equalTo($start), $label.': the itinerary starts at the departure');

            for ($i = 1; $i < count($itinerary); $i++) {
                $this->assertTrue($itinerary[$i - 1]['end']->equalTo($itinerary[$i]['start']), $label.': no gap before event '.$i);
            }
        }
    }

    #[Test]
    public function a_ban_that_ends_seconds_before_the_arrival_leaves_no_empty_drive_in_the_etd(): void
    {
        $route = $this->makeBreakdown(3, 100);
        $arrival = Carbon::parse('2026-07-13 18:00:00');
        $bans = ['DE' => [['start' => $arrival->copy()->subSeconds(2)->subHour(), 'end' => $arrival->copy()->subSeconds(2)]]];

        $etd = $this->sim->simulateEtd($route, $arrival, $bans);

        $this->assertNoTinyDrive($etd['itinerary'], 'ETD');
        $this->assertTrue(end($etd['itinerary'])['end']->equalTo($arrival), 'The itinerary ends at the arrival');

        for ($i = 1; $i < count($etd['itinerary']); $i++) {
            $this->assertTrue($etd['itinerary'][$i - 1]['end']->equalTo($etd['itinerary'][$i]['start']), 'No gap before event '.$i);
        }
    }

    #[Test]
    public function a_country_with_dense_points_does_not_vanish_from_the_itinerary(): void
    {
        $rows = [];
        $sequence = 0;

        foreach ([['DE', 300, 0.5], ['AT', 200, 0.04], ['IT', 300, 0.5]] as [$country, $points, $minutesPerPoint]) {
            for ($i = 0; $i < $points; $i++) {
                $rows[] = new RoutePoint($sequence, $sequence === 0 ? 0.0 : $minutesPerPoint, $country, 45.0 + $sequence * 0.001, 8.0);
                $sequence++;
            }
        }

        $eta = $this->sim->simulateEta($rows, 0, Carbon::parse('2026-07-06 06:00'), [], 1);
        $etd = $this->sim->simulateEtd($rows, Carbon::parse('2026-07-06 18:00'), [], 1);

        foreach (['ETA' => $eta['itinerary'], 'ETD' => $etd['itinerary']] as $label => $itinerary) {
            $austria = array_values(array_filter($itinerary, fn (array $event): bool => $event['type'] === 'drive' && $event['country'] === 'AT'));

            $this->assertCount(1, $austria, $label.': the drive through Austria');
            $this->assertEqualsWithDelta(8.0, $austria[0]['duration_min'], 0.2, $label.': the duration through Austria');
        }
    }
}
