<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forward simulation reports the moment the 56 h / 90 h weekly driving limits would be exceeded
 * ({@see Simulator::weeklyLimitIn()}) but never moves its ETA: the week figures only enter a pure function that
 * runs after the simulation.
 */
class SimulatorWeekLimitTest extends TestCase
{
    private const TZ = 'Europe/Bucharest';

    /**
     * ETA and event types taken from the engine without any week figures.
     *
     * @var array<string, array{eta: string, types: list<string>}>
     */
    private const GOLDEN = [
        'A' => ['eta' => '2026-07-17 03:45', 'types' => ['drive', 'break_45min', 'drive', 'daily_rest', 'drive']],
        'B' => ['eta' => '2026-07-16 14:45', 'types' => ['drive', 'break_45min', 'drive']],
        'C' => ['eta' => '2026-07-18 11:45', 'types' => ['drive', 'break_45min', 'drive']],
        'D' => ['eta' => '2026-07-20 04:45', 'types' => ['drive', 'break_45min', 'drive']],
        'E' => ['eta' => '2026-07-16 22:45', 'types' => ['unload', 'drive', 'break_45min', 'drive', 'daily_rest', 'drive']],
        'F' => ['eta' => '2026-07-18 03:15', 'types' => ['drive', 'break_45min', 'drive', 'daily_rest', 'drive', 'break_45min', 'drive', 'daily_rest', 'drive', 'break_45min', 'drive']],
        'G' => ['eta' => '2026-07-17 11:15', 'types' => ['drive', 'crew_change', 'drive', 'crew_change', 'drive', 'crew_change', 'drive', 'crew_rest', 'drive']],
    ];

    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    private function at(string $moment): Carbon
    {
        return Carbon::parse($moment, self::TZ);
    }

    /**
     * One segment of `$minutes` minutes between two points in one country.
     *
     * @return list<RoutePoint>
     */
    private function singleSegment(int $minutes): array
    {
        return [
            new RoutePoint(1, 0.0, 'DE', 50.01, 9.01),
            new RoutePoint(2, (float) $minutes, 'DE', 50.02, 9.02),
        ];
    }

    /**
     * The seven pinned runs: departure, route minutes, drivers, stopovers.
     *
     * @return array{0: string, 1: int, 2: int, 3: array<int, array<string, mixed>>}
     */
    private static function scenario(string $key): array
    {
        return match ($key) {
            'A' => ['2026-07-16 06:00', 720, 1, []],
            'B' => ['2026-07-16 06:00', 480, 1, []],
            'C' => ['2026-07-18 06:00', 300, 1, []],
            'D' => ['2026-07-19 23:00', 300, 1, []],
            'E' => ['2026-07-14 06:00', 600, 1, [['after_sequence' => 1, 'minutes' => 2700, 'type' => 'unload', 'stop_id' => 0, 'stop_sequence' => 0]]],
            'F' => ['2026-07-16 06:00', 1500, 1, []],
            'G' => ['2026-07-16 06:00', 1200, 2, []],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function runScenario(string $key, ?int $week, ?int $last): array
    {
        [$departure, $minutes, $drivers, $stopovers] = self::scenario($key);

        return $this->sim->simulateEta(
            $this->singleSegment($minutes), 1, $this->at($departure), [], $drivers,
            270, 540, 2700, null, null, $stopovers, null, null, null, $week, $last,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return list<array<string, mixed>>
     */
    private function shape(array $itinerary): array
    {
        return array_map(fn (array $event): array => [
            'type' => $event['type'],
            'start' => $event['start']->toIso8601String(),
            'end' => $event['end']->toIso8601String(),
            'duration_min' => $event['duration_min'] ?? null,
            'note' => $event['note'] ?? null,
            'country' => $event['country'] ?? null,
        ], $itinerary);
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function oldStats(array $stats): array
    {
        return array_diff_key($stats, ['weekly_limit_at' => 1, 'weekly_limit_kind' => 1]);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function figuresProvider(): array
    {
        return [
            'A' => ['A', 3000, 0],
            'B' => ['B', 1800, 3360],
            'C' => ['C', 3300, 0],
            'D' => ['D', 3200, 0],
            'E' => ['E', 3000, 0],
            'F' => ['F', 4200, 5700],
            'G' => ['G', 3000, 0],
        ];
    }

    #[DataProvider('figuresProvider')]
    public function test_week_figures_never_move_anything(string $key, int $week, int $last): void
    {
        $with = $this->runScenario($key, $week, $last);
        $without = $this->runScenario($key, null, null);

        $this->assertArrayHasKey('weekly_limit_at', $with['stats']);
        $this->assertArrayHasKey('weekly_limit_kind', $with['stats']);
        $this->assertArrayHasKey('weekly_limit_at', $without['stats']);
        $this->assertArrayHasKey('weekly_limit_kind', $without['stats']);

        $this->assertEquals($without['eta'], $with['eta']);
        $this->assertSame($this->shape($without['itinerary']), $this->shape($with['itinerary']));
        $this->assertSame($this->oldStats($without['stats']), $this->oldStats($with['stats']));

        $this->assertSame(self::GOLDEN[$key]['eta'], $with['eta']->format('Y-m-d H:i'));
        $this->assertSame(self::GOLDEN[$key]['types'], array_column($with['itinerary'], 'type'));
        $this->assertSame(self::GOLDEN[$key]['eta'], $without['eta']->format('Y-m-d H:i'));
        $this->assertSame(self::GOLDEN[$key]['types'], array_column($without['itinerary'], 'type'));
    }

    public function test_the_fixed_week_starts_on_monday_00_utc(): void
    {
        $this->assertSame(1784505600, Simulator::fixedWeekStart(Carbon::parse('2026-07-20 00:00:00', 'UTC')->getTimestamp()));
        $this->assertSame(1784505600, Simulator::fixedWeekStart(Carbon::parse('2026-07-26 23:59:59', 'UTC')->getTimestamp()));
        $this->assertSame(1783900800, Simulator::fixedWeekStart(Carbon::parse('2026-07-19 23:59:59', 'UTC')->getTimestamp()));
    }

    public function test_headroom(): void
    {
        $this->assertEqualsWithDelta(360.0, Simulator::weekDrivingHeadroom(3000, 0), 0.001);
        $this->assertEqualsWithDelta(240.0, Simulator::weekDrivingHeadroom(1800, 3360), 0.001);
        $this->assertEqualsWithDelta(0.0, Simulator::weekDrivingHeadroom(3360, 0), 0.001);
        $this->assertEqualsWithDelta(0.0, Simulator::weekDrivingHeadroom(4200, 5700), 0.001);
        $this->assertEqualsWithDelta(3360.0, Simulator::weekDrivingHeadroom(0, 0), 0.001);
        $this->assertEqualsWithDelta(0.0, Simulator::weekDrivingHeadroom(0, 5400), 0.001);
    }

    public function test_the_moment_of_56_hours(): void
    {
        $result = $this->runScenario('A', 3000, 0);

        $this->assertSame('2026-07-16 12:45', Carbon::parse($result['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('56h', $result['stats']['weekly_limit_kind']);
        $this->assertSame(720, (int) $result['stats']['total_driving_min']);
        $this->assertSame(self::GOLDEN['A']['eta'], $result['eta']->format('Y-m-d H:i'));
        $this->assertSame(self::GOLDEN['A']['types'], array_column($result['itinerary'], 'type'));
    }

    public function test_the_90_hour_limit_bites_before_the_56_hour_one(): void
    {
        $result = $this->runScenario('B', 1800, 3360);

        $this->assertSame('2026-07-16 10:00', Carbon::parse($result['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('90h', $result['stats']['weekly_limit_kind']);
    }

    public function test_saturday_before_the_week_ends(): void
    {
        $result = $this->runScenario('C', 3300, 0);

        $this->assertSame('2026-07-18 07:00', Carbon::parse($result['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('56h', $result['stats']['weekly_limit_kind']);
    }

    public function test_the_boundary_is_the_utc_one_not_the_local_one(): void
    {
        $over = $this->runScenario('D', 3200, 0);

        $this->assertSame('2026-07-20 01:40', Carbon::parse($over['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('56h', $over['stats']['weekly_limit_kind']);

        $under = $this->runScenario('D', 3000, 0);
        $this->assertNull($under['stats']['weekly_limit_at']);
        $this->assertNull($under['stats']['weekly_limit_kind']);

        $exitWith = $this->legExit(3000.0, 0.0);
        $this->assertSame(60.0, $exitWith->weekDrivenMin);
        $this->assertSame(3240.0, $exitWith->lastWeekDrivenMin);
        $this->assertSame(1784505600, $exitWith->weekStartTs);

        $exitZero = $this->legExit(0.0, 0.0);
        $this->assertSame(60.0, $exitZero->weekDrivenMin);
        $this->assertSame(240.0, $exitZero->lastWeekDrivenMin);

        $zero = $this->runScenario('D', 0, 0);
        $this->assertNull($zero['stats']['weekly_limit_at']);
    }

    private function legExit(float $week, float $last): DriverState
    {
        $leg = $this->sim->simulateLeg(
            $this->singleSegment(300),
            $this->at('2026-07-19 23:00'),
            DriverState::resuming(1, 270.0, 540.0, weekDrivenMin: $week, lastWeekDrivenMin: $last),
        );

        return $leg->exitState;
    }

    public function test_a_weekly_rest_does_not_reset_the_counter(): void
    {
        $result = $this->runScenario('E', 3000, 0);

        $this->assertSame('2026-07-16 09:45', Carbon::parse($result['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('56h', $result['stats']['weekly_limit_kind']);
    }

    public function test_a_drive_that_stops_exactly_at_the_limit_reports_nothing(): void
    {
        $result = $this->sim->simulateEta(
            $this->singleSegment(360), 1, $this->at('2026-07-16 06:00'), [], 1,
            270, 540, 2700, null, null, [], null, null, null, 3000, 0,
        );

        $this->assertNull($result['stats']['weekly_limit_at']);
        $this->assertNull($result['stats']['weekly_limit_kind']);
    }

    public function test_figures_already_over_the_limit_report_the_start_without_looping(): void
    {
        $result = $this->runScenario('F', 4200, 5700);

        $this->assertSame('2026-07-16 06:00', Carbon::parse($result['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('90h', $result['stats']['weekly_limit_kind']);
        $this->assertSame(self::GOLDEN['F']['types'], array_column($result['itinerary'], 'type'));

        $zero = $this->runScenario('F', 0, 0);
        $this->assertNull($zero['stats']['weekly_limit_at']);
        $this->assertNull($zero['stats']['weekly_limit_kind']);
    }

    public function test_a_crew_stops_when_either_driver_gets_there(): void
    {
        $result = $this->runScenario('G', 3000, 0);

        $this->assertSame('2026-07-16 18:10', Carbon::parse($result['stats']['weekly_limit_at'])->format('Y-m-d H:i'));
        $this->assertSame('56h', $result['stats']['weekly_limit_kind']);
    }

    public function test_negative_or_null_figures_are_zero(): void
    {
        $zero = $this->runScenario('A', 0, 0);
        $negative = $this->runScenario('A', -5, -5);
        $null = $this->runScenario('A', null, null);

        $this->assertNull($zero['stats']['weekly_limit_at']);
        $this->assertSame($zero['stats']['weekly_limit_at'], $negative['stats']['weekly_limit_at']);
        $this->assertSame($zero['stats']['weekly_limit_at'], $null['stats']['weekly_limit_at']);
        $this->assertSame($zero['stats']['weekly_limit_kind'], $negative['stats']['weekly_limit_kind']);
        $this->assertSame($zero['stats']['weekly_limit_kind'], $null['stats']['weekly_limit_kind']);

        $overNegative = $this->sim->simulateEta(
            $this->singleSegment(4000), 1, $this->at('2026-07-13 06:00'), [], 1,
            270, 540, 2700, null, null, [], null, null, null, -5, 3000,
        );
        $overZero = $this->sim->simulateEta(
            $this->singleSegment(4000), 1, $this->at('2026-07-13 06:00'), [], 1,
            270, 540, 2700, null, null, [], null, null, null, 0, 3000,
        );
        $this->assertSame($overZero['stats']['weekly_limit_at'], $overNegative['stats']['weekly_limit_at']);
        $this->assertNotNull($overZero['stats']['weekly_limit_at']);
    }

    /**
     * A hand-written `drive` event.
     *
     * @return array<string, mixed>
     */
    private function drive(string $start, string $end): array
    {
        return [
            'type' => 'drive',
            'start' => Carbon::parse($start, 'UTC'),
            'end' => Carbon::parse($end, 'UTC'),
        ];
    }

    public function test_the_90_hour_limit_after_a_roll(): void
    {
        $weekStart = Simulator::fixedWeekStart(Carbon::parse('2026-07-19 23:00', 'UTC')->getTimestamp());
        $monday = Carbon::parse('2026-07-20 00:00', 'UTC');
        $itinerary = [
            $this->drive('2026-07-19 23:00', '2026-07-20 00:00'),
            [
                'type' => 'drive',
                'start' => $monday->copy(),
                'end' => $monday->copy()->addMinutes(2100),
            ],
        ];

        $result = Simulator::weeklyLimitIn($itinerary, 1, 3300.0, 0.0, $weekStart);

        $this->assertSame('90h', $result['kind']);
        $this->assertSame(
            Carbon::parse('2026-07-20 00:00', 'UTC')->addMinutes(2040)->getTimestamp(),
            $result['at']->getTimestamp()
        );
        $this->assertEqualsWithDelta(2100.0, $result['week_driven_min'], 0.001);
        $this->assertEqualsWithDelta(3360.0, $result['last_week_driven_min'], 0.001);
        $this->assertSame(1784505600, $result['week_start_ts']);
    }

    public function test_no_drive_gives_null(): void
    {
        $itinerary = [
            ['type' => 'daily_rest', 'start' => Carbon::parse('2026-07-16 06:00', 'UTC'), 'end' => Carbon::parse('2026-07-16 17:00', 'UTC')],
        ];

        $result = Simulator::weeklyLimitIn($itinerary, 1, 3360.0, 0.0, 1783900800);

        $this->assertNull($result['at']);
        $this->assertNull($result['kind']);
    }

    public function test_an_empty_list_carries_the_figures(): void
    {
        $result = Simulator::weeklyLimitIn([], 1, 1234.5, 678.0, 1783900800);

        $this->assertNull($result['at']);
        $this->assertNull($result['kind']);
        $this->assertSame(1234.5, $result['week_driven_min']);
        $this->assertSame(678.0, $result['last_week_driven_min']);
        $this->assertSame(1783900800, $result['week_start_ts']);
    }
}
