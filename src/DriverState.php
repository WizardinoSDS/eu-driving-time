<?php

namespace EuDrivingTime;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Immutable tachograph driver-state carried across route legs.
 *
 * Captures the forward-affecting EU 561/2006 state a driver ends a leg with,
 * so the next leg can resume from it (remaining driving block, remaining daily
 * driving, reduced-rest counter, and the next weekly-rest deadline).
 *
 * Carries no planner-specific coupling: any leg planner consumes it the same way.
 * Cumulative per-leg counters (breaks taken, rest minutes, …) are NOT part of this state; they are reported per leg in {@see LegResult::$stats}
 * and summed by the caller.
 */
final class DriverState
{
    /**
     * @param  int  $driverCount  1 = solo, 2 = crew
     * @param  float  $blockRemainingMin  Minutes left in the current 4h30 driving block
     * @param  float|null  $dailyRemainingMin  Minutes left in today's driving (solo only)
     * @param  float|null  $crewRemainingMin  Minutes left in the 30h crew window (crew only)
     * @param  int  $reducedRestCount  Reduced (9h) daily rests taken since the last weekly rest
     * @param  CarbonInterface|null  $weeklyDeadline  Absolute moment the next weekly rest is due
     * @param  int  $weeklyRestMinutes  Configured weekly-rest duration (45h = 2700 by default)
     * @param  float|null  $lastLat  Last known latitude (for rest-event coordinates)
     * @param  float|null  $lastLng  Last known longitude
     * @param  bool  $endedOnRest  Whether the previous leg ended on a rest (suppresses back-to-back rest conversion of an entry ban)
     * @param  int|null  $crewProgramUntil  Crew: timestamp at which the 21h program ends; null = from the first move
     * @param  int|null  $soloProgramUntil  Solo: timestamp at which the 13/15h program ends; null = from the first move
     * @param  float|null  $weekDrivenMin  Minutes driven in the current fixed week (Monday 00:00 UTC to Sunday 24:00 UTC); null = unknown, counted from 0
     * @param  float|null  $lastWeekDrivenMin  Minutes driven in the fixed week before it; null = unknown, 0
     * @param  int|null  $weekStartTs  Monday 00:00 UTC of the week of `$weekDrivenMin`; null = anchored at departure (the engine sets it, not the callers)
     */
    private function __construct(
        public readonly int $driverCount,
        public readonly float $blockRemainingMin,
        public readonly ?float $dailyRemainingMin,
        public readonly ?float $crewRemainingMin,
        public readonly int $reducedRestCount,
        public readonly ?CarbonInterface $weeklyDeadline,
        public readonly int $weeklyRestMinutes,
        public readonly ?float $lastLat,
        public readonly ?float $lastLng,
        public readonly bool $endedOnRest = false,
        public readonly ?int $crewProgramUntil = null,
        public readonly ?int $soloProgramUntil = null,
        public readonly ?float $weekDrivenMin = null,
        public readonly ?float $lastWeekDrivenMin = null,
        public readonly ?int $weekStartTs = null,
    ) {}

    /**
     * A rested driver at the start of a tour.
     *
     * @param  int|null  $remainingDriveMinutes  Cap on both block and daily driving (partial start)
     * @param  int  $reducedRestCount  Reduced daily rests already taken this week: the next ones are 11h once three are spent
     * @param  float|null  $weekDrivenMin  Minutes driven in the current fixed week; null = unknown
     * @param  float|null  $lastWeekDrivenMin  Minutes driven in the fixed week before it; null = unknown
     */
    public static function fresh(
        int $driverCount = 1,
        ?int $remainingDriveMinutes = null,
        int $weeklyRestMinutes = 2700,
        ?CarbonInterface $weeklyDeadline = null,
        int $reducedRestCount = 0,
        ?float $weekDrivenMin = null,
        ?float $lastWeekDrivenMin = null,
    ): self {
        $block = $remainingDriveMinutes !== null
            ? (float) max(1, min($remainingDriveMinutes, Simulator::DRIVING_BLOCK_MIN))
            : (float) Simulator::DRIVING_BLOCK_MIN;
        $daily = $remainingDriveMinutes !== null
            ? (float) max(1, min($remainingDriveMinutes, Simulator::DAILY_DRIVING_NORMAL))
            : (float) Simulator::DAILY_DRIVING_NORMAL;

        if ($driverCount >= 2) {
            $crew = (float) (int) ($daily * Simulator::CREW_MAX_DRIVING_MIN / Simulator::DAILY_DRIVING_NORMAL);

            return new self(2, $block, null, $crew, $reducedRestCount, $weeklyDeadline, $weeklyRestMinutes, null, null, false, null, null, $weekDrivenMin, $lastWeekDrivenMin);
        }

        return new self(1, $block, $daily, null, $reducedRestCount, $weeklyDeadline, $weeklyRestMinutes, null, null, false, null, null, $weekDrivenMin, $lastWeekDrivenMin);
    }

    /**
     * A driver resuming mid-tour with an explicit, possibly asymmetric state
     * (e.g. a full daily allowance but a partially-consumed driving block). Prefer
     * this over {@see fresh()} when block and daily differ — fresh() caps both.
     *
     * @param  float  $blockRemainingMin  Minutes left in the current 4h30 block
     * @param  float|null  $dailyRemainingMin  Minutes left today (solo; defaults to full)
     * @param  float|null  $crewRemainingMin  Minutes left in the 30h crew window (crew; defaults to full)
     * @param  int|null  $crewProgramUntil  Crew: timestamp at which the 21h program ends; null = from the first move
     * @param  int|null  $soloProgramUntil  Solo: timestamp at which the 13/15h program ends; null = from the first move
     * @param  float|null  $weekDrivenMin  Minutes driven in the current fixed week; null = unknown
     * @param  float|null  $lastWeekDrivenMin  Minutes driven in the fixed week before it; null = unknown
     */
    public static function resuming(
        int $driverCount,
        float $blockRemainingMin,
        ?float $dailyRemainingMin = null,
        ?float $crewRemainingMin = null,
        int $reducedRestCount = 0,
        ?CarbonInterface $weeklyDeadline = null,
        int $weeklyRestMinutes = 2700,
        bool $endedOnRest = false,
        ?int $crewProgramUntil = null,
        ?int $soloProgramUntil = null,
        ?float $weekDrivenMin = null,
        ?float $lastWeekDrivenMin = null,
    ): self {
        if ($driverCount >= 2) {
            return new self(
                driverCount: 2,
                blockRemainingMin: $blockRemainingMin,
                dailyRemainingMin: null,
                crewRemainingMin: $crewRemainingMin ?? (float) Simulator::CREW_MAX_DRIVING_MIN,
                reducedRestCount: $reducedRestCount,
                weeklyDeadline: $weeklyDeadline,
                weeklyRestMinutes: $weeklyRestMinutes,
                lastLat: null,
                lastLng: null,
                endedOnRest: $endedOnRest,
                crewProgramUntil: $crewProgramUntil,
                weekDrivenMin: $weekDrivenMin,
                lastWeekDrivenMin: $lastWeekDrivenMin,
            );
        }

        return new self(
            driverCount: 1,
            blockRemainingMin: $blockRemainingMin,
            dailyRemainingMin: $dailyRemainingMin ?? (float) Simulator::DAILY_DRIVING_NORMAL,
            crewRemainingMin: null,
            reducedRestCount: $reducedRestCount,
            weeklyDeadline: $weeklyDeadline,
            weeklyRestMinutes: $weeklyRestMinutes,
            lastLat: null,
            lastLng: null,
            endedOnRest: $endedOnRest,
            soloProgramUntil: $soloProgramUntil,
            weekDrivenMin: $weekDrivenMin,
            lastWeekDrivenMin: $lastWeekDrivenMin,
        );
    }

    /**
     * Rebuild a DriverState from the simulator's internal mutable state array.
     *
     * @param  array<string, mixed>  $state
     */
    public static function fromEngineState(
        array $state,
        int $driverCount,
        CarbonInterface $weeklyDeadline,
        int $weeklyRestMinutes,
        bool $endedOnRest = false,
    ): self {
        $coords = $state['lastCoords'] ?? null;
        $lat = is_array($coords) ? ($coords['lat'] ?? null) : null;
        $lng = is_array($coords) ? ($coords['lng'] ?? null) : null;

        if ($driverCount >= 2) {
            return new self(
                driverCount: 2,
                blockRemainingMin: (float) $state['blockRemaining'],
                dailyRemainingMin: null,
                crewRemainingMin: (float) ($state['crewRemaining'] ?? Simulator::CREW_MAX_DRIVING_MIN),
                reducedRestCount: (int) ($state['reducedRestCount'] ?? 0),
                weeklyDeadline: $weeklyDeadline,
                weeklyRestMinutes: $weeklyRestMinutes,
                lastLat: $lat,
                lastLng: $lng,
                endedOnRest: $endedOnRest,
                crewProgramUntil: isset($state['crewProgramUntil']) ? (int) $state['crewProgramUntil'] : null,
                weekDrivenMin: isset($state['weekDriven']) ? (float) $state['weekDriven'] : null,
                lastWeekDrivenMin: isset($state['lastWeekDriven']) ? (float) $state['lastWeekDriven'] : null,
                weekStartTs: isset($state['weekStartTs']) ? (int) $state['weekStartTs'] : null,
            );
        }

        return new self(
            driverCount: 1,
            blockRemainingMin: (float) $state['blockRemaining'],
            dailyRemainingMin: (float) ($state['dailyRemaining'] ?? Simulator::DAILY_DRIVING_NORMAL),
            crewRemainingMin: null,
            reducedRestCount: (int) ($state['reducedRestCount'] ?? 0),
            weeklyDeadline: $weeklyDeadline,
            weeklyRestMinutes: $weeklyRestMinutes,
            lastLat: $lat,
            lastLng: $lng,
            endedOnRest: $endedOnRest,
            soloProgramUntil: isset($state['soloProgramUntil']) ? (int) $state['soloProgramUntil'] : null,
            weekDrivenMin: isset($state['weekDriven']) ? (float) $state['weekDriven'] : null,
            lastWeekDrivenMin: isset($state['lastWeekDriven']) ? (float) $state['lastWeekDriven'] : null,
            weekStartTs: isset($state['weekStartTs']) ? (int) $state['weekStartTs'] : null,
        );
    }

    /**
     * Convert to the simulator's internal mutable state array. Per-leg reporting
     * counters are reset to zero so a leg's stats reflect only that leg.
     *
     * Mirrors the simulator's own initial driver state so a fresh state
     * produces an identical engine array.
     *
     * @return array<string, mixed>
     */
    public function toEngineState(): array
    {
        $coords = ($this->lastLat !== null && $this->lastLng !== null)
            ? ['lat' => $this->lastLat, 'lng' => $this->lastLng]
            : null;

        if ($this->driverCount >= 2) {
            return [
                'blockRemaining' => $this->blockRemainingMin,
                'crewRemaining' => (float) ($this->crewRemainingMin ?? Simulator::CREW_MAX_DRIVING_MIN),
                'totalDrivenMin' => 0,
                'breakCount' => 0,
                'crewChangeCount' => 0,
                'banWaitCount' => 0,
                // A crew normally swaps drivers instead of resting, but a driving ban of 8h or
                // more is still absorbed into a (reduced) daily rest, and that path counts it.
                // Omitting these left the counter to be created by the increment itself.
                'dailyRestCount' => 0,
                'totalRestMin' => 0,
                'reducedRestCount' => $this->reducedRestCount,
                'driver_count' => 2,
                'lastCoords' => $coords,
                'crewProgramUntil' => $this->crewProgramUntil,
                'weekDriven' => $this->weekDrivenMin,
                'lastWeekDriven' => $this->lastWeekDrivenMin,
                'weekStartTs' => $this->weekStartTs,
            ];
        }

        return [
            'blockRemaining' => $this->blockRemainingMin,
            'dailyRemaining' => $this->dailyRemainingMin ?? (float) Simulator::DAILY_DRIVING_NORMAL,
            'totalDrivenMin' => 0,
            'breakCount' => 0,
            'crewChangeCount' => 0,
            'banWaitCount' => 0,
            'dailyRestCount' => 0,
            'totalRestMin' => 0,
            'reducedRestCount' => $this->reducedRestCount,
            'driver_count' => 1,
            'lastCoords' => $coords,
            'soloProgramUntil' => $this->soloProgramUntil,
            'weekDriven' => $this->weekDrivenMin,
            'lastWeekDriven' => $this->lastWeekDrivenMin,
            'weekStartTs' => $this->weekStartTs,
        ];
    }

    /**
     * The state of the same driver after a full daily rest: block, daily driving (or the crew's
     * 18h and fresh 21h program) back to full.
     *
     * The rest is the one the simulator would have chosen ({@see dailyRestMinutes()}), so it is counted
     * the way the simulator counts it: a solo driver's 9h rest uses up one of the three reductions
     * between weekly rests, an 11h one does not, and a crew keeps no count.
     */
    public function afterDailyRest(): self
    {
        return $this->afterRest($this->driverCount < 2 && $this->dailyRestMinutes() === Simulator::DAILY_REST_REDUCED);
    }

    /**
     * The state after a daily rest that did or did not use up one of the reductions.
     */
    private function afterRest(bool $usesAReduction): self
    {
        return $this->restedWith($this->reducedRestCount + ($usesAReduction ? 1 : 0));
    }

    /**
     * The rested state with the reduced-rest counter at `$reducedRestCount`: block, day (or the crew's window) full,
     * crew and solo programs cleared, ended on a rest. Everything else is carried as it is, not through {@see toArray()},
     * which rounds the minutes and writes the deadline as text: the fixed-week driving counters too, since a rest does not end the fixed week.
     */
    private function restedWith(int $reducedRestCount): self
    {
        $isCrew = $this->driverCount >= 2;

        return new self(
            driverCount: $this->driverCount,
            blockRemainingMin: (float) Simulator::DRIVING_BLOCK_MIN,
            dailyRemainingMin: $isCrew ? null : (float) Simulator::DAILY_DRIVING_NORMAL,
            crewRemainingMin: $isCrew ? (float) Simulator::CREW_MAX_DRIVING_MIN : null,
            reducedRestCount: $reducedRestCount,
            weeklyDeadline: $this->weeklyDeadline,
            weeklyRestMinutes: $this->weeklyRestMinutes,
            lastLat: $this->lastLat,
            lastLng: $this->lastLng,
            endedOnRest: true,
            crewProgramUntil: null,
            soloProgramUntil: null,
            weekDrivenMin: $this->weekDrivenMin,
            lastWeekDrivenMin: $this->lastWeekDrivenMin,
            weekStartTs: $this->weekStartTs,
        );
    }

    /**
     * The state of the same driver after a weekly rest: everything a daily rest gives back, and the
     * reduced-rest counter back to zero, the way the simulator resets it at a weekly rest.
     *
     * The weekly deadline is left as it is: it is an absolute moment and this state does not know when the rest
     * ended. A caller that tracks the real deadline moves it itself.
     */
    public function afterWeeklyRest(): self
    {
        return $this->restedWith(0);
    }

    /**
     * The state of the driver after standing still for `$stayMin`, by the one rule the simulator applies at a
     * planned stop ({@see Simulator::restOfStay()}): rested when the stay is at least the daily rest he is due
     * (9h while he has reductions left or in a crew, 11h after), unchanged when it is shorter than 45 minutes,
     * with only the 4h30 block back to full when it is 45 minutes or more but shorter than the daily rest (day, crew
     * window and reductions as they were), and with the reduced rests given back when the stay is a whole weekly rest.
     *
     * Only a solo driver's stay of 9h to just under 11h, taken while a 9h rest is due, uses up a reduction; a full
     * 11h or more rests him without. The weekly deadline is not moved here (this state does not know when the stay
     * ends): the caller that tracks it moves it after a weekly stay.
     *
     * A planner that chains legs asks this, so the 9h / 11h choice lives in a single place.
     */
    public function afterStay(int $stayMin): self
    {
        return match (Simulator::restOfStay($stayMin, $this->reducedRestCount, $this->weeklyRestMinutes, $this->driverCount)) {
            StayRest::None => $this,
            StayRest::Break => $this->withFullBlock(),
            StayRest::Daily => $this->afterRest(false),
            StayRest::ReducedDaily => $this->afterRest(true),
            StayRest::Weekly => $this->afterWeeklyRest(),
        };
    }

    /**
     * The same state after a break of 45 minutes or more that is not a rest: the 4h30 block is full again,
     * everything else is as it was.
     */
    private function withFullBlock(): self
    {
        return new self(
            $this->driverCount, (float) Simulator::DRIVING_BLOCK_MIN, $this->dailyRemainingMin, $this->crewRemainingMin,
            $this->reducedRestCount, $this->weeklyDeadline, $this->weeklyRestMinutes, $this->lastLat, $this->lastLng,
            $this->endedOnRest, $this->crewProgramUntil, $this->soloProgramUntil,
            $this->weekDrivenMin, $this->lastWeekDrivenMin, $this->weekStartTs,
        );
    }

    /**
     * The same state with the weekly rest due at `$deadline`, whatever it had before: after a weekly rest
     * the next one falls due a work week from its end.
     */
    public function withWeeklyDeadline(CarbonInterface $deadline): self
    {
        return new self(
            $this->driverCount, $this->blockRemainingMin, $this->dailyRemainingMin, $this->crewRemainingMin,
            $this->reducedRestCount, $deadline, $this->weeklyRestMinutes, $this->lastLat, $this->lastLng,
            $this->endedOnRest, $this->crewProgramUntil, $this->soloProgramUntil,
            $this->weekDrivenMin, $this->lastWeekDrivenMin, $this->weekStartTs,
        );
    }

    /**
     * The same state with the weekly rest due at `$deadline`, when it has none of its own.
     */
    public function withWeeklyDeadlineIfMissing(CarbonInterface $deadline): self
    {
        return $this->weeklyDeadline !== null ? $this : $this->withWeeklyDeadline($deadline);
    }

    /**
     * How long the daily rest this driver would be given is, by the same rule the simulator applies:
     * the crew always rests 9h; a solo driver 9h while he has reduced rests left, 11h after.
     */
    public function dailyRestMinutes(): int
    {
        return $this->driverCount >= 2
            ? Simulator::DAILY_REST_REDUCED
            : Simulator::dailyRestFor($this->reducedRestCount);
    }

    /**
     * A short string that is the same for two states exactly when they behave the same in the simulator.
     *
     * Cheaper than hashing {@see toArray()}: a planner that keys a cache on the state asks for it tens of
     * thousands of times. The coordinates are left out on purpose, the engine never reads them for a rule.
     */
    public function fingerprint(): string
    {
        return implode('|', [
            $this->driverCount,
            $this->blockRemainingMin,
            $this->dailyRemainingMin ?? '-',
            $this->crewRemainingMin ?? '-',
            $this->reducedRestCount,
            $this->weeklyDeadline?->getTimestamp() ?? '-',
            $this->weeklyRestMinutes,
            $this->endedOnRest ? 'r' : 'm',
            $this->crewProgramUntil ?? '-',
            $this->soloProgramUntil ?? '-',
            $this->weekDrivenMin ?? '-',
            $this->lastWeekDrivenMin ?? '-',
            $this->weekStartTs ?? '-',
        ]);
    }

    /**
     * The same state with the driving block and the day cut to what a rested driver has at most (4h30 and
     * 9h; the crew's 18h): a state that came from elsewhere can never promise more than the simulator gives.
     */
    public function cappedToNormal(): self
    {
        $block = min($this->blockRemainingMin, (float) Simulator::DRIVING_BLOCK_MIN);
        $daily = $this->dailyRemainingMin === null ? null : min($this->dailyRemainingMin, (float) Simulator::DAILY_DRIVING_NORMAL);
        $crew = $this->crewRemainingMin === null ? null : min($this->crewRemainingMin, (float) Simulator::CREW_MAX_DRIVING_MIN);

        if ($block === $this->blockRemainingMin && $daily === $this->dailyRemainingMin && $crew === $this->crewRemainingMin) {
            return $this;
        }

        return new self(
            $this->driverCount, $block, $daily, $crew, $this->reducedRestCount, $this->weeklyDeadline,
            $this->weeklyRestMinutes, $this->lastLat, $this->lastLng, $this->endedOnRest, $this->crewProgramUntil,
            $this->soloProgramUntil, $this->weekDrivenMin, $this->lastWeekDrivenMin, $this->weekStartTs,
        );
    }

    /**
     * Rehydrate from {@see toArray()} output (e.g. state persisted between requests).
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $driverCount = (int) ($data['driver_count'] ?? 1);

        return new self(
            driverCount: $driverCount,
            blockRemainingMin: (float) ($data['block_remaining_min'] ?? Simulator::DRIVING_BLOCK_MIN),
            dailyRemainingMin: isset($data['daily_remaining_min'])
                ? (float) $data['daily_remaining_min']
                : ($driverCount >= 2 ? null : (float) Simulator::DAILY_DRIVING_NORMAL),
            crewRemainingMin: isset($data['crew_remaining_min'])
                ? (float) $data['crew_remaining_min']
                : ($driverCount >= 2 ? (float) Simulator::CREW_MAX_DRIVING_MIN : null),
            reducedRestCount: (int) ($data['reduced_rest_count'] ?? 0),
            weeklyDeadline: isset($data['weekly_deadline']) && $data['weekly_deadline'] !== null
                ? Carbon::parse($data['weekly_deadline'])
                : null,
            weeklyRestMinutes: (int) ($data['weekly_rest_minutes'] ?? 2700),
            lastLat: isset($data['last_lat']) ? (float) $data['last_lat'] : null,
            lastLng: isset($data['last_lng']) ? (float) $data['last_lng'] : null,
            endedOnRest: (bool) ($data['ended_on_rest'] ?? false),
            crewProgramUntil: isset($data['crew_program_until']) ? Carbon::parse($data['crew_program_until'])->getTimestamp() : null,
            soloProgramUntil: isset($data['solo_program_until']) ? Carbon::parse($data['solo_program_until'])->getTimestamp() : null,
            weekDrivenMin: isset($data['week_driven_min']) ? (float) $data['week_driven_min'] : null,
            lastWeekDrivenMin: isset($data['last_week_driven_min']) ? (float) $data['last_week_driven_min'] : null,
            weekStartTs: isset($data['week_start']) ? Carbon::parse($data['week_start'])->getTimestamp() : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'driver_count' => $this->driverCount,
            'block_remaining_min' => round($this->blockRemainingMin, 1),
            'daily_remaining_min' => $this->dailyRemainingMin !== null ? round($this->dailyRemainingMin, 1) : null,
            'crew_remaining_min' => $this->crewRemainingMin !== null ? round($this->crewRemainingMin, 1) : null,
            'reduced_rest_count' => $this->reducedRestCount,
            'weekly_deadline' => $this->weeklyDeadline?->toIso8601String(),
            'weekly_rest_minutes' => $this->weeklyRestMinutes,
            'last_lat' => $this->lastLat,
            'last_lng' => $this->lastLng,
            'ended_on_rest' => $this->endedOnRest,
            'crew_program_until' => $this->crewProgramUntil !== null ? Carbon::createFromTimestamp($this->crewProgramUntil)->toIso8601String() : null,
            'solo_program_until' => $this->soloProgramUntil !== null ? Carbon::createFromTimestamp($this->soloProgramUntil)->toIso8601String() : null,
            'week_driven_min' => $this->weekDrivenMin !== null ? round($this->weekDrivenMin, 1) : null,
            'last_week_driven_min' => $this->lastWeekDrivenMin !== null ? round($this->lastWeekDrivenMin, 1) : null,
            'week_start' => $this->weekStartTs !== null ? Carbon::createFromTimestampUTC($this->weekStartTs)->toIso8601String() : null,
        ];
    }
}
