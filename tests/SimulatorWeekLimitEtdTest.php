<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The ETD reports the 56 h / 90 h moment too ({@see Simulator::weeklyLimitIn()}), on the final chronological
 * itinerary with the counters starting at 0, without changing its ETD.
 */
class SimulatorWeekLimitEtdTest extends TestCase
{
    private const TZ = 'Europe/Bucharest';

    /**
     * ETD, event types and the old stats (the keys added since are not in them), taken from the untouched engine.
     *
     * @var array<string, array{etd: string, types: string, stats: array<string, mixed>}>
     */
    private const GOLDEN = [
        'long' => [
            'etd' => '2026-07-19 21:15',
            'types' => 'drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive',
            'stats' => ['total_driving_min' => 4800.0, 'break_count' => 17, 'ban_wait_count' => 0, 'daily_rest_count' => 8, 'total_rest_min' => 5325, 'driver_count' => 1, 'final_block_remaining_min' => 60.0, 'final_daily_remaining_min' => 60.0],
        ],
        'short' => [
            'etd' => '2026-07-15 22:15',
            'types' => 'drive,daily_rest,drive,break_45min,drive',
            'stats' => ['total_driving_min' => 600.0, 'break_count' => 2, 'ban_wait_count' => 0, 'daily_rest_count' => 1, 'total_rest_min' => 585, 'driver_count' => 1, 'final_block_remaining_min' => 210.0, 'final_daily_remaining_min' => 480.0],
        ],
        'boundary' => [
            'etd' => '2026-07-15 01:50',
            'types' => 'drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive',
            'stats' => ['total_driving_min' => 3400.0, 'break_count' => 12, 'ban_wait_count' => 0, 'daily_rest_count' => 6, 'total_rest_min' => 3870, 'driver_count' => 1, 'final_block_remaining_min' => 110.0, 'final_daily_remaining_min' => 380.0],
        ],
        'boundary_late' => [
            'etd' => '2026-07-15 03:50',
            'types' => 'drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive,daily_rest,drive,break_45min,drive',
            'stats' => ['total_driving_min' => 3400.0, 'break_count' => 12, 'ban_wait_count' => 0, 'daily_rest_count' => 6, 'total_rest_min' => 3870, 'driver_count' => 1, 'final_block_remaining_min' => 110.0, 'final_daily_remaining_min' => 380.0],
        ],
    ];

    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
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
     * @return array<string, mixed>
     */
    private function etd(int $minutes, string $arrival): array
    {
        return $this->sim->simulateEtd($this->singleSegment($minutes), Carbon::parse($arrival, self::TZ), []);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function routesProvider(): array
    {
        return [
            'long' => ['long', 4800, '2026-07-26 22:00'],
            'short' => ['short', 600, '2026-07-16 18:00'],
            'boundary' => ['boundary', 3400, '2026-07-20 03:00'],
            'boundary late' => ['boundary_late', 3400, '2026-07-20 05:00'],
        ];
    }

    #[DataProvider('routesProvider')]
    public function test_the_etd_does_not_change(string $key, int $minutes, string $arrival): void
    {
        $result = $this->etd($minutes, $arrival);

        $this->assertSame(self::GOLDEN[$key]['etd'], $result['etd']->format('Y-m-d H:i'));
        $this->assertSame(self::GOLDEN[$key]['types'], implode(',', array_column($result['itinerary'], 'type')));
        $this->assertSame(
            self::GOLDEN[$key]['stats'],
            array_intersect_key($result['stats'], self::GOLDEN[$key]['stats'])
        );
        $this->assertSame(0, $result['stats']['crew_change_count']);
        $this->assertSame(0, $result['stats']['weekly_rest_count']);
        $this->assertArrayHasKey('weekly_limit_at', $result['stats']);
        $this->assertArrayHasKey('weekly_limit_kind', $result['stats']);
    }

    public function test_the_etd_reports_56_hours(): void
    {
        $result = $this->etd(4800, '2026-07-26 22:00');

        $this->assertSame('56h', $result['stats']['weekly_limit_kind']);

        $at = Carbon::parse($result['stats']['weekly_limit_at']);
        $first = $result['itinerary'][0]['start'];
        $expected = Simulator::weeklyLimitIn(
            $result['itinerary'], 1, 0.0, 0.0, Simulator::fixedWeekStart($first->getTimestamp())
        );
        $this->assertSame($expected['at']->getTimestamp(), $at->getTimestamp());

        $weekStart = Simulator::fixedWeekStart($at->getTimestamp());
        $driven = 0.0;
        $inItinerary = false;
        foreach ($result['itinerary'] as $event) {
            if ($event['type'] !== 'drive') {
                continue;
            }

            $from = max($event['start']->getTimestamp(), $weekStart);
            $to = min($event['end']->getTimestamp(), $at->getTimestamp());
            if ($to > $from) {
                $driven += ($to - $from) / 60;
            }
            if ($event['start']->getTimestamp() <= $at->getTimestamp() && $at->getTimestamp() <= $event['end']->getTimestamp()) {
                $inItinerary = true;
            }
        }

        $this->assertTrue($inItinerary, 'the moment falls inside a drive of the itinerary');
        $this->assertEqualsWithDelta(3360.0, $driven, 0.5);
    }

    public function test_an_etd_under_the_limit_gives_null(): void
    {
        $result = $this->etd(600, '2026-07-16 18:00');

        $this->assertNull($result['stats']['weekly_limit_at']);
        $this->assertNull($result['stats']['weekly_limit_kind']);
    }

    public function test_the_etd_boundary_is_the_utc_one(): void
    {
        $over = $this->etd(3400, '2026-07-20 03:00');

        $this->assertSame('56h', $over['stats']['weekly_limit_kind']);
        $drives = array_values(array_filter($over['itinerary'], fn (array $event): bool => $event['type'] === 'drive'));
        $lastDrive = $drives[array_key_last($drives)];
        $this->assertGreaterThan(40, $lastDrive['duration_min']);
        $this->assertEqualsWithDelta(
            $lastDrive['end']->getTimestamp() - 40 * 60,
            Carbon::parse($over['stats']['weekly_limit_at'])->getTimestamp(),
            1
        );

        $under = $this->etd(3400, '2026-07-20 05:00');

        $this->assertNull($under['stats']['weekly_limit_at']);
        $this->assertNull($under['stats']['weekly_limit_kind']);
    }

    public function test_an_empty_route_has_the_keys(): void
    {
        $result = $this->sim->simulateEtd([], Carbon::parse('2026-07-16 18:00', self::TZ), []);

        $this->assertArrayHasKey('weekly_limit_at', $result['stats']);
        $this->assertNull($result['stats']['weekly_limit_at']);
        $this->assertNull($result['stats']['weekly_limit_kind']);
    }
}
