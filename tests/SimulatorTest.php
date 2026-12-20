<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SimulatorTest extends TestCase
{
    private Simulator $simulator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simulator = new Simulator();
    }

    /**
     * Build a synthetic route of N points with evenly distributed driving time across countries.
     *
     * @param  int  $totalPoints  Number of points
     * @param  float  $totalMin  Total driving time
     * @param  array<int, array{country: string, points: int}>  $countrySplits
     * @return list<RoutePoint>
     */
    private function makeBreakdown(
        int $totalPoints = 100,
        float $totalMin = 300.0,
        array $countrySplits = [['country' => 'RO', 'points' => 100]],
    ): array {
        $countryPointMap = [];
        $pointIdx = 0;
        foreach ($countrySplits as $split) {
            for ($j = 0; $j < $split['points']; $j++) {
                $countryPointMap[$pointIdx] = $split['country'];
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

    // ─── ETA: basic forward simulation ────────────────────────────

    #[Test]
    public function it_computes_eta_without_bans(): void
    {
        $breakdown = $this->makeBreakdown(50, 180, [['country' => 'RO', 'points' => 50]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($breakdown, 1, $now, [], 1);

        $expectedEta = $now->copy()->addMinutes(180);
        $diffMin = abs($result['eta']->diffInMinutes($expectedEta));

        $this->assertLessThan(10, $diffMin, 'ETA should be within 10 minutes of expected');
        $this->assertNotEmpty($result['itinerary'], 'Itinerary should not be empty');
        $this->assertGreaterThan(0, $result['stats']['total_driving_min']);
    }

    #[Test]
    public function it_starts_from_mid_route(): void
    {
        $breakdown = $this->makeBreakdown(50, 200, [['country' => 'RO', 'points' => 50]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($breakdown, 25, $now, [], 1);

        $expectedEta = $now->copy()->addMinutes(100);
        $diffMin = abs($result['eta']->diffInMinutes($expectedEta));

        $this->assertLessThan(10, $diffMin, 'ETA from midpoint should be ~100 min');
    }

    // ─── ETA: with country bans ───────────────────────────────────

    #[Test]
    public function it_waits_out_a_driving_ban(): void
    {
        $breakdown = $this->makeBreakdown(50, 200, [['country' => 'RO', 'points' => 25], ['country' => 'HU', 'points' => 25]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $banStart = $now->copy()->addMinutes(90);
        $banEnd = $banStart->copy()->addHours(2);

        $bansByCountry = [
            'HU' => [
                ['start' => $banStart, 'end' => $banEnd],
            ],
        ];

        $result = $this->simulator->simulateEta($breakdown, 1, $now, $bansByCountry, 1);

        $banEvents = array_filter($result['itinerary'], fn ($e) => $e['type'] === 'ban_wait');
        $this->assertNotEmpty($banEvents, 'Should contain ban_wait events');

        $pureEta = $now->copy()->addMinutes(200);
        $this->assertTrue(
            $result['eta']->greaterThan($pureEta),
            'ETA with bans should be later than pure driving time (got '.$result['eta']->diffInMinutes($pureEta).' min later)',
        );
    }

    #[Test]
    public function it_converts_long_ban_to_smart_daily_rest(): void
    {
        $breakdown = $this->makeBreakdown(50, 200, [['country' => 'RO', 'points' => 25], ['country' => 'HU', 'points' => 25]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $banStart = $now->copy()->addMinutes(80);
        $banEnd = $banStart->copy()->addHours(10);

        $bansByCountry = [
            'HU' => [
                ['start' => $banStart, 'end' => $banEnd],
            ],
        ];

        $result = $this->simulator->simulateEta($breakdown, 1, $now, $bansByCountry, 1);

        $smartRest = array_filter($result['itinerary'], fn ($e) => $e['type'] === 'smart_daily_rest');
        $this->assertNotEmpty($smartRest, 'Long ban should trigger smart daily rest. Itinerary: '.json_encode(array_column($result['itinerary'], 'type')));
    }

    // ─── ETD: backward simulation ─────────────────────────────────

    #[Test]
    public function it_computes_etd_without_bans(): void
    {
        $breakdown = $this->makeBreakdown(50, 180, [['country' => 'RO', 'points' => 50]]);
        $arrival = Carbon::parse('2026-07-09 08:00:00');

        $result = $this->simulator->simulateEtd($breakdown, $arrival, [], 1);

        $expectedEtd = $arrival->copy()->subMinutes(180);
        $diffMin = abs($result['etd']->diffInMinutes($expectedEtd));

        $this->assertLessThan(10, $diffMin, 'ETD should be ~180 min before arrival');
        $this->assertNotEmpty($result['itinerary'], 'Itinerary should not be empty');
    }

    #[Test]
    public function it_computes_etd_with_bans(): void
    {
        $breakdown = $this->makeBreakdown(50, 200, [['country' => 'RO', 'points' => 25], ['country' => 'HU', 'points' => 25]]);
        $arrival = Carbon::parse('2026-07-09 08:00:00');

        $banEnd = $arrival->copy()->subMinutes(50);
        $banStart = $banEnd->copy()->subHours(3);

        $bansByCountry = [
            'HU' => [
                ['start' => $banStart, 'end' => $banEnd],
            ],
        ];

        $result = $this->simulator->simulateEtd($breakdown, $arrival, $bansByCountry, 1);

        $pureEtd = $arrival->copy()->subMinutes(200);
        $this->assertTrue(
            $result['etd']->lessThanOrEqualTo($pureEtd),
            'ETD with bans should be earlier than pure driving time. Pure ETD: '.$pureEtd->format('H:i').', actual: '.$result['etd']->format('H:i'),
        );
    }

    // ─── Tachograph rules ─────────────────────────────────────────

    #[Test]
    public function it_inserts_breaks_after_driving_block(): void
    {
        $breakdown = $this->makeBreakdown(200, 400, [['country' => 'RO', 'points' => 200]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($breakdown, 1, $now, [], 1);

        $breaks = array_filter($result['itinerary'], fn ($e) => $e['type'] === 'break_45min');
        $this->assertNotEmpty($breaks, 'Should have 45-min breaks for routes > 4.5h. Itinerary types: '.implode(', ', array_column($result['itinerary'], 'type')));
    }

    #[Test]
    public function it_inserts_daily_rest_for_long_routes(): void
    {
        $breakdown = $this->makeBreakdown(400, 1500, [['country' => 'RO', 'points' => 400]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($breakdown, 1, $now, [], 1);

        $rests = array_filter($result['itinerary'], fn ($e) => in_array($e['type'], ['daily_rest', 'smart_daily_rest']));
        $this->assertNotEmpty(
            $rests,
            'Should have daily rest for routes > 9h. '.
            'Driven: '.round($result['stats']['total_driving_min']).' min. '.
            'Itinerary types: '.implode(', ', array_unique(array_column($result['itinerary'], 'type')))
        );
    }

    // ─── Crew mode ────────────────────────────────────────────────

    #[Test]
    public function it_handles_crew_mode(): void
    {
        $breakdown = $this->makeBreakdown(200, 600, [['country' => 'RO', 'points' => 200]]);
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($breakdown, 1, $now, [], 2);

        $this->assertEquals(2, $result['stats']['driver_count']);
    }

    // ─── Edge cases ───────────────────────────────────────────────

    #[Test]
    public function it_handles_empty_breakdown(): void
    {
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta([], 0, $now, [], 1);

        $this->assertEquals($now->timestamp, $result['eta']->timestamp);
        $this->assertEmpty($result['itinerary']);
        $this->assertEquals(0, $result['stats']['total_driving_min']);
    }

    #[Test]
    public function it_handles_single_point_breakdown(): void
    {
        $breakdown = [new RoutePoint(1, 0.0, 'RO', 46.0, 21.0)];
        $now = Carbon::parse('2026-07-08 08:00:00');

        $result = $this->simulator->simulateEta($breakdown, 1, $now, [], 1);

        $this->assertEquals($now->timestamp, $result['eta']->timestamp);
    }

    /**
     * A driver parked at the customer since Saturday afternoon, weekly deadline on Sunday 04:34.
     * The simulation used to start the 45 h at the deadline and put the arrival on Tuesday 01:34.
     * The rest was already running: it is counted from when it began.
     */
    #[Test]
    public function a_weekly_rest_already_running_counts_from_when_it_began(): void
    {
        $now = Carbon::parse('2026-10-11 11:00:00', 'Europe/Bucharest');
        $workWeekStart = Carbon::parse('2026-10-05 04:34:17', 'Europe/Bucharest');
        $restingSince = Carbon::parse('2026-10-10 14:52:00', 'Europe/Bucharest');
        $breakdown = $this->makeBreakdown(10, 10.0);

        $without = $this->simulator->simulateEta($breakdown, 1, $now, [], 1, 270, 540, 2700, $workWeekStart);
        $with = $this->simulator->simulateEta($breakdown, 1, $now, [], 1, 270, 540, 2700, $workWeekStart, $restingSince);

        // From the deadline: Sunday 04:34 + 45 h = Tuesday 01:34, then the drive.
        $this->assertSame('2026-10-13 01:44', $without['eta']->format('Y-m-d H:i'));
        // From when he parked: Saturday 14:52 + 45 h = Monday 11:52, then the drive.
        $this->assertSame('2026-10-12 12:01', $with['eta']->format('Y-m-d H:i'));
        $this->assertSame('weekly_rest', $with['itinerary'][0]['type']);
    }

    /** A night rest far from the deadline stays a night rest. */
    #[Test]
    public function a_night_rest_far_from_the_deadline_is_not_made_weekly(): void
    {
        $now = Carbon::parse('2026-10-07 06:00:00', 'Europe/Bucharest');
        $workWeekStart = Carbon::parse('2026-10-05 04:34:17', 'Europe/Bucharest');
        $restingSince = Carbon::parse('2026-10-06 21:00:00', 'Europe/Bucharest');
        $breakdown = $this->makeBreakdown(10, 10.0);

        $result = $this->simulator->simulateEta($breakdown, 1, $now, [], 1, 270, 540, 2700, $workWeekStart, $restingSince);

        $this->assertSame(0, $result['stats']['weekly_rest_count']);
        $this->assertSame('2026-10-07 06:09', $result['eta']->format('Y-m-d H:i'));
    }

    /** The ETD itinerary has the same merged drives as the ETA one on the same route, and the departure does not move. */
    #[Test]
    public function etd_merges_consecutive_drives_like_eta(): void
    {
        $breakdown = $this->makeBreakdown(100, 297.0, [['country' => 'DE', 'points' => 100]]);
        $arrival = Carbon::parse('2026-07-13 18:00:00');

        $etd = $this->simulator->simulateEtd($breakdown, $arrival, [], 1);
        $eta = $this->simulator->simulateEta($breakdown, 1, $arrival->copy()->subHours(10), [], 1);

        $countDrives = fn (array $itinerary): int => count(array_filter($itinerary, fn (array $e): bool => $e['type'] === 'drive'));

        $this->assertSame(2, $countDrives($eta['itinerary']));
        $this->assertSame($countDrives($eta['itinerary']), $countDrives($etd['itinerary']));
        $this->assertSame('2026-07-13 12:18:00', $etd['etd']->format('Y-m-d H:i:s'));

        for ($i = 1; $i < count($etd['itinerary']); $i++) {
            $this->assertTrue(
                $etd['itinerary'][$i - 1]['end']->equalTo($etd['itinerary'][$i]['start']),
                'The ETD itinerary must be in chronological order, without gaps'
            );
        }
    }

    /** Driving in two countries is not merged across the border, in the ETD either. */
    #[Test]
    public function etd_does_not_merge_drives_across_a_border(): void
    {
        $breakdown = $this->makeBreakdown(60, 120.0, [
            ['country' => 'RO', 'points' => 30],
            ['country' => 'HU', 'points' => 30],
        ]);

        $result = $this->simulator->simulateEtd($breakdown, Carbon::parse('2026-07-13 18:00:00'), [], 1);
        $drives = array_values(array_filter($result['itinerary'], fn (array $e): bool => $e['type'] === 'drive'));
        $countries = array_column($drives, 'country');

        $this->assertContains('RO', $countries);
        $this->assertContains('HU', $countries);
        $this->assertCount(2, $drives);
        $this->assertSame(['RO', 'HU'], $countries);
    }
}
