<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\LegResult;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every stats block has the same keys: forward, backward, per leg, and when there is nothing to drive.
 */
class SimulatorStatsKeysTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function expectedKeys(): array
    {
        $keys = [
            'total_driving_min', 'break_count', 'crew_change_count', 'ban_wait_count', 'daily_rest_count',
            'weekly_rest_count', 'total_rest_min', 'driver_count', 'final_block_remaining_min', 'final_daily_remaining_min',
            'weekly_limit_at', 'weekly_limit_kind',
        ];
        sort($keys);

        return $keys;
    }

    /**
     * @return list<RoutePoint>
     */
    private function route(): array
    {
        return [new RoutePoint(1, 0.0, 'DE', 50.0, 10.0), new RoutePoint(2, 600.0, 'DE', 50.1, 10.1)];
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse('2026-03-02 '.$time, 'Europe/Berlin');
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function assertKeys(array $stats): void
    {
        $keys = array_keys($stats);
        sort($keys);

        $this->assertSame($this->expectedKeys(), $keys);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function drivers(): array
    {
        return ['solo' => [1], 'echipaj' => [2]];
    }

    #[Test]
    #[DataProvider('drivers')]
    public function the_eta_has_the_same_keys_with_and_without_a_route(int $driverCount): void
    {
        $sim = new Simulator();

        $this->assertKeys($sim->simulateEta($this->route(), 1, $this->at('06:00'), [], $driverCount)['stats']);
        $this->assertKeys($sim->simulateEta($this->route(), 99, $this->at('06:00'), [], $driverCount)['stats']);
    }

    #[Test]
    #[DataProvider('drivers')]
    public function the_etd_has_the_same_keys_with_and_without_a_route(int $driverCount): void
    {
        $sim = new Simulator();

        $this->assertKeys($sim->simulateEtd($this->route(), $this->at('20:00'), [], $driverCount)['stats']);
        $this->assertKeys($sim->simulateEtd([], $this->at('20:00'), [], $driverCount)['stats']);
    }

    #[Test]
    #[DataProvider('drivers')]
    public function the_leg_has_the_same_keys_with_and_without_a_route(int $driverCount): void
    {
        $sim = new Simulator();
        $state = DriverState::fresh($driverCount);

        $this->assertKeys($sim->simulateLeg($this->route(), $this->at('06:00'), $state)->stats);
        $this->assertKeys($sim->simulateLeg([], $this->at('06:00'), $state)->stats);
        $this->assertKeys(LegResult::empty($this->at('06:00'), $state)->stats);
    }

    #[Test]
    public function the_etd_counts_the_crew_driver_changes(): void
    {
        $result = (new Simulator)->simulateEtd($this->route(), $this->at('20:00'), [], 2);

        $this->assertGreaterThan(0, $result['stats']['crew_change_count']);
        $this->assertSame(0, $result['stats']['weekly_rest_count']);
    }

    #[Test]
    public function with_nothing_to_drive_what_there_was_at_the_start_stays(): void
    {
        $sim = new Simulator();

        $solo = $sim->simulateEta($this->route(), 99, $this->at('06:00'), [], 1, 200, 300)['stats'];
        $this->assertSame(200.0, $solo['final_block_remaining_min']);
        $this->assertSame(300.0, $solo['final_daily_remaining_min']);
        $this->assertSame(0, $solo['crew_change_count']);
        $this->assertSame(0, $solo['weekly_rest_count']);

        $crew = $sim->simulateEta($this->route(), 99, $this->at('06:00'), [], 2)['stats'];
        $this->assertNull($crew['final_block_remaining_min']);
        $this->assertSame((float) Simulator::CREW_MAX_DRIVING_MIN, (float) $crew['final_daily_remaining_min']);

        $empty = LegResult::empty($this->at('06:00'), DriverState::resuming(1, 100.0, 250.0));
        $this->assertSame(100.0, $empty->stats['final_block_remaining_min']);
        $this->assertSame(250.0, $empty->stats['final_daily_remaining_min']);
    }

    #[Test]
    public function a_crew_with_nothing_to_drive_keeps_the_driving_minutes_it_was_given(): void
    {
        $sim = new Simulator;

        $given = $sim->simulateEta([], 1, $this->at('08:00'), [], driverCount: 2, crewDriveMinutes: 600);
        $this->assertSame(600.0, $given['stats']['final_daily_remaining_min']);

        $tooMuch = $sim->simulateEta([], 1, $this->at('08:00'), [], driverCount: 2, crewDriveMinutes: 5000);
        $this->assertSame((float) Simulator::CREW_MAX_DRIVING_MIN, $tooMuch['stats']['final_daily_remaining_min']);

        $pastTheEnd = $sim->simulateEta($this->route(), 99, $this->at('08:00'), [], driverCount: 2, crewDriveMinutes: 600);
        $this->assertSame(600.0, $pastTheEnd['stats']['final_daily_remaining_min']);

        $solo = $sim->simulateEta([], 1, $this->at('08:00'), [], crewDriveMinutes: 600);
        $this->assertSame((float) Simulator::DAILY_DRIVING_NORMAL, $solo['stats']['final_daily_remaining_min']);
    }
}
