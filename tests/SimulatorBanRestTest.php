<?php

namespace EuDrivingTime\Tests;

use Carbon\Carbon;
use EuDrivingTime\DriverState;
use EuDrivingTime\RoutePoint;
use EuDrivingTime\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Bans and rest: a wait of 45 minutes or more resets the 4h30 block, touching bans that add up to 8h or more
 * become one rest, and a rest (or a stop that is a rest) taken just before is not doubled by a ban rest.
 */
class SimulatorBanRestTest extends TestCase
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
     * A route in Germany, with one leg of the given duration between consecutive points.
     *
     * @return list<RoutePoint>
     */
    private function route(float ...$legMinutes): array
    {
        $rows = [new RoutePoint(1, 0.0, 'DE', 50.0, 10.0)];

        foreach ($legMinutes as $i => $minutes) {
            $rows[] = new RoutePoint($i + 2, $minutes, 'DE', 50.0 + ($i + 1) * 0.1, 10.0 + ($i + 1) * 0.1);
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $itinerary
     * @return list<array<string, mixed>>
     */
    private function eventsOfType(array $itinerary, string $type): array
    {
        return array_values(array_filter($itinerary, fn (array $event): bool => $event['type'] === $type));
    }

    /**
     * @param  list<RoutePoint>  $route
     * @param  list<array{start: Carbon, end: Carbon}>  $bans
     * @return array{eta: Carbon, itinerary: list<array<string, mixed>>, stats: array<string, mixed>}
     */
    private function eta(array $route, array $bans, string $from = '06:00'): array
    {
        return $this->simulator->simulateEta($route, 1, $this->at($from), ['DE' => $bans]);
    }

    #[Test]
    public function a_ban_of_45_minutes_resets_the_block_and_one_of_44_does_not(): void
    {
        $long = $this->eta($this->route(300), [$this->ban('08:00', '08:45')]);

        $this->assertSame([], $this->eventsOfType($long['itinerary'], 'break_45min'));
        $this->assertSame($this->at('11:45')->timestamp, $long['eta']->timestamp);

        $short = $this->eta($this->route(300), [$this->ban('08:00', '08:44')]);

        $this->assertCount(1, $this->eventsOfType($short['itinerary'], 'break_45min'));
        $this->assertSame($this->at('12:29')->timestamp, $short['eta']->timestamp);
    }

    #[Test]
    public function two_touching_bans_of_30_minutes_each_reset_the_block(): void
    {
        $result = $this->eta($this->route(300), [$this->ban('08:00', '08:30'), $this->ban('08:30', '09:00')]);

        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'break_45min'));
        $this->assertCount(2, $this->eventsOfType($result['itinerary'], 'ban_wait'));
        $this->assertSame($this->at('12:00')->timestamp, $result['eta']->timestamp);
    }

    #[Test]
    public function touching_bans_of_5_and_4_hours_become_a_rest(): void
    {
        $result = $this->eta($this->route(180), [$this->ban('08:00', '13:00'), $this->ban('13:00', '17:00')]);

        $rests = $this->eventsOfType($result['itinerary'], 'smart_daily_rest');
        $this->assertCount(1, $rests);
        $this->assertSame($this->at('08:00')->timestamp, $rests[0]['start']->timestamp);
        $this->assertSame($this->at('17:00')->timestamp, $rests[0]['end']->timestamp);
        $this->assertSame(540, $rests[0]['duration_min']);
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'ban_wait'));
        $this->assertSame(0, $result['stats']['ban_wait_count']);
        $this->assertSame(1, $result['stats']['daily_rest_count']);
        $this->assertEqualsWithDelta(540, $result['stats']['total_rest_min'], 0.01);
        $this->assertSame($this->at('18:00')->timestamp, $result['eta']->timestamp);
    }

    #[Test]
    public function the_same_bans_in_the_etd(): void
    {
        $result = $this->simulator->simulateEtd(
            $this->route(300),
            $this->at('20:00'),
            ['DE' => [$this->ban('08:00', '13:00'), $this->ban('13:00', '17:00')]],
        );

        $rests = $this->eventsOfType($result['itinerary'], 'smart_daily_rest');
        $this->assertCount(1, $rests);
        $this->assertSame($this->at('08:00')->timestamp, $rests[0]['start']->timestamp);
        $this->assertSame($this->at('17:00')->timestamp, $rests[0]['end']->timestamp);
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'ban_wait'));
        $this->assertSame($this->at('06:00')->timestamp, $result['etd']->timestamp);
    }

    #[Test]
    public function three_touching_bans_of_3_hours_become_one_rest_in_both_directions(): void
    {
        $bans = [$this->ban('08:00', '11:00'), $this->ban('11:00', '14:00'), $this->ban('14:00', '17:00')];

        $forward = $this->eta($this->route(180), $bans);
        $backward = $this->simulator->simulateEtd($this->route(300), $this->at('20:00'), ['DE' => $bans]);

        foreach ([$forward['itinerary'], $backward['itinerary']] as $itinerary) {
            $rests = $this->eventsOfType($itinerary, 'smart_daily_rest');
            $this->assertCount(1, $rests);
            $this->assertSame($this->at('08:00')->timestamp, $rests[0]['start']->timestamp);
            $this->assertSame($this->at('17:00')->timestamp, $rests[0]['end']->timestamp);
            $this->assertSame([], $this->eventsOfType($itinerary, 'ban_wait'));
        }
        $this->assertSame($this->at('18:00')->timestamp, $forward['eta']->timestamp);
        $this->assertSame($this->at('06:00')->timestamp, $backward['etd']->timestamp);
    }

    #[Test]
    public function a_short_ban_after_a_rest_does_not_double_it(): void
    {
        $rested = DriverState::resuming(1, 270.0, 540.0, null, 0, null, 2700, true);

        $leg = $this->simulator->simulateLeg(
            $this->route(60),
            $this->at('06:00'),
            $rested,
            ['DE' => [$this->ban('06:00', '11:00'), $this->ban('11:00', '15:00')]],
        );

        $this->assertSame([], $this->eventsOfType($leg->itinerary, 'smart_daily_rest'));
        $this->assertCount(2, $this->eventsOfType($leg->itinerary, 'ban_wait'));
        $this->assertSame(2, $leg->stats['ban_wait_count']);
        $this->assertSame($this->at('16:00')->timestamp, $leg->arrival->timestamp);
    }

    #[Test]
    public function a_rest_that_absorbs_a_ban_leaves_no_seconds_of_waiting(): void
    {
        $ban = ['start' => $this->at('08:00:00'), 'end' => $this->at('18:00:20')];

        $result = $this->eta($this->route(120, 60), [$ban]);

        $rests = $this->eventsOfType($result['itinerary'], 'smart_daily_rest');
        $this->assertCount(1, $rests);
        $this->assertSame(601, $rests[0]['duration_min']);
        $this->assertSame($this->at('08:00')->timestamp, $rests[0]['start']->timestamp);
        $this->assertSame($this->at('18:01')->timestamp, $rests[0]['end']->timestamp);
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'ban_wait'));
        $this->assertSame($this->at('19:01')->timestamp, $result['eta']->timestamp);
    }

    /**
     * A planned stop that {@see Simulator::restOfStay()} counts as a rest, followed right away by a long ban: the
     * simulator puts no second rest and uses up no extra reduction, like the chain of legs
     * ({@see DriverState::afterStay()}).
     *
     * @return array<string, array{0: int, 1: bool, 2: int}>
     */
    public static function stopsFollowedByALongBan(): array
    {
        return [
            'under 9 h it is only a break, the ban becomes a rest' => [539, true, 1],
            '9 h is a reduced rest' => [540, false, 1],
            '11 h is a full rest' => [660, false, 0],
            '45 h is a weekly rest' => [2700, false, 0],
        ];
    }

    #[Test]
    #[DataProvider('stopsFollowedByALongBan')]
    public function a_stop_that_is_a_rest_followed_by_a_long_ban_gets_no_second_rest(int $stayMin, bool $banBecomesRest, int $expectedReducedRests): void
    {
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = new RoutePoint($i + 1, $i === 0 ? 0.0 : 30.0, 'DE', 50 + $i * 0.01, 9 + $i * 0.01);
        }
        $start = Carbon::parse('2026-07-13 06:00:00');
        $deadline = $start->copy()->addDays(20);
        $banStart = Carbon::parse('2026-07-13 08:00:00')->addMinutes($stayMin);
        $bans = ['DE' => [['start' => $banStart, 'end' => $banStart->copy()->addMinutes(600)]]];

        $engine = new ReflectionClass($this->simulator);
        $result = $engine->getMethod('runForward')->invoke(
            $this->simulator,
            $rows,
            $start,
            $engine->getMethod('precomputeBans')->invoke($this->simulator, $bans),
            DriverState::resuming(1, 270.0, 540.0, null, 0, $deadline)->toEngineState(),
            $deadline->copy(),
            2700,
            1,
            [],
            false,
            [['after_sequence' => 5, 'minutes' => $stayMin, 'type' => 'unload', 'stop_id' => 1, 'stop_sequence' => 1]],
        );

        $rests = array_merge(
            $this->eventsOfType($result['itinerary'], 'smart_daily_rest'),
            $this->eventsOfType($result['itinerary'], 'weekly_rest'),
        );
        $waits = $this->eventsOfType($result['itinerary'], 'ban_wait');

        $this->assertCount($banBecomesRest ? 1 : 0, $rests);
        $this->assertCount($banBecomesRest ? 0 : 1, $waits);
        $this->assertSame($expectedReducedRests, $result['state']['reducedRestCount']);
    }

    #[Test]
    public function touching_bans_of_8_hours_in_total_are_judged_by_what_came_before_them(): void
    {
        $rested = DriverState::resuming(1, 270.0, 540.0, null, 0, null, 2700, true);

        $leg = $this->simulator->simulateLeg(
            $this->route(60),
            $this->at('06:00'),
            $rested,
            ['DE' => [$this->ban('06:00', '09:00'), $this->ban('09:00', '12:00'), $this->ban('12:00', '15:00')]],
        );

        $this->assertSame([], $this->eventsOfType($leg->itinerary, 'smart_daily_rest'));
        $this->assertCount(3, $this->eventsOfType($leg->itinerary, 'ban_wait'));
    }
}
