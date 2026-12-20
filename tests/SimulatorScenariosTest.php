<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * EU 561/2006 compliance scenarios for the simulation engine.
 *
 * Tests the core engine enforcing driving blocks, breaks, daily/weekly rests, crew mode,
 * stopovers and country driving bans. Each test builds a synthetic route; the simulator is
 * a pure function, so nothing else is needed.
 */
class SimulatorScenariosTest extends TestCase
{
    private Simulator $sim;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new Simulator();
    }

    // ─── Helpers ───────────────────────────────────────────────────────

    /**
     * Build a flat route of $totalKm at $avgSpeedKmh, split across countries.
     *
     * Each point is a 1 km segment.
     *
     * @param  array<string, int>  $countrySlots  country code => km
     * @return list<RoutePoint>
     */
    private function makeBreakdown(
        int $totalKm = 1000,
        float $avgSpeedKmh = 80.0,
        array $countrySlots = ['RO' => 300, 'HU' => 300, 'AT' => 200, 'DE' => 200],
    ): array {
        $points = [];
        $seq = 0;
        $lat = 46.0;
        $lng = 21.0;

        $deltaKm = 1.0;
        $deltaMin = ($deltaKm / $avgSpeedKmh) * 60.0;

        $queue = [];
        foreach ($countrySlots as $code => $km) {
            $queue[] = ['code' => $code, 'km' => (float) $km];
        }
        $slotIdx = 0;
        $slotRemaining = $queue[0]['km'];
        $cc = $queue[0]['code'];

        for ($km = 0; $km < $totalKm; $km++) {
            if ($slotRemaining <= 0 && $slotIdx + 1 < count($queue)) {
                $slotIdx++;
                $cc = $queue[$slotIdx]['code'];
                $slotRemaining = $queue[$slotIdx]['km'];
            }
            $slotRemaining -= $deltaKm;
            $lat += 0.008;
            $lng += 0.01;

            $points[] = new RoutePoint($seq++, $deltaMin, $cc, $lat, $lng);
        }

        return $points;
    }

    /**
     * @param  list<RoutePoint>  $points
     * @param  array<string, list<array<string, mixed>>>  $bans
     * @return array<string, mixed>
     */
    private function simulate(
        array $points,
        ?Carbon $now = null,
        int $driverCount = 1,
        int $initialBlockMin = 270,
        int $initialDailyMin = 540,
        array $bans = [],
    ): array {
        return $this->sim->simulateEta(
            points: $points,
            startSequence: 0,
            now: $now ?? Carbon::parse('2026-07-13 08:00:00'), // Monday
            bansByCountry: $bans,
            driverCount: $driverCount,
            initialBlockMinutes: $initialBlockMin,
            initialDailyMinutes: $initialDailyMin,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function journeyMin(array $result, Carbon $start): float
    {
        return (float) $start->diffInMinutes($result['eta']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return array<string, mixed>|null
     */
    private function firstOfType(array $itinerary, string $type): ?array
    {
        foreach ($itinerary as $event) {
            if ($event['type'] === $type) {
                return $event;
            }
        }

        return null;
    }

    // ─── 1. Driving block limit (4.5h / 270 min) ──────────────────────

    #[Test]
    public function block_limit_is_enforced(): void
    {
        $bd = $this->makeBreakdown(totalKm: 400, avgSpeedKmh: 80.0);
        $result = $this->simulate($bd);

        foreach ($result['itinerary'] as $e) {
            if ($e['type'] === 'drive') {
                $this->assertLessThanOrEqual(270, $e['duration_min'],
                    'No single drive should exceed 270 min');
            }
        }

        $this->assertEquals(300.0, $result['stats']['total_driving_min']);
    }

    #[Test]
    public function short_trip_has_no_breaks(): void
    {
        $bd = $this->makeBreakdown(totalKm: 200, avgSpeedKmh: 80.0); // 150 min
        $result = $this->simulate($bd);

        $this->assertEquals(0, $result['stats']['break_count'], 'Short trip under 270 min needs no breaks');
    }

    #[Test]
    public function long_trip_has_breaks(): void
    {
        $bd = $this->makeBreakdown(totalKm: 800, avgSpeedKmh: 80.0); // 600 min
        $result = $this->simulate($bd);

        $this->assertGreaterThan(0, $result['stats']['break_count'], '600 min trip must have breaks');
    }

    // ─── 2. Daily driving limits ───────────────────────────────────────

    #[Test]
    public function exceeding_the_daily_driving_limit_triggers_a_daily_rest(): void
    {
        $bd = $this->makeBreakdown(totalKm: 1500, avgSpeedKmh: 80.0); // 1125 min
        $result = $this->simulate($bd);

        $this->assertGreaterThan(0, $result['stats']['daily_rest_count'],
            'Exceeding 540 min daily driving must trigger daily rest');
    }

    #[Test]
    public function a_trip_under_the_daily_limit_needs_no_rest(): void
    {
        $bd = $this->makeBreakdown(totalKm: 500, avgSpeedKmh: 80.0); // 375 min
        $result = $this->simulate($bd);

        $this->assertEquals(0, $result['stats']['daily_rest_count'],
            '375 min driving should fit in one day');
    }

    // ─── 3. Extended daily (600 min) ───────────────────────────────────

    #[Test]
    public function the_day_stays_nine_hours_even_when_600_are_asked_for(): void
    {
        $bd = $this->makeBreakdown(totalKm: 800, avgSpeedKmh: 80.0); // 600 min of driving
        $result = $this->simulate($bd, initialDailyMin: 600);

        $this->assertSame(1, $result['stats']['daily_rest_count'], 'A 10 h day is not asked of the engine: the daily rest comes after 540 min');

        $driven = 0.0;
        foreach ($result['itinerary'] as $entry) {
            if ($entry['type'] === 'daily_rest') {
                break;
            }
            if ($entry['type'] === 'drive') {
                $driven += $entry['duration_min'];
            }
        }
        $this->assertEqualsWithDelta(540.0, $driven, 0.5, 'The daily rest comes after 540 min of driving, not 600');
    }

    // ─── 4. Weekly rest ────────────────────────────────────────────────

    #[Test]
    public function a_very_long_trip_triggers_a_weekly_rest(): void
    {
        $bd = $this->makeBreakdown(totalKm: 8000, avgSpeedKmh: 80.0); // about 100h
        $result = $this->simulate($bd, Carbon::parse('2026-07-13 06:00:00'));

        $this->assertGreaterThan(0, $result['stats']['weekly_rest_count'],
            '100h trip must include weekly rest');
    }

    // ─── 5. Break insertion ────────────────────────────────────────────

    #[Test]
    public function multiple_breaks_are_inserted(): void
    {
        $bd = $this->makeBreakdown(totalKm: 1000, avgSpeedKmh: 80.0); // 750 min
        $result = $this->simulate($bd);

        $this->assertGreaterThanOrEqual(2, $result['stats']['break_count']);
    }

    #[Test]
    public function break_types_appear_in_the_itinerary(): void
    {
        $bd = $this->makeBreakdown(totalKm: 500, avgSpeedKmh: 80.0); // 375 min
        $result = $this->simulate($bd);

        $types = array_column($result['itinerary'], 'type');
        $this->assertContains('break_45min', $types, 'Itinerary should contain break_45min entries');
    }

    // ─── 6. Crew 2-driver mode ─────────────────────────────────────────

    #[Test]
    public function crew_mode_handles_a_long_drive(): void
    {
        $bd = $this->makeBreakdown(totalKm: 1440, avgSpeedKmh: 80.0); // 1080 min = 18h
        $result = $this->simulate($bd, driverCount: 2);

        $this->assertEquals(2, $result['stats']['driver_count']);
        $journey = $this->journeyMin($result, Carbon::parse('2026-07-13 08:00:00'));
        $this->assertLessThan(30 * 60, $journey, 'Crew of 2: 18h driving within 30h window');
    }

    // ─── 7. Stats structure ────────────────────────────────────────────

    #[Test]
    public function stats_keys_match_simulator_output(): void
    {
        $bd = $this->makeBreakdown(totalKm: 300, avgSpeedKmh: 80.0);
        $result = $this->simulate($bd);

        $stats = $result['stats'];
        $expected = ['total_driving_min', 'break_count', 'daily_rest_count',
            'weekly_rest_count', 'total_rest_min', 'driver_count',
            'ban_wait_count', 'final_block_remaining_min', 'final_daily_remaining_min'];

        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, $stats, "Stats must contain '{$key}'");
        }
    }

    #[Test]
    public function itinerary_entries_have_the_required_keys(): void
    {
        $bd = $this->makeBreakdown(totalKm: 300, avgSpeedKmh: 80.0);
        $result = $this->simulate($bd);

        foreach ($result['itinerary'] as $e) {
            $this->assertArrayHasKey('type', $e);
            $this->assertArrayHasKey('duration_min', $e);
            if ($e['type'] === 'drive') {
                $this->assertArrayHasKey('country', $e);
                $this->assertArrayHasKey('coords', $e);
            }
        }
    }

    #[Test]
    public function the_45_minute_break_has_its_duration_in_the_itinerary(): void
    {
        $bd = $this->makeBreakdown(totalKm: 500, avgSpeedKmh: 80.0); // 375 min: over 270, so it has a break
        $result = $this->simulate($bd);

        $breaks = array_values(array_filter($result['itinerary'], fn (array $e): bool => $e['type'] === 'break_45min'));

        $this->assertNotEmpty($breaks, 'A route of over 270 min of driving has a break');
        foreach ($breaks as $break) {
            $this->assertSame(45, $break['duration_min']);
        }
    }

    // ─── 8. Edge cases ─────────────────────────────────────────────────

    #[Test]
    public function a_zero_distance_route_is_handled(): void
    {
        $bd = $this->makeBreakdown(totalKm: 0);
        $result = $this->simulate($bd);

        $this->assertNotNull($result['eta']);
        $this->assertEquals(0.0, $result['stats']['total_driving_min']);
    }

    #[Test]
    public function a_single_country_trip_is_drive_only(): void
    {
        $bd = $this->makeBreakdown(totalKm: 100, avgSpeedKmh: 80.0, countrySlots: ['RO' => 100]);
        $result = $this->simulate($bd);

        $types = array_unique(array_column($result['itinerary'], 'type'));
        $this->assertEquals(['drive'], $types, 'Short single-country trip = drive only');
    }

    #[Test]
    public function multiple_countries_appear_in_the_itinerary(): void
    {
        $bd = $this->makeBreakdown(totalKm: 400, avgSpeedKmh: 80.0,
            countrySlots: ['RO' => 100, 'HU' => 100, 'AT' => 100, 'DE' => 100]);

        $result = $this->simulate($bd);

        $countries = [];
        foreach ($result['itinerary'] as $e) {
            if ($e['type'] === 'drive' && isset($e['country'])) {
                if (! $countries || end($countries) !== $e['country']) {
                    $countries[] = $e['country'];
                }
            }
        }
        $this->assertGreaterThanOrEqual(2, count($countries),
            'Multi-country route should cross at least 2 countries');
    }

    #[Test]
    public function an_overnight_departure_crosses_midnight(): void
    {
        $bd = $this->makeBreakdown(totalKm: 600, avgSpeedKmh: 80.0); // 450 min
        $late = Carbon::parse('2026-07-13 22:00:00');
        $result = $this->simulate($bd, $late);

        $this->assertTrue($result['eta']->isAfter($late->copy()->addHours(7)),
            'Overnight departure should finish next day');
    }

    // ─── 9. Initial state variations ──────────────────────────────────

    #[Test]
    public function a_partial_block_triggers_an_earlier_break(): void
    {
        $bd = $this->makeBreakdown(totalKm: 300, avgSpeedKmh: 80.0); // 225 min
        $result = $this->simulate($bd, initialBlockMin: 60);

        $this->assertGreaterThan(0, $result['stats']['break_count'],
            '60 min remaining → break needed');
    }

    #[Test]
    public function a_partial_daily_allowance_triggers_a_rest(): void
    {
        $bd = $this->makeBreakdown(totalKm: 500, avgSpeedKmh: 80.0); // 375 min
        $result = $this->simulate($bd, initialDailyMin: 120);

        $this->assertGreaterThan(0, $result['stats']['daily_rest_count'],
            'Exceeding daily remaining → rest required');
    }

    #[Test]
    public function rest_adds_to_the_journey_time(): void
    {
        $bd = $this->makeBreakdown(totalKm: 1500, avgSpeedKmh: 80.0); // 1125 min
        $result = $this->simulate($bd);

        $this->assertGreaterThan(0, $result['stats']['total_rest_min'],
            'Long trip must include rest periods');
        $journey = $this->journeyMin($result, Carbon::parse('2026-07-13 08:00:00'));
        $expectedMin = $result['stats']['total_driving_min'] + $result['stats']['total_rest_min'];
        $this->assertGreaterThanOrEqual($expectedMin, $journey,
            'Journey time must be ≥ driving + rest');
    }

    // ─── Stopovers: handling at the ramp ──────────────────────────────

    /**
     * A stopover after the point with the given sequence.
     *
     * @return array{after_sequence: int, minutes: int, type: string, stop_id: int, stop_sequence: int}
     */
    private function stopover(int $afterSequence, int $minutes, int $stopId = 7, int $stopSequence = 2, string $type = 'unload'): array
    {
        return ['after_sequence' => $afterSequence, 'minutes' => $minutes, 'type' => $type, 'stop_id' => $stopId, 'stop_sequence' => $stopSequence];
    }

    /**
     * @param  list<RoutePoint>  $points
     * @param  array<int, array<string, mixed>>  $stopovers
     * @return array<string, mixed>
     */
    private function simulateWith(array $points, array $stopovers, int $startSequence = 0, ?Carbon $now = null, ?Carbon $workWeekStart = null): array
    {
        return $this->sim->simulateEta(
            points: $points,
            startSequence: $startSequence,
            now: $now ?? Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            workWeekStart: $workWeekStart,
            stopovers: $stopovers,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array<string, mixed>>
     */
    private function ramps(array $result): array
    {
        return array_values(array_filter($result['itinerary'], fn (array $e): bool => in_array($e['type'], ['load', 'unload'], true)));
    }

    #[Test]
    public function a_stopover_delays_the_eta_by_its_minutes_and_keeps_driving_counters(): void
    {
        // 60 km/h on 1 km points: one minute per point, so 50 minutes are driven after point 49.
        $bd = $this->makeBreakdown(totalKm: 100, avgSpeedKmh: 60.0, countrySlots: ['RO' => 100]);

        $without = $this->simulateWith($bd, []);
        $with = $this->simulateWith($bd, [$this->stopover(49, 120)]);

        $this->assertSame(120, (int) round($without['eta']->diffInMinutes($with['eta'])));
        $this->assertEquals($without['stats']['total_driving_min'], $with['stats']['total_driving_min']);
        $this->assertEquals($without['stats']['final_daily_remaining_min'], $with['stats']['final_daily_remaining_min']);

        $ramps = $this->ramps($with);
        $this->assertCount(1, $ramps);
        $this->assertSame('unload', $ramps[0]['type']);
        $this->assertSame(7, $ramps[0]['stop_id']);
        $this->assertSame(2, $ramps[0]['stop_sequence']);
        $this->assertSame(120, (int) $ramps[0]['duration_min']);
        $this->assertSame('2026-07-13 08:50', $ramps[0]['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 10:50', $ramps[0]['end']->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_stopover_of_45_minutes_resets_the_driving_block(): void
    {
        $bd = $this->makeBreakdown(totalKm: 400, avgSpeedKmh: 60.0, countrySlots: ['RO' => 400]);

        $result = $this->simulateWith($bd, [$this->stopover(199, 60)]);

        $this->assertNull($this->firstOfType($result['itinerary'], 'break_45min'), 'A stay of 60 minutes is as good as a break: the 4h30 block starts from zero after the ramp');
        // 400 min driven + 60 min at the ramp, no 45 min break.
        $this->assertSame('2026-07-13 15:40', $result['eta']->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_stopover_under_45_minutes_does_not_reset_the_driving_block(): void
    {
        $bd = $this->makeBreakdown(totalKm: 400, avgSpeedKmh: 60.0, countrySlots: ['RO' => 400]);

        $result = $this->simulateWith($bd, [$this->stopover(199, 44)]);

        $break = $this->firstOfType($result['itinerary'], 'break_45min');
        $this->assertNotNull($break, 'Under 45 minutes handling is not a break: the 4h30 block ends after another 70 minutes of driving');
        // 200 min driven + 44 min at the ramp + 70 min driven = 13:14.
        $this->assertSame('2026-07-13 13:14', Carbon::parse($break['start'])->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_stopover_fires_after_the_first_point_past_a_missing_sequence(): void
    {
        $bd = array_values(array_filter(
            $this->makeBreakdown(totalKm: 100, avgSpeedKmh: 60.0, countrySlots: ['RO' => 100]),
            fn (RoutePoint $point): bool => $point->sequence !== 15,
        ));

        $ramps = $this->ramps($this->simulateWith($bd, [$this->stopover(15, 30)]));

        $this->assertCount(1, $ramps);
        // Points 0-14 and 16: 16 minutes of driving up to the ramp.
        $this->assertSame('2026-07-13 08:16', $ramps[0]['start']->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_stopover_behind_the_start_is_ignored(): void
    {
        $bd = $this->makeBreakdown(totalKm: 100, avgSpeedKmh: 60.0, countrySlots: ['RO' => 100]);

        $without = $this->simulateWith($bd, [], startSequence: 20);
        $with = $this->simulateWith($bd, [$this->stopover(10, 90)], startSequence: 20);

        $this->assertSame([], $this->ramps($with));
        $this->assertTrue($without['eta']->eq($with['eta']));
    }

    #[Test]
    public function two_stopovers_on_one_sequence_run_back_to_back_in_stop_order(): void
    {
        $bd = $this->makeBreakdown(totalKm: 100, avgSpeedKmh: 60.0, countrySlots: ['RO' => 100]);

        $ramps = $this->ramps($this->simulateWith($bd, [
            $this->stopover(49, 30, stopId: 22, stopSequence: 3),
            $this->stopover(49, 45, stopId: 21, stopSequence: 2),
        ]));

        $this->assertCount(2, $ramps);
        $this->assertSame(2, $ramps[0]['stop_sequence']);
        $this->assertSame(3, $ramps[1]['stop_sequence']);
        $this->assertTrue($ramps[1]['start']->eq($ramps[0]['end']));
        $this->assertSame(45, (int) $ramps[0]['duration_min']);
    }

    #[Test]
    public function a_weekly_deadline_crossed_during_a_stopover_takes_the_weekly_rest_right_after(): void
    {
        $bd = $this->makeBreakdown(totalKm: 100, avgSpeedKmh: 60.0, countrySlots: ['RO' => 100]);
        $now = Carbon::parse('2026-07-13 08:00:00');
        // The weekly deadline falls at 09:00, in the middle of the ramp from 08:50 to 10:50.
        $workWeekStart = $now->copy()->addMinutes(60)->subMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN);

        $result = $this->simulateWith($bd, [$this->stopover(49, 120)], now: $now, workWeekStart: $workWeekStart);

        $types = array_column($result['itinerary'], 'type');
        $at = array_search('unload', $types, true);
        $this->assertNotFalse($at);
        $this->assertSame('weekly_rest', $types[$at + 1] ?? null);
        $this->assertTrue(Carbon::parse($result['itinerary'][$at + 1]['start'])->eq($result['itinerary'][$at]['end']));
    }

    #[Test]
    public function no_stopovers_is_identical_to_the_plain_run(): void
    {
        $bd = $this->makeBreakdown(1000);

        $today = $this->simulate($bd);
        $empty = $this->simulateWith($bd, []);

        $this->assertTrue($today['eta']->eq($empty['eta']));
        $this->assertEquals($today['itinerary'], $empty['itinerary']);
    }

    // ─── Day already used up at departure ─────────────────────────────

    #[Test]
    public function a_day_done_starts_with_the_daily_rest_from_when_he_stopped(): void
    {
        $now = Carbon::parse('2026-07-13 08:00:00');
        $fresh = $this->simulate($this->makeBreakdown(200), $now);
        $done = $this->sim->simulateEta(
            points: $this->makeBreakdown(200),
            startSequence: 0,
            now: $now,
            bansByCountry: [],
            initialDailyMinutes: 0,
            restingSince: Carbon::parse('2026-07-13 06:00:00'),
        );

        $first = $done['itinerary'][0];
        $this->assertSame('daily_rest', $first['type']);
        $this->assertSame('2026-07-13 08:00', $first['start']->format('Y-m-d H:i'));
        $this->assertSame('2026-07-13 15:00', $first['end']->format('Y-m-d H:i'), '9h from 06:00');
        $this->assertSame(420, (int) round($fresh['eta']->diffInMinutes($done['eta'])));
    }

    #[Test]
    public function a_day_done_with_no_rest_running_rests_from_now(): void
    {
        $done = $this->sim->simulateEta(
            points: $this->makeBreakdown(200),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            initialDailyMinutes: 0,
        );

        $this->assertSame('daily_rest', $done['itinerary'][0]['type']);
        $this->assertSame('2026-07-13 17:00', $done['itinerary'][0]['end']->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_day_done_already_rested_drives_now_on_a_full_day(): void
    {
        $now = Carbon::parse('2026-07-13 08:00:00');
        $fresh = $this->simulate($this->makeBreakdown(200), $now);
        $done = $this->sim->simulateEta(
            points: $this->makeBreakdown(200),
            startSequence: 0,
            now: $now,
            bansByCountry: [],
            initialDailyMinutes: 0,
            restingSince: Carbon::parse('2026-07-12 22:00:00'),
        );

        $this->assertSame('drive', $done['itinerary'][0]['type']);
        $this->assertTrue($fresh['eta']->eq($done['eta']));
    }

    #[Test]
    public function a_crew_day_done_starts_with_the_crew_rest(): void
    {
        $done = $this->sim->simulateEta(
            points: $this->makeBreakdown(200),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            driverCount: 2,
            initialDailyMinutes: 0,
            restingSince: Carbon::parse('2026-07-13 06:00:00'),
        );

        $this->assertSame('crew_rest', $done['itinerary'][0]['type']);
        $this->assertSame('2026-07-13 15:00', $done['itinerary'][0]['end']->format('Y-m-d H:i'));
    }

    // ─── Crew: accumulated driving and the 21h program ────────────────

    /**
     * Minutes driven before the crew's first rest.
     *
     * @param  array<string, mixed>  $result
     */
    private function crewDrivenBeforeFirstRest(array $result): float
    {
        $driven = 0.0;

        foreach ($result['itinerary'] as $event) {
            if (in_array($event['type'], ['crew_rest', 'weekly_rest'], true)) {
                break;
            }

            if ($event['type'] === 'drive') {
                $driven += (float) $event['duration_min'];
            }
        }

        return $driven;
    }

    #[Test]
    public function the_crew_drives_what_is_left_to_both_of_them(): void
    {
        // 2h + 9h left: the crew has 11h of driving today, not 18h.
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 1600, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            driverCount: 2,
            crewDriveMinutes: 660,
        );

        $this->assertEqualsWithDelta(660, $this->crewDrivenBeforeFirstRest($result), 1);
    }

    #[Test]
    public function the_crew_program_stops_the_driving(): void
    {
        // Five hours already at the ramp: 16h of the 21h program are left, so at most 16h of driving.
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 1600, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            driverCount: 2,
            crewDriveMinutes: 1080,
            crewProgramMinutes: 960,
        );

        $firstRest = $this->firstOfType($result['itinerary'], 'crew_rest');

        $this->assertNotNull($firstRest);
        $this->assertLessThanOrEqual(960, $this->crewDrivenBeforeFirstRest($result));
        $this->assertGreaterThan(900, $this->crewDrivenBeforeFirstRest($result), 'drives up to near the end of the program, does not stop early');
        $this->assertTrue(Carbon::parse($firstRest['start'])->lte(Carbon::parse('2026-07-13 08:00:00')->addMinutes(960)));
    }

    #[Test]
    public function a_ramp_on_the_way_consumes_the_crew_program(): void
    {
        // 5h of unloading leaves 16h, not 18h, of driving.
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 1600, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            driverCount: 2,
            stopovers: [$this->stopover(100, 300)],
        );

        $driven = $this->crewDrivenBeforeFirstRest($result);

        $this->assertLessThanOrEqual(1260 - 300, $driven);
        $this->assertGreaterThan(900, $driven);
    }

    #[Test]
    public function a_used_up_program_starts_with_the_crew_rest(): void
    {
        $now = Carbon::parse('2026-07-13 08:00:00');
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 400, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: $now,
            bansByCountry: [],
            driverCount: 2,
            crewDriveMinutes: 600,
            crewProgramMinutes: 0,
        );

        $this->assertSame('crew_rest', $result['itinerary'][0]['type']);
        $this->assertTrue(Carbon::parse($result['itinerary'][0]['end'])->equalTo($now->copy()->addMinutes(540)));
    }

    #[Test]
    public function without_crew_figures_an_18h_drive_stays_as_it_was(): void
    {
        $result = $this->simulate($this->makeBreakdown(totalKm: 1440, avgSpeedKmh: 80.0), driverCount: 2);

        $this->assertNull($this->firstOfType($result['itinerary'], 'crew_rest'));
    }

    #[Test]
    public function a_long_stay_at_the_ramp_is_the_crew_rest(): void
    {
        // 15h at the ramp counted as the rest: the crew starts over afterwards, without another 9h glued on.
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 1600, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            driverCount: 2,
            stopovers: [$this->stopover(400, 900)],
        );

        $this->assertNull($this->firstOfType($result['itinerary'], 'crew_rest'));
    }

    #[Test]
    public function a_long_stay_at_the_ramp_is_the_solo_drivers_rest(): void
    {
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 1000, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: Carbon::parse('2026-07-13 08:00:00'),
            bansByCountry: [],
            driverCount: 1,
            initialDailyMinutes: 540,
            stopovers: [$this->stopover(560, 900)],
        );

        $this->assertNull($this->firstOfType($result['itinerary'], 'daily_rest'));
    }

    #[Test]
    public function a_crew_rest_near_the_deadline_is_the_weekly_rest(): void
    {
        $now = Carbon::parse('2026-07-13 08:00:00');
        $result = $this->sim->simulateEta(
            points: $this->makeBreakdown(totalKm: 1700, avgSpeedKmh: 80.0),
            startSequence: 0,
            now: $now,
            bansByCountry: [],
            driverCount: 2,
            workWeekStart: $now->copy()->subHours(144)->addHours(21),
        );

        $types = array_column($result['itinerary'], 'type');
        $weekly = array_search('weekly_rest', $types, true);

        $this->assertNotFalse($weekly);
        $this->assertNotSame('crew_rest', $types[$weekly - 1] ?? null);
    }

    #[Test]
    public function a_crew_backwards_never_works_past_its_21h_program(): void
    {
        $arrival = Carbon::parse('2026-07-15 08:00:00');
        $ban = ['start' => $arrival->copy()->subHours(14), 'end' => $arrival->copy()->subHours(10)];
        $bans = ['RO' => [$ban], 'HU' => [$ban], 'AT' => [$ban], 'DE' => [$ban]];

        $etd = $this->sim->simulateEtd($this->makeBreakdown(1700), $arrival, $bans, driverCount: 2);

        $events = $etd['itinerary'];
        usort($events, fn (array $a, array $b): int => Carbon::parse($a['start'])->getTimestamp() <=> Carbon::parse($b['start'])->getTimestamp());
        $dutyFrom = Carbon::parse($etd['etd']);
        $longest = 0;

        foreach ($events as $event) {
            if (in_array($event['type'], ['crew_rest', 'daily_rest', 'weekly_rest'], true)) {
                $longest = max($longest, (int) round($dutyFrom->diffInMinutes(Carbon::parse($event['start']))));
                $dutyFrom = Carbon::parse($event['end']);
            }
        }

        $longest = max($longest, (int) round($dutyFrom->diffInMinutes($arrival)));

        $this->assertLessThanOrEqual(21 * 60, $longest, 'Longest crew duty period: '.$longest.' min');
    }
}
