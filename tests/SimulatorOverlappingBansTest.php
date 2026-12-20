<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Several bans in one country: touching, overlapping or listed out of order, the truck never drives inside any of them.
 */
class SimulatorOverlappingBansTest extends TestCase
{
    private const TZ = 'Europe/Berlin';

    private Simulator $simulator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simulator = new Simulator();
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse('2026-03-02 '.$time, self::TZ);
    }

    /**
     * @return array{start: Carbon, end: Carbon}
     */
    private function ban(string $from, string $to): array
    {
        return ['start' => $this->at($from), 'end' => $this->at($to)];
    }

    /**
     * @return list<RoutePoint>
     */
    private function route(float $drivingMinutes): array
    {
        return [new RoutePoint(1, 0.0, 'DE'), new RoutePoint(2, $drivingMinutes, 'DE')];
    }

    /**
     * @param  list<array<string, mixed>>  $itinerary
     * @param  list<array{start: Carbon, end: Carbon}>  $bans
     */
    private function assertNoDriveInsideBans(array $itinerary, array $bans): void
    {
        foreach ($itinerary as $event) {
            if ($event['type'] !== 'drive') {
                continue;
            }
            foreach ($bans as $ban) {
                $overlaps = $event['start']->timestamp < $ban['end']->timestamp
                    && $event['end']->timestamp > $ban['start']->timestamp;
                $this->assertFalse(
                    $overlaps,
                    sprintf(
                        'drive %s-%s runs inside ban %s-%s',
                        $event['start']->format('H:i'),
                        $event['end']->format('H:i'),
                        $ban['start']->format('H:i'),
                        $ban['end']->format('H:i'),
                    ),
                );
            }
        }
    }

    #[Test]
    public function adjacent_bans_mid_route_are_both_waited_out(): void
    {
        $bans = [$this->ban('08:00', '09:00'), $this->ban('09:00', '10:00')];

        $result = $this->simulator->simulateEta($this->route(300), 1, $this->at('06:00'), ['DE' => $bans]);

        $this->assertNoDriveInsideBans($result['itinerary'], $bans);
        $this->assertSame($this->at('13:00')->timestamp, $result['eta']->timestamp);
        $waits = array_values(array_filter($result['itinerary'], fn (array $e): bool => $e['type'] === 'ban_wait'));
        $this->assertCount(2, $waits);
        $this->assertSame($this->at('10:00')->timestamp, $waits[1]['end']->timestamp);
    }

    #[Test]
    public function overlapping_bans_are_waited_out_to_the_latest_end(): void
    {
        $bans = [$this->ban('08:00', '10:00'), $this->ban('09:00', '11:00')];

        $result = $this->simulator->simulateEta($this->route(120), 1, $this->at('07:00'), ['DE' => $bans]);

        $this->assertNoDriveInsideBans($result['itinerary'], $bans);
        $this->assertSame($this->at('12:00')->timestamp, $result['eta']->timestamp);
    }

    #[Test]
    public function an_ordered_ban_list_gives_the_same_eta_as_a_reversed_one(): void
    {
        $sorted = [$this->ban('08:00', '09:00'), $this->ban('09:30', '10:00')];
        $reversed = array_reverse($sorted);

        $fromSorted = $this->simulator->simulateEta($this->route(250), 1, $this->at('06:00'), ['DE' => $sorted]);
        $fromReversed = $this->simulator->simulateEta($this->route(250), 1, $this->at('06:00'), ['DE' => $reversed]);

        $this->assertNoDriveInsideBans($fromReversed['itinerary'], $sorted);
        $this->assertSame($this->at('11:40')->timestamp, $fromSorted['eta']->timestamp);
        $this->assertSame($fromSorted['eta']->timestamp, $fromReversed['eta']->timestamp);
    }

    #[Test]
    public function the_nearest_ban_caps_the_chunk_whatever_the_list_order(): void
    {
        $bans = [$this->ban('10:00', '10:15'), $this->ban('08:00', '08:30')];

        $result = $this->simulator->simulateEta($this->route(300), 1, $this->at('06:00'), ['DE' => $bans]);

        $this->assertNoDriveInsideBans($result['itinerary'], $bans);
    }

    #[Test]
    public function adjacent_bans_at_the_arrival_are_both_respected_by_etd(): void
    {
        $bans = [$this->ban('08:00', '09:00'), $this->ban('09:00', '10:00')];

        $result = $this->simulator->simulateEtd($this->route(300), $this->at('11:00'), ['DE' => $bans]);

        $this->assertNoDriveInsideBans($result['itinerary'], $bans);
        $this->assertSame($this->at('04:00')->timestamp, $result['etd']->timestamp);
    }

    #[Test]
    public function overlapping_bans_at_the_arrival_are_both_respected_by_etd(): void
    {
        $bans = [$this->ban('08:00', '10:00'), $this->ban('09:00', '11:00')];

        $result = $this->simulator->simulateEtd($this->route(120), $this->at('11:00'), ['DE' => $bans]);

        $this->assertNoDriveInsideBans($result['itinerary'], $bans);
        $this->assertSame($this->at('06:00')->timestamp, $result['etd']->timestamp);
    }

    #[Test]
    public function etd_and_eta_agree_for_adjacent_bans(): void
    {
        $bans = [$this->ban('08:00', '09:00'), $this->ban('09:00', '10:00')];
        $etd = $this->simulator->simulateEtd($this->route(300), $this->at('13:00'), ['DE' => $bans]);

        $eta = $this->simulator->simulateEta($this->route(300), 1, $etd['etd'], ['DE' => $bans]);

        $this->assertNoDriveInsideBans($eta['itinerary'], $bans);
        $this->assertLessThanOrEqual($this->at('13:00')->timestamp, $eta['eta']->timestamp);
    }
}
