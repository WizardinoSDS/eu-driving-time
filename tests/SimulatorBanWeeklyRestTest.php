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
 * A rest or a wait put in by a ban that reaches the weekly deadline is the weekly rest, from where it starts,
 * not a daily rest followed by another weekly one ({@see Simulator::resolveOneBan()}), as at stops and at the
 * daily rest taken on the road. Forward only: the ETD has no weekly deadline.
 */
class SimulatorBanWeeklyRestTest extends TestCase
{
    private const TZ = 'Europe/Berlin';

    private Simulator $simulator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simulator = new Simulator();
    }

    private function at(string $time, string $day = '2026-03-02'): Carbon
    {
        return Carbon::parse($day.' '.$time, self::TZ);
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
     * @return list<string>
     */
    private function describe(array $itinerary): array
    {
        return array_map(
            fn (array $event): string => $event['type'].' '.$event['start']->format('d H:i').'-'.$event['end']->format('d H:i'),
            $itinerary,
        );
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
     * Starts on Monday at 08:00, with the weekly deadline at the given time the same day.
     *
     * @param  list<array{start: Carbon, end: Carbon}>  $bans
     * @return array{eta: Carbon, itinerary: list<array<string, mixed>>, stats: array<string, mixed>}
     */
    private function etaWithDeadlineAt(string $deadlineTime, array $bans, array $route): array
    {
        $weekStart = $this->at($deadlineTime)->subMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN);

        return $this->simulator->simulateEta($route, 1, $this->at('08:00'), ['DE' => $bans], 1, 270, 540, 2700, $weekStart);
    }

    #[Test]
    public function a_9h_ban_that_passes_the_weekly_deadline_is_the_weekly_rest_from_its_start(): void
    {
        $result = $this->etaWithDeadlineAt('14:00', [$this->ban('09:00', '18:00')], $this->route(120));

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 07:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(2700, $this->eventsOfType($result['itinerary'], 'weekly_rest')[0]['duration_min']);
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'smart_daily_rest'));
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
        $this->assertSame(0, $result['stats']['daily_rest_count']);
        $this->assertSame(0, $result['stats']['ban_wait_count']);
        $this->assertEqualsWithDelta(2700, $result['stats']['total_rest_min'], 0.01);
        $this->assertSame($this->at('07:00', '2026-03-04')->timestamp, $result['eta']->timestamp);
    }

    #[Test]
    public function touching_bans_that_add_up_to_over_8h_and_pass_the_deadline_become_the_weekly_rest_too(): void
    {
        $result = $this->etaWithDeadlineAt(
            '14:00',
            [$this->ban('09:00', '13:00'), $this->ban('13:00', '18:00')],
            $this->route(120),
        );

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 07:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
        $this->assertSame(0, $result['stats']['ban_wait_count']);
        $this->assertEqualsWithDelta(2700, $result['stats']['total_rest_min'], 0.01);
    }

    #[Test]
    public function a_rest_that_ends_exactly_on_the_deadline_is_the_weekly_rest_too(): void
    {
        $result = $this->etaWithDeadlineAt('18:00', [$this->ban('09:00', '18:00')], $this->route(120));

        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'smart_daily_rest'));
        $this->assertSame(
            ['weekly_rest 02 09:00-04 06:00'],
            $this->describe($this->eventsOfType($result['itinerary'], 'weekly_rest')),
        );
    }

    #[Test]
    public function a_rest_that_ends_before_the_deadline_stays_daily(): void
    {
        $result = $this->etaWithDeadlineAt('19:30', [$this->ban('09:00', '18:00')], $this->route(120));

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'smart_daily_rest 02 09:00-02 18:00', 'drive 02 18:00-02 19:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(0, $result['stats']['weekly_rest_count']);
    }

    #[Test]
    public function a_ban_of_over_24h_stays_only_the_weekly_rest_for_as_long_as_it_lasted(): void
    {
        $bans = [['start' => $this->at('09:00'), 'end' => $this->at('15:00', '2026-03-03')]];

        $result = $this->etaWithDeadlineAt('14:00', $bans, $this->route(120));

        $weekly = $this->eventsOfType($result['itinerary'], 'weekly_rest');
        $this->assertCount(1, $weekly);
        $this->assertSame(1800, $weekly[0]['duration_min']);
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'smart_daily_rest'));
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
    }

    #[Test]
    public function the_promoted_rest_uses_no_reduction_and_moves_the_deadline_to_its_end_plus_144h(): void
    {
        $entry = DriverState::resuming(1, 270.0, 540.0, null, 1, $this->at('14:00'), 2700, false);

        $leg = $this->simulator->simulateLeg(
            $this->route(120),
            $this->at('08:00'),
            $entry,
            ['DE' => [$this->ban('09:00', '18:00')]],
        );

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 07:00'],
            $this->describe($leg->itinerary),
        );
        $this->assertSame(0, $leg->exitState->reducedRestCount);
        $this->assertSame(
            $this->at('06:00', '2026-03-04')->addMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN)->timestamp,
            $leg->exitState->weeklyDeadline->timestamp,
        );
    }

    #[Test]
    public function for_a_crew_a_ban_that_passes_the_deadline_is_the_weekly_rest_too(): void
    {
        $weekStart = $this->at('14:00')->subMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN);

        $result = $this->simulator->simulateEta(
            $this->route(120), 1, $this->at('08:00'), ['DE' => [$this->ban('09:00', '18:00')]], 2, 270, 540, 2700, $weekStart,
        );

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 07:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
    }

    /**
     * Starts at 09:00 rested (it has just finished a rest), with the weekly deadline at the given time the same day.
     *
     * @param  list<array{start: Carbon, end: Carbon}>  $bans
     */
    private function legRestedWithDeadlineAt(string $deadlineTime, array $bans): LegResult
    {
        $rested = DriverState::resuming(1, 270.0, 540.0, null, 0, $this->at($deadlineTime), 2700, true);

        return $this->simulator->simulateLeg($this->route(120), $this->at('09:00'), $rested, ['DE' => $bans]);
    }

    #[Test]
    public function after_a_rest_a_ban_wait_that_passes_the_deadline_goes_into_the_weekly_rest(): void
    {
        $leg = $this->legRestedWithDeadlineAt('10:00', [$this->ban('09:00', '18:00')]);

        $this->assertSame(
            ['weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 08:00'],
            $this->describe($leg->itinerary),
        );
        $this->assertSame(0, $leg->stats['ban_wait_count']);
        $this->assertSame(1, $leg->stats['weekly_rest_count']);
        $this->assertEqualsWithDelta(2700, $leg->stats['total_rest_min'], 0.01);
        $this->assertSame(
            $this->at('06:00', '2026-03-04')->addMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN)->timestamp,
            $leg->exitState->weeklyDeadline->timestamp,
        );
    }

    #[Test]
    public function after_a_rest_touching_bans_that_pass_the_deadline_go_into_the_weekly_rest(): void
    {
        $leg = $this->legRestedWithDeadlineAt('10:00', [$this->ban('09:00', '13:00'), $this->ban('13:00', '18:00')]);

        $this->assertSame(
            ['weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 08:00'],
            $this->describe($leg->itinerary),
        );
        $this->assertSame(0, $leg->stats['ban_wait_count']);
        $this->assertEqualsWithDelta(2700, $leg->stats['total_rest_min'], 0.01);
    }

    #[Test]
    public function after_a_rest_a_wait_that_ends_before_the_deadline_stays_a_wait(): void
    {
        $leg = $this->legRestedWithDeadlineAt('21:00', [$this->ban('09:00', '18:00')]);

        $this->assertSame(
            ['ban_wait 02 09:00-02 18:00', 'drive 02 18:00-02 20:00'],
            $this->describe($leg->itinerary),
        );
        $this->assertSame(0, $leg->stats['weekly_rest_count']);
    }

    #[Test]
    public function after_a_rest_a_wait_that_ends_exactly_on_the_deadline_is_the_weekly_rest(): void
    {
        $leg = $this->legRestedWithDeadlineAt('18:00', [$this->ban('09:00', '18:00')]);

        $this->assertSame(['weekly_rest 02 09:00-04 06:00'], $this->describe($this->eventsOfType($leg->itinerary, 'weekly_rest')));
        $this->assertSame([], $this->eventsOfType($leg->itinerary, 'ban_wait'));
    }

    #[Test]
    public function after_a_rest_a_ban_of_over_24h_that_passes_the_deadline_is_only_the_weekly_rest_for_as_long_as_it_lasted(): void
    {
        $leg = $this->legRestedWithDeadlineAt('10:00', [['start' => $this->at('09:00'), 'end' => $this->at('15:00', '2026-03-03')]]);

        $weekly = $this->eventsOfType($leg->itinerary, 'weekly_rest');
        $this->assertCount(1, $weekly);
        $this->assertSame(1800, $weekly[0]['duration_min']);
        $this->assertSame($this->at('09:00')->timestamp, $weekly[0]['start']->timestamp);
        $this->assertSame([], $this->eventsOfType($leg->itinerary, 'ban_wait'));
    }

    #[Test]
    public function after_a_rest_on_the_road_a_wait_that_passes_the_deadline_goes_into_the_weekly_rest(): void
    {
        $weekStart = $this->at('20:00')->subMinutes(Simulator::WEEKLY_WORK_LIMIT_MIN);

        $result = $this->simulator->simulateEta(
            $this->route(120), 1, $this->at('06:00'), ['DE' => [$this->ban('15:00', '23:30')]], 1, 270, 0, 2700, $weekStart,
        );

        $this->assertSame(
            ['daily_rest 02 06:00-02 15:00', 'weekly_rest 02 15:00-04 12:00', 'drive 04 12:00-04 14:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(0, $result['stats']['ban_wait_count']);
    }

    #[Test]
    public function any_ban_wait_that_passes_the_deadline_starts_the_weekly_rest(): void
    {
        $result = $this->etaWithDeadlineAt('11:00', [$this->ban('09:00', '12:00')], $this->route(120));

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 07:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(0, $result['stats']['ban_wait_count']);
        $this->assertSame(1, $result['stats']['weekly_rest_count']);
        $this->assertEqualsWithDelta(2700, $result['stats']['total_rest_min'], 0.01);
        $this->assertSame($this->at('07:00', '2026-03-04')->timestamp, $result['eta']->timestamp);
    }

    #[Test]
    public function short_touching_waits_that_pass_the_deadline_add_up_to_the_weekly_rest(): void
    {
        $result = $this->etaWithDeadlineAt('11:00', [$this->ban('09:00', '10:00'), $this->ban('10:00', '12:00')], $this->route(120));

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'weekly_rest 02 09:00-04 06:00', 'drive 04 06:00-04 07:00'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(0, $result['stats']['ban_wait_count']);
        $this->assertEqualsWithDelta(2700, $result['stats']['total_rest_min'], 0.01);
    }

    #[Test]
    public function a_short_wait_that_ends_exactly_on_the_deadline_is_the_weekly_rest(): void
    {
        $result = $this->etaWithDeadlineAt('12:00', [$this->ban('09:00', '12:00')], $this->route(120));

        $this->assertSame(['weekly_rest 02 09:00-04 06:00'], $this->describe($this->eventsOfType($result['itinerary'], 'weekly_rest')));
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'ban_wait'));
    }

    #[Test]
    public function a_short_wait_that_ends_before_the_deadline_stays_a_wait(): void
    {
        $result = $this->etaWithDeadlineAt('13:00', [$this->ban('09:00', '12:00')], $this->route(90));

        $this->assertSame(
            ['drive 02 08:00-02 09:00', 'ban_wait 02 09:00-02 12:00', 'drive 02 12:00-02 12:30'],
            $this->describe($result['itinerary']),
        );
        $this->assertSame(0, $result['stats']['weekly_rest_count']);
        $this->assertSame(1, $result['stats']['ban_wait_count']);
    }

    #[Test]
    public function in_the_etd_the_ban_stays_a_daily_rest_with_no_weekly_deadline(): void
    {
        $result = $this->simulator->simulateEtd(
            $this->route(300),
            $this->at('20:00'),
            ['DE' => [$this->ban('09:00', '18:00')]],
        );

        $this->assertCount(1, $this->eventsOfType($result['itinerary'], 'smart_daily_rest'));
        $this->assertSame([], $this->eventsOfType($result['itinerary'], 'weekly_rest'));
    }
}
