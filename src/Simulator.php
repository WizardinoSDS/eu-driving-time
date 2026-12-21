<?php

namespace EuDrivingTime;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * EU 561/2006 driving-time simulator: unified ETA (forward) and ETD (backward) engine.
 *
 * Walks a list of {@see RoutePoint}s applying:
 *  - EU 561/2006 tachograph rules (driving blocks, breaks, daily/weekly rests)
 *  - Country-specific driving bans (Sunday, holiday, night restrictions)
 *  - Single driver and crew (2-driver) modes
 *
 * Both directions share the same rule engine; only the time direction and the order in which
 * points are traversed differ. All durations are in minutes.
 *
 * Speed: iterates the points directly (O(n)). Ban lookups are O(1) through a country index with
 * pre-computed integer timestamps. The tachograph state is a plain mutable array to avoid object overhead.
 */
class Simulator
{
    // ─── EU 561/2006 tachograph rules (minutes) ──────────────────────

    public const DRIVING_BLOCK_MIN = 270;       // 4.5h max continuous driving

    public const BREAK_45_MIN = 45;             // Minimum break after a 4.5h block

    public const DAILY_DRIVING_NORMAL = 540;    // 9h daily driving

    public const DAILY_DRIVING_EXTENDED = 600;  // 10h daily (max 2x/week)

    public const DAILY_REST_NORMAL = 660;       // 11h daily rest

    public const DAILY_REST_REDUCED = 540;      // 9h reduced daily rest (max 3x between weekly rests)

    public const MAX_REDUCED_DAILY_RESTS = 3;

    public const WEEKLY_REST_NORMAL = 2700;     // 45h weekly rest

    public const WEEKLY_REST_REDUCED = 1440;    // 24h reduced weekly rest

    public const SMART_PAUSE_THRESHOLD_H = 8;   // A forced stop of 8h or more counts as a daily rest

    // ─── Crew mode ────────────────────────────────────────────────────

    public const CREW_WINDOW_H = 30;

    public const CREW_MAX_DRIVING_MIN = 1080;   // 18h max driving in a 30h window

    /**
     * The crew program: 21h out of 30, counted from the end of the rest. Everything the crew spends
     * time on (ramp, ban, driver swap), not just driving, counts against it: with 5h already spent at the
     * ramp, at most 16h of driving remain, however much each driver still has on the tachograph.
     */
    public const CREW_PROGRAM_MIN = 1260;

    public const CREW_CHANGE_PAUSE_MIN = 5;     // 5 min driver swap pause every 4.5h block

    // ─── Solo daily program (561/2006 art. 8(2)) ─────────────────────

    /**
     * The 24h window in which a solo driver must start the daily rest, counted from the end of the one before.
     */
    public const DAILY_WINDOW_MIN = 1440;

    /**
     * The longest solo program: 15h, when a reduced 9h rest follows (24h - 9h). After the third reduction an 11h rest
     * follows, so the program is 13h ({@see soloProgramFor()}). Everything the driver spends time on (ramp, ban,
     * breaks) counts against it, as against {@see CREW_PROGRAM_MIN}: a day of 9h driving does not guarantee the
     * rest starts in time.
     */
    public const SOLO_PROGRAM_MAX_MIN = 900;

    public const WEEKLY_WORK_LIMIT_MIN = 8640;  // 6 x 24h = 144h max between weekly rests (EU 561/2006)

    // ─── Fixed week (561/2006 art. 6): reported only, moves nothing ─────

    /**
     * 56h of driving in a fixed week (Monday 00:00 UTC to Sunday 24:00 UTC). The simulator does not stop driving at it:
     * {@see weeklyLimitIn()} only says when it would be exceeded, once the itinerary is done.
     */
    public const WEEKLY_DRIVING_MAX_MIN = 3360;

    /**
     * 90h of driving in two consecutive fixed weeks; in {@see weekDrivingHeadroom()} it applies to the pair of
     * last week and the current one.
     */
    public const FORTNIGHT_DRIVING_MAX_MIN = 5400;

    public const WEEK_SECONDS = 604800;

    /**
     * Below this (3 seconds) a drive does not appear in the itinerary, see {@see absorbTinyDrives()}.
     */
    public const MIN_DRIVE_EVENT_MIN = 0.05;

    /**
     * The daily rest the simulator picks for a driver who has already taken this many reduced rests
     * between two weekly rests: 9h while he has reductions left, 11h after the third. A single rule,
     * also read by anyone who needs to know how long the rest would be without consuming it.
     */
    public static function dailyRestFor(int $reducedRestCount): int
    {
        return $reducedRestCount < self::MAX_REDUCED_DAILY_RESTS ? self::DAILY_REST_REDUCED : self::DAILY_REST_NORMAL;
    }

    /**
     * The solo driver's daily program, in minutes: the 24h window minus the rest that follows. 15h while he has
     * reductions left (a 9h rest follows), 13h after the third (an 11h rest follows).
     */
    public static function soloProgramFor(int $reducedRestCount): int
    {
        return self::DAILY_WINDOW_MIN - self::dailyRestFor($reducedRestCount);
    }

    /**
     * Simulate ETA — forward from a current position to the route destination.
     *
     * Points need not arrive sorted: they are ordered by `sequence` first.
     *
     * @param  list<RoutePoint>  $points  Route points; those with a sequence below `$startSequence` are skipped
     * @param  int  $startSequence  Sequence of the point nearest to the current position
     * @param  CarbonInterface  $now  Current datetime (simulation start); the result keeps its timezone
     * @param  array<string, array<int, array{start: CarbonInterface, end: CarbonInterface}>>  $bansByCountry  Bans keyed by ISO country code (case-insensitive)
     * @param  int  $driverCount  1 = solo, 2 = crew
     * @param  int  $initialBlockMinutes  Remaining minutes in current driving block (default: 270)
     * @param  int  $initialDailyMinutes  Remaining driving minutes today (default: 540); 0 = the day is used up, the simulation starts with the daily rest
     * @param  int  $weeklyRestMinutes  Length of the weekly rest to take when one falls due (default: 45h)
     * @param  CarbonInterface|null  $workWeekStart  End of the driver's last weekly rest; null = the week starts at `$now`
     * @param  CarbonInterface|null  $restingSince  When the rest the driver is in right now began, if he is resting
     * @param  array<int, array{after_sequence: int, minutes: int, type: string, stop_id?: int, stop_sequence?: int}>  $stopovers
     *                                                                                                                           Stops along the way: after the point `after_sequence` the truck stands still for `minutes` (ramp, loading, ...)
     * @param  int|null  $crewDriveMinutes  Crew: combined driving left today for both drivers; null = derived from `$initialDailyMinutes`
     * @param  int|null  $crewProgramMinutes  Crew: what is left of the 21h program; null = the full program from the first move
     * @param  int|null  $soloProgramMinutes  Solo: what is left of the 13/15h program, cut to 0–{@see SOLO_PROGRAM_MAX_MIN}; null = the full program from the first move
     * @param  int|null  $weekDrivenMinutes  The driver's driving in the fixed week of `$now` (for a crew, the one with the smaller headroom); null = 0. Informational only: it goes into `weekly_limit_at`, never into the ETA
     * @param  int|null  $lastWeekDrivenMinutes  The same driver's driving in the fixed week before it; null = 0
     * @return array{eta: CarbonInterface, itinerary: array, stats: array}
     */
    public function simulateEta(
        array $points,
        int $startSequence,
        CarbonInterface $now,
        array $bansByCountry = [],
        int $driverCount = 1,
        int $initialBlockMinutes = 270,
        int $initialDailyMinutes = 540,
        int $weeklyRestMinutes = 2700,
        ?CarbonInterface $workWeekStart = null,
        ?CarbonInterface $restingSince = null,
        array $stopovers = [],
        ?int $crewDriveMinutes = null,
        ?int $crewProgramMinutes = null,
        ?int $soloProgramMinutes = null,
        ?int $weekDrivenMinutes = null,
        ?int $lastWeekDrivenMinutes = null,
    ): array {
        $remaining = array_values(array_filter(
            $this->sortedBySequence($points),
            fn (RoutePoint $row): bool => $row->sequence >= $startSequence,
        ));

        if ($remaining === []) {
            return [
                'eta' => $now->copy(),
                'itinerary' => [],
                'stats' => $this->emptyStats($driverCount, $initialBlockMinutes, $initialDailyMinutes, $crewDriveMinutes) + self::weeklyLimitStats(null),
            ];
        }

        $state = $this->initDriverState($driverCount, $initialBlockMinutes, $initialDailyMinutes);
        $clock = $now->copy();
        $itinerary = [];

        if ($driverCount >= 2) {
            if ($crewDriveMinutes !== null) {
                $state['crewRemaining'] = max(0, min($crewDriveMinutes, self::CREW_MAX_DRIVING_MIN));
            }

            $state['crewProgramUntil'] = $crewProgramMinutes !== null
                ? $clock->copy()->addMinutes(max(0, min($crewProgramMinutes, self::CREW_PROGRAM_MIN)))->getTimestamp()
                : null;
        } else {
            $state['soloProgramUntil'] = $soloProgramMinutes !== null
                ? $clock->copy()->addMinutes(max(0, min($soloProgramMinutes, self::SOLO_PROGRAM_MAX_MIN)))->getTimestamp()
                : null;
        }

        // Pre-compute integer timestamps for all ban boundaries — avoids repeated Carbon
        // comparisons in handleBans/capAtNextBan which dominate the hot loop.
        $bansTs = $this->precomputeBans($bansByCountry);

        // Resolve the weekly-rest deadline and take any overdue rest before driving.
        $weeklyDeadline = $this->initWeeklyRest(
            $clock, $workWeekStart, null, $weeklyRestMinutes, $itinerary, $state, $driverCount, $restingSince
        );

        $clock = $this->restBeforeDriving($clock, $restingSince, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

        $result = $this->runForward(
            $remaining, $clock, $bansTs, $state, $weeklyDeadline, $weeklyRestMinutes, $driverCount, $itinerary, false, $stopovers
        );

        $weekly = self::weeklyLimitIn(
            $result['itinerary'],
            $driverCount,
            (float) ($weekDrivenMinutes ?? 0),
            (float) ($lastWeekDrivenMinutes ?? 0),
            self::fixedWeekStart($now->getTimestamp()),
        );

        return [
            'eta' => $result['clock'],
            'itinerary' => $result['itinerary'],
            'stats' => $this->forwardStats($result['state'], $driverCount) + self::weeklyLimitStats($weekly),
        ];
    }

    /**
     * Simulate a single leg (origin → destination) carrying tachograph state.
     *
     * Additive companion to {@see simulateEta}: instead of a fresh driver at a
     * route start, it resumes from an arbitrary {@see DriverState} and returns the
     * state the driver exits with, so a planner can chain consecutive legs. Uses
     * the exact same forward rule engine ({@see runForward}) as simulateEta.
     *
     * Pure and stateless: the caller supplies the leg's points (obtaining or slicing
     * them is a higher-level concern). The caller is responsible for thinning dense
     * routes and should slice legs from the SAME route the whole-route ETA uses, so
     * chained legs stay comparable to it.
     *
     * @param  list<RoutePoint>  $points  Points of this leg; ordered by `sequence` before use
     * @param  CarbonInterface  $departAt  When driving on this leg begins
     * @param  DriverState  $entryState  Driver state at the start of the leg
     * @param  array<string, array<int, array{start: CarbonInterface, end: CarbonInterface}>>  $bansByCountry
     * @param  CarbonInterface|null  $workWeekStart  Used only when the entry state carries no weekly deadline
     */
    public function simulateLeg(
        array $points,
        CarbonInterface $departAt,
        DriverState $entryState,
        array $bansByCountry = [],
        ?CarbonInterface $workWeekStart = null,
    ): LegResult {
        $remaining = $this->sortedBySequence($points);

        if ($remaining === []) {
            return LegResult::empty($departAt, $entryState);
        }

        $driverCount = $entryState->driverCount;
        $state = $entryState->toEngineState();
        $clock = $departAt->copy();
        $itinerary = [];
        $bansTs = $this->precomputeBans($bansByCountry);
        $weeklyRestMinutes = $entryState->weeklyRestMinutes;

        // Same deadline resolution + overdue-rest handling as simulateEta; a carried
        // deadline (chained leg) short-circuits the fresh work-week derivation.
        $weeklyDeadline = $this->initWeeklyRest(
            $clock, $workWeekStart, $entryState->weeklyDeadline?->copy(), $weeklyRestMinutes,
            $itinerary, $state, $driverCount
        );

        // A driver who ended the previous leg on a rest must not have an entry ban
        // re-converted into a fresh rest — the whole-route run would suppress it.
        $enteredRested = $itinerary === [] && $entryState->endedOnRest;

        $result = $this->runForward(
            $remaining, $clock, $bansTs, $state, $weeklyDeadline, $weeklyRestMinutes, $driverCount, $itinerary, $enteredRested
        );

        $itin = $result['itinerary'];
        $last = end($itin);
        $endedOnRest = is_array($last) && in_array(
            $last['type'] ?? '', ['daily_rest', 'smart_daily_rest', 'weekly_rest', 'crew_rest'], true
        );

        $figuresGiven = $entryState->weekDrivenMin !== null || $entryState->lastWeekDrivenMin !== null;
        $weekly = self::weeklyLimitIn(
            $itin,
            $driverCount,
            (float) ($entryState->weekDrivenMin ?? 0.0),
            (float) ($entryState->lastWeekDrivenMin ?? 0.0),
            $entryState->weekStartTs ?? self::fixedWeekStart($departAt->getTimestamp()),
        );

        unset($result['state']['weekDriven'], $result['state']['lastWeekDriven'], $result['state']['weekStartTs']);
        if ($figuresGiven) {
            $rolled = self::rolledWeek(
                $weekly['week_driven_min'],
                $weekly['last_week_driven_min'],
                $weekly['week_start_ts'],
                self::fixedWeekStart($result['clock']->getTimestamp()),
            );
            $result['state']['weekDriven'] = $rolled['week_driven_min'];
            $result['state']['lastWeekDriven'] = $rolled['last_week_driven_min'];
            $result['state']['weekStartTs'] = $rolled['week_start_ts'];
        }

        return LegResult::make(
            departure: $departAt->copy(),
            arrival: $result['clock'],
            itinerary: $result['itinerary'],
            stats: $this->forwardStats($result['state'], $driverCount) + self::weeklyLimitStats($weekly),
            exitState: DriverState::fromEngineState(
                $result['state'], $driverCount, $result['weeklyDeadline'], $weeklyRestMinutes, $endedOnRest
            ),
        );
    }

    /**
     * Order points by `sequence`. The sort is stable, so points sharing a sequence keep their input order.
     *
     * @param  list<RoutePoint>  $points
     * @return list<RoutePoint>
     */
    private function sortedBySequence(array $points): array
    {
        $sorted = $points;
        usort($sorted, fn (RoutePoint $a, RoutePoint $b): int => $a->sequence <=> $b->sequence);

        return $sorted;
    }

    /**
     * Upper-case the country keys of a bans array, so `'de'` and `'DE'` hit the same bans
     * (route points carry upper-case codes). Bans filed under spellings of the same country are merged,
     * in the order given: the ordering by start is done by {@see precomputeBans()}.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $bansByCountry
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function normalizeBanCountryKeys(array $bansByCountry): array
    {
        $normalized = [];

        foreach ($bansByCountry as $country => $bans) {
            $key = strtoupper(trim((string) $country));
            $normalized[$key] = array_merge($normalized[$key] ?? [], array_values($bans));
        }

        return $normalized;
    }

    /**
     * Pre-index driving bans by country with integer timestamps for O(1) lookups.
     *
     * Each edge is read once ({@see CarbonInterface::$timestamp} is costly), and a country's list is sorted by
     * `start_ts` only when it is not already in start order. The sort is stable: bans with the same start keep the
     * order they came in. The lookups in {@see resolveOneBan()} and {@see capAtNextBan()} rely on this order.
     *
     * @param  array<string, array<int, array{start: CarbonInterface, end: CarbonInterface}>>  $bansByCountry
     * @return array<string, list<array<string, mixed>>>
     */
    private function precomputeBans(array $bansByCountry): array
    {
        $bansTs = [];
        foreach ($this->normalizeBanCountryKeys($bansByCountry) as $country => $bans) {
            $rows = [];
            $inOrder = true;
            $previousStartTs = null;

            foreach ($bans as $ban) {
                $startTs = $ban['start']->timestamp;
                if ($previousStartTs !== null && $startTs < $previousStartTs) {
                    $inOrder = false;
                }
                $previousStartTs = $startTs;

                $rows[] = [
                    'start_ts' => $startTs,
                    'end_ts' => $ban['end']->timestamp,
                    'scope_type' => $ban['scope_type'] ?? null,
                    'bounding_box' => $ban['bounding_box'] ?? null,
                    'start' => $ban['start'],  // keep Carbon refs for the rare case we need them
                    'end' => $ban['end'],
                ];
            }

            if (! $inOrder) {
                usort($rows, fn (array $a, array $b): int => $a['start_ts'] <=> $b['start_ts']);
            }

            if ($rows !== []) {
                $bansTs[$country] = $rows;
            }
        }

        return $bansTs;
    }

    /**
     * Resolve the effective weekly-rest deadline and settle a rest already due when the
     * simulation starts. Shared by {@see simulateEta} and {@see simulateLeg}.
     *
     * A driver whose week is unknown starts it at the simulation start: assuming a calendar
     * Monday gave a rested driver leaving on a Sunday a 45h rest before his first metre.
     *
     * A deadline already behind the clock is taken at that deadline, the latest legal moment,
     * but only the part still running at the clock enters the itinerary. A rest that ended
     * before the clock has happened; drawing it from the deadline put phases before departure.
     *
     * @param  CarbonInterface  $clock  Simulation start — moved to the end of a rest still running
     * @param  CarbonInterface|null  $workWeekStart  End of the driver's last weekly rest, when known
     * @param  CarbonInterface|null  $carriedDeadline  A deadline carried from a prior leg
     * @param  CarbonInterface|null  $restingSince  When the rest the driver is in right now began
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function initWeeklyRest(
        CarbonInterface &$clock,
        ?CarbonInterface $workWeekStart,
        ?CarbonInterface $carriedDeadline,
        int $weeklyRestMinutes,
        array &$itinerary,
        array &$state,
        int $driverCount,
        ?CarbonInterface $restingSince = null,
    ): CarbonInterface {
        $state['weeklyRestCount'] = 0;

        $deadline = $carriedDeadline
            ?? ($workWeekStart ?? $clock)->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);

        /* A rest already running is the weekly rest when it spans the deadline — still resting
           now that the deadline has passed, or a deadline that falls before even a daily rest
           could end, so he cannot drive again before it. It runs from when it began, not from the
           deadline: a driver who had been parked at the customer since Saturday
           afternoon, with the deadline on Sunday 04:34, and starting the 45 h there put the delivery
           at Tuesday 01:34, more than ten hours past the delivery window, for a lorry that would make
           Monday easily. */
        if ($restingSince !== null
            && $restingSince->lt($clock)
            && $deadline->lte($clock->copy()->max($restingSince->copy()->addMinutes(self::DAILY_REST_NORMAL)))) {
            $restEnd = $restingSince->copy()->addMinutes($weeklyRestMinutes);

            if ($restEnd->greaterThan($clock)) {
                $minutes = (int) $clock->diffInMinutes($restEnd);
                $itinerary[] = [
                    'type' => 'weekly_rest',
                    'start' => $clock->copy(),
                    'end' => $restEnd->copy(),
                    'duration_min' => $minutes,
                    'country' => null,
                    'coords' => $state['lastCoords'] ?? null,
                    'note' => 'Weekly rest in progress since '.$restingSince->toIso8601String(),
                ];
                $state['weeklyRestCount']++;
                $state['totalRestMin'] += $minutes;
                $state['breakCount']++;
                $clock = $restEnd->copy();
            }

            $this->resetTachographLimits($state, $driverCount);
            $state['reducedRestCount'] = 0;
            $deadline = $restEnd->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);
        }

        while ($clock->greaterThanOrEqualTo($deadline)) {
            $restEnd = $deadline->copy()->addMinutes($weeklyRestMinutes);

            if ($restEnd->greaterThan($clock)) {
                $minutes = (int) $clock->diffInMinutes($restEnd);
                $itinerary[] = [
                    'type' => 'weekly_rest',
                    'start' => $clock->copy(),
                    'end' => $restEnd->copy(),
                    'duration_min' => $minutes,
                    'country' => null,
                    'coords' => $state['lastCoords'] ?? null,
                    'note' => 'Mandatory weekly rest (EU 561/2006)',
                ];
                $state['weeklyRestCount']++;
                $state['totalRestMin'] += $minutes;
                $state['breakCount']++;
                $clock = $restEnd->copy();
            }

            $this->resetTachographLimits($state, $driverCount);
            $state['reducedRestCount'] = 0;
            $deadline = $restEnd->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);
        }

        return $deadline;
    }

    /**
     * Build the forward-simulation stats block from the engine's final state.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function forwardStats(array $state, int $driverCount): array
    {
        return [
            'total_driving_min' => $state['totalDrivenMin'],
            'break_count' => $state['breakCount'],
            'crew_change_count' => $state['crewChangeCount'] ?? 0,
            'ban_wait_count' => $state['banWaitCount'],
            'daily_rest_count' => $state['dailyRestCount'] ?? 0,
            'weekly_rest_count' => $state['weeklyRestCount'] ?? 0,
            'total_rest_min' => $state['totalRestMin'],
            'driver_count' => $driverCount,
            'final_block_remaining_min' => $driverCount < 2
                ? round($state['blockRemaining'], 1)
                : null,
            'final_daily_remaining_min' => $driverCount < 2
                ? round($state['dailyRemaining'], 1)
                : round($state['crewRemaining'], 1),
        ];
    }

    /**
     * Shared forward tachograph rule engine — the hot loop used by both
     * {@see simulateEta} and {@see simulateLeg}.
     *
     * Walks the (already-sliced) breakdown from $clock applying driving blocks,
     * breaks, daily/weekly rests and country bans on the passed-in mutable state.
     *
     * @param  list<RoutePoint>  $remaining  Points to drive, ordered by sequence
     * @param  array<string, mixed>  $state  Initialized driver state (mutated locally)
     * @param  array<string, array<int, array<string, mixed>>>  $bansTs  Pre-indexed bans
     * @param  array  $itinerary  Seed itinerary (e.g. a pre-loop overdue rest)
     * @param  array<int, array{after_sequence: int, minutes: int, type: string, stop_id?: int, stop_sequence?: int, until?: string, resets_crew?: bool, note?: string}>  $stopovers
     *                                                                                                                                                                              Stops along the way, see {@see stopoversAt()}
     * @return array{clock: CarbonInterface, itinerary: array, state: array, weeklyDeadline: CarbonInterface}
     */
    private function runForward(
        array $remaining,
        CarbonInterface $clock,
        array $bansTs,
        array $state,
        CarbonInterface $weeklyDeadline,
        int $weeklyRestMinutes,
        int $driverCount,
        array $itinerary = [],
        bool $enteredRested = false,
        array $stopovers = [],
    ): array {
        $prevCountry = null;
        $stopovers = $this->pendingStopovers($stopovers, $remaining);

        foreach ($remaining as $row) {
            $country = $row->countryCode ?: ($prevCountry ?? '??');
            $deltaMin = max(0, $row->minutesFromPrevious);
            $countryChanged = $country !== $prevCountry;
            $prevCountry = $country;

            // Only re-check bans on country change — inner while loop handles advancing-time checks.
            // This avoids ~50% of all handleBans calls (the per-segment ones where nothing changed).
            if ($countryChanged) {
                $clock = $this->handleBans('fwd', $clock, $country, $bansTs, $itinerary, $state, $driverCount,
                    $row->lat, $row->lng, $weeklyRestMinutes, $weeklyDeadline, $enteredRested);
            }

            // After ban handling, check if we crossed the weekly rest deadline
            $clock = $this->enforceWeeklyRest($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

            if ($deltaMin <= 0) {
                $clock = $this->stopoversAt($row, $stopovers, $clock, $itinerary, $state, $weeklyDeadline, $weeklyRestMinutes, $driverCount);

                continue;
            }

            $toDrive = $deltaMin;

            while ($toDrive > 0.0001) {
                // Re-check bans (clock advances, so bans may activate/deactivate)
                $clock = $this->handleBans('fwd', $clock, $country, $bansTs, $itinerary, $state, $driverCount,
                    $row->lat, $row->lng, $weeklyRestMinutes, $weeklyDeadline, $enteredRested);

                // Check weekly rest deadline after ban handling (covers `continue` restarts too)
                $clock = $this->enforceWeeklyRest($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

                // Determine how much we can drive in this chunk
                $maxChunk = $toDrive;
                $programLeft = INF;
                if ($driverCount < 2) {
                    $programLeft = $this->soloProgramLeft($state, $clock);
                    $maxChunk = min($maxChunk, $state['blockRemaining'], $state['dailyRemaining'], $programLeft);
                } else {
                    $programLeft = $this->crewProgramLeft($state, $clock);
                    $maxChunk = min($maxChunk, $state['blockRemaining'], $state['crewRemaining'], $programLeft);
                }

                // Also cap at next ban start in this country
                $maxChunk = $this->capAtNextBan('fwd', $clock, $maxChunk, $country, $bansTs,
                    $row->lat, $row->lng);

                // If a tachograph limit stops us from driving, handle it
                if ($maxChunk < 0.0001) {
                    // Figure out which limit is exhausted and insert the appropriate break/rest

                    // Crew out of driving time or out of program: the 9h rest comes before the driver swap.
                    if ($driverCount >= 2 && ($state['crewRemaining'] < 0.0001 || $programLeft < 0.0001)) {
                        $restMin = self::DAILY_REST_REDUCED;

                        // As for a solo driver: when the weekly deadline falls inside the rest, it is the weekly rest.
                        if ($clock->copy()->addMinutes($restMin)->greaterThanOrEqualTo($weeklyDeadline)) {
                            $clock = $this->weeklyRestNow($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

                            continue;
                        }

                        $clock = $this->insertBreak('fwd', $clock, $restMin, 'crew_rest', $itinerary, $state);
                        $this->resetTachographLimits($state, $driverCount);
                        $state['breakCount']++;
                        $state['totalRestMin'] += $restMin;

                        continue;
                    }

                    // Crew mode: 5-min driver swap when block is exhausted
                    if ($driverCount >= 2 && $state['blockRemaining'] < 0.0001) {
                        $clock = $this->insertBreak('fwd', $clock, self::CREW_CHANGE_PAUSE_MIN, 'crew_change', $itinerary, $state);
                        $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
                        $state['crewChangeCount'] = ($state['crewChangeCount'] ?? 0) + 1;
                        $state['totalRestMin'] += self::CREW_CHANGE_PAUSE_MIN;

                        continue;
                    }

                    /* The day or the program is used up: the daily rest comes before the block, with the same 9h / 11h choice.
                       A program that ended in the middle of a stop puts the same rest, once, right after it. */
                    if ($driverCount < 2 && ($state['dailyRemaining'] < 0.0001 || $programLeft < 0.0001)) {
                        $restMin = $this->dailyRestMinutes($state);
                        // If weekly deadline falls within this rest window, go directly to weekly rest
                        if ($clock->copy()->addMinutes($restMin)->greaterThanOrEqualTo($weeklyDeadline)) {
                            $clock = $this->weeklyRestNow($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

                            continue;
                        }
                        $clock = $this->insertBreak('fwd', $clock, $restMin, 'daily_rest', $itinerary, $state);
                        $this->resetTachographLimits($state, $driverCount);
                        $state['breakCount']++;
                        $state['dailyRestCount']++;
                        $state['totalRestMin'] += $restMin;

                        continue;
                    }
                    if ($driverCount < 2 && $state['blockRemaining'] < 0.0001) {
                        $clock = $this->insertBreak('fwd', $clock, self::BREAK_45_MIN, 'break_45min', $itinerary, $state);
                        $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
                        $state['breakCount']++;
                        $state['totalRestMin'] += self::BREAK_45_MIN;

                        continue;
                    }
                    // If we get here, maxChunk is 0 for another reason (ban cap?) — skip
                    break;
                }

                $chunkEnd = $clock->copy()->addMinutes($maxChunk);

                if ($maxChunk > 0) {
                    $coords = ['lat' => $row->lat, 'lng' => $row->lng];
                    $state['lastCoords'] = $coords;

                    $itinerary[] = [
                        'type' => 'drive',
                        'start' => $clock->copy(),
                        'end' => $chunkEnd->copy(),
                        'duration_min' => round($maxChunk, 1),
                        'country' => $country,
                        'coords' => $coords,
                        'note' => null,
                    ];

                    if ($driverCount < 2) {
                        $state['blockRemaining'] -= $maxChunk;
                        $state['dailyRemaining'] -= $maxChunk;
                    } else {
                        $state['blockRemaining'] -= $maxChunk;
                        $state['crewRemaining'] -= $maxChunk;
                    }
                    $state['totalDrivenMin'] += $maxChunk;
                }

                $clock = $chunkEnd;
                $toDrive -= $maxChunk;

                // After each driving chunk, check weekly rest deadline
                if ($toDrive > 0.0001) {
                    $clock = $this->enforceWeeklyRest($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);
                }
            }

            // Segment fully consumed — also check deadline here (when $toDrive hit 0)
            $clock = $this->enforceWeeklyRest($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

            $clock = $this->stopoversAt($row, $stopovers, $clock, $itinerary, $state, $weeklyDeadline, $weeklyRestMinutes, $driverCount);
        }

        // ── Weekly rest enforcement (final safety net) ──
        $clock = $this->enforceWeeklyRest($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);

        // Merge consecutive drive segments for cleaner itinerary
        $itinerary = $this->mergeConsecutiveDrives($itinerary);

        return [
            'clock' => $clock,
            'itinerary' => $itinerary,
            'state' => $state,
            'weeklyDeadline' => $weeklyDeadline,
        ];
    }

    /**
     * The stops still ahead on the simulated stretch, in the order the truck meets them.
     *
     * A stop whose row lies before the first remaining row has already been passed: the truck is
     * beyond it, so it no longer waits there. A stop with no minutes holds nobody up.
     *
     * @param  array<int, array{after_sequence: int, minutes: int, type: string, stop_id?: int, stop_sequence?: int, until?: string, resets_crew?: bool, note?: string}>  $stopovers
     * @return list<array{after_sequence: int, minutes: int, type: string, stop_id?: int, stop_sequence?: int, until?: string, resets_crew?: bool, note?: string}>
     */
    private function pendingStopovers(array $stopovers, array $remaining): array
    {
        $first = $remaining[0] ?? null;

        if ($stopovers === [] || $first === null) {
            return [];
        }

        $pending = array_values(array_filter(
            $stopovers,
            fn (array $stop): bool => ((int) $stop['minutes'] > 0 || isset($stop['until'])) && (int) $stop['after_sequence'] >= (int) $first->sequence,
        ));

        usort($pending, fn (array $a, array $b): int => [(int) $a['after_sequence'], (int) ($a['stop_sequence'] ?? 0)] <=> [(int) $b['after_sequence'], (int) ($b['stop_sequence'] ?? 0)]);

        return $pending;
    }

    /**
     * Waits at the stops reached after driving the given row.
     *
     * Handling is not driving: the clock runs and the day's driving stays as it was.
     * The stop's own row may be missing once the route has been thinned, so the stop is taken at the
     * first row from there on; arrival at the stop stays before it, not after.
     *
     * A train or ferry crossing is a stop with `until`: the clock runs to the later of the end of the
     * minutes and `until`, and the stay is counted on that stretched duration, not on `minutes`.
     *
     * The rule for a stay is in one place, decided by {@see restOfStay()} (the same as in
     * {@see DriverState::afterStay()}): any stay of 45 minutes or more (ramp, wait, ferry, `until`) resets the
     * 4h30 block; a whole or reduced daily rest refills the day too, a reduced one uses up a reduction, and one of
     * the weekly rest's length is the weekly rest. That gives the reductions back and moves the deadline to its end
     * + 144h before {@see enforceWeeklyRest()}: a 45h stop across the deadline does not call for another rest
     * after it, and one that did not reach it moves it. It does not raise `weeklyRestCount`, which counts only the
     * rests the simulator inserts.
     *
     * With `resets_crew` the trailer leaves on another truck, so the crew here starts from zero after it:
     * daily limits, reduced rests and the weekly deadline, which runs from the end of the crossing. The deadline is
     * the caller's, not a copy: the weekly rest inserted by an ordinary stop moves it too, so the next rows do not
     * ask for another one on the old deadline.
     *
     * @param  list<array{after_sequence: int, minutes: int, type: string, stop_id?: int, stop_sequence?: int, until?: string, resets_crew?: bool, note?: string}>  $stopovers  Consumed in place (each handled stop is removed from the list)
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function stopoversAt(
        RoutePoint $row,
        array &$stopovers,
        CarbonInterface $clock,
        array &$itinerary,
        array &$state,
        CarbonInterface &$weeklyDeadline,
        int $weeklyRestMinutes,
        int $driverCount,
    ): CarbonInterface {
        while ($stopovers !== [] && (int) $stopovers[0]['after_sequence'] <= (int) $row->sequence) {
            $stop = array_shift($stopovers);
            $end = $clock->copy()->addMinutes((int) $stop['minutes']);

            $duration = (int) $stop['minutes'];

            if (isset($stop['until'])) {
                $end = $end->max(Carbon::parse($stop['until'])->setTimezone($clock->getTimezone()));
                $duration = (int) round(($end->getTimestamp() - $clock->getTimestamp()) / 60);
            }

            $itinerary[] = [
                'type' => $stop['type'],
                'start' => $clock->copy(),
                'end' => $end->copy(),
                'duration_min' => $duration,
                'stop_id' => isset($stop['stop_id']) ? (int) $stop['stop_id'] : null,
                'stop_sequence' => isset($stop['stop_sequence']) ? (int) $stop['stop_sequence'] : null,
                'country' => null,
                'coords' => ['lat' => $row->lat, 'lng' => $row->lng],
                'note' => $stop['note'] ?? 'Stop handling',
            ];

            $stayRest = self::restOfStay($duration, (int) $state['reducedRestCount'], $weeklyRestMinutes, $driverCount);
            $state['stayRestEndTs'] = in_array($stayRest, [StayRest::Daily, StayRest::ReducedDaily, StayRest::Weekly], true)
                ? $end->timestamp
                : null;

            switch ($stayRest) {
                case StayRest::None:
                    break;
                case StayRest::Break:
                    $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
                    break;
                case StayRest::Daily:
                    $this->resetTachographLimits($state, $driverCount);
                    break;
                case StayRest::ReducedDaily:
                    $this->resetTachographLimits($state, $driverCount);
                    $this->countReducedRest($state);
                    break;
                case StayRest::Weekly:
                    $this->resetTachographLimits($state, $driverCount);
                    $state['reducedRestCount'] = 0;
                    $weeklyDeadline = $end->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);
                    break;
            }

            if (! empty($stop['resets_crew'])) {
                $this->resetTachographLimits($state, $driverCount);
                $state['reducedRestCount'] = 0;
                $weeklyDeadline = $end->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);
            }

            $clock = $this->enforceWeeklyRest($end, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);
        }

        return $clock;
    }

    /**
     * The one rule for "the stop is a rest", read by the simulator ({@see stopoversAt()}) and by
     * {@see DriverState::afterStay()}.
     *
     * A stay as long as a weekly rest is the weekly rest. Otherwise the daily rest due is 9h for a crew, and for a
     * solo driver while he has reductions left ({@see dailyRestFor()}), 11h after the third: a stay of at least that
     * refills the day. Only a solo driver, only with a 9h rest due and only under 11h uses up a reduction; a stay of
     * 11h or more, or a crew's, uses up nothing. A stay under the daily rest due but of at least 45 minutes is just
     * the 45 minute break ({@see StayRest::Break}): the 4h30 block starts from zero, everything else stays. Under 45
     * minutes nothing changes.
     */
    public static function restOfStay(int $stayMin, int $reducedRestCount, int $weeklyRestMinutes, int $driverCount): StayRest
    {
        if ($stayMin >= $weeklyRestMinutes) {
            return StayRest::Weekly;
        }

        $due = $driverCount >= 2 ? self::DAILY_REST_REDUCED : self::dailyRestFor($reducedRestCount);

        if ($stayMin < self::BREAK_45_MIN) {
            return StayRest::None;
        }

        if ($stayMin < $due) {
            return StayRest::Break;
        }

        return $driverCount < 2 && $due === self::DAILY_REST_REDUCED && $stayMin < self::DAILY_REST_NORMAL
            ? StayRest::ReducedDaily
            : StayRest::Daily;
    }

    /**
     * Use up one of the three 9h reductions allowed between two weekly rests.
     *
     * @param  array<string, mixed>  $state
     */
    private function countReducedRest(array &$state): void
    {
        $state['reducedRestCount']++;
    }

    /**
     * Simulate ETD — backward from desired arrival time to compute required departure.
     *
     * Walks the breakdown in reverse order, subtracting driving time while
     * respecting the same tachograph rules and country bans.
     *
     * The crew keeps its 21h program here too, walked backwards ({@see crewProgramLeftBackwards()}).
     * Stops along the way are not part of it: the backward simulation is meant for a route without
     * stops, so it has no way to know them.
     *
     * @param  list<RoutePoint>  $points  Route points; ordered by `sequence` before use
     * @param  CarbonInterface  $arrival  Desired arrival datetime at destination; the result keeps its timezone
     * @param  array<string, array<int, array{start: CarbonInterface, end: CarbonInterface}>>  $bansByCountry  Bans keyed by ISO country code (case-insensitive)
     * @param  int  $driverCount  1 = solo, 2 = crew
     * @param  int  $initialBlockMinutes  Remaining minutes in current driving block (default: 270)
     * @param  int  $initialDailyMinutes  Remaining driving minutes today (default: 540)
     * @return array{etd: CarbonInterface, itinerary: array, stats: array}
     */
    public function simulateEtd(
        array $points,
        CarbonInterface $arrival,
        array $bansByCountry = [],
        int $driverCount = 1,
        int $initialBlockMinutes = 270,
        int $initialDailyMinutes = 540,
    ): array {
        $reversed = array_reverse($this->sortedBySequence($points));
        $bansByCountry = $this->precomputeBans($bansByCountry);

        if ($reversed === []) {
            return [
                'etd' => $arrival->copy(),
                'itinerary' => [],
                'stats' => $this->emptyStats($driverCount, $initialBlockMinutes, $initialDailyMinutes) + self::weeklyLimitStats(null),
            ];
        }

        $state = $this->initDriverState($driverCount, $initialBlockMinutes, $initialDailyMinutes);
        $clock = $arrival->copy();
        $itinerary = [];
        $prevCountry = null;
        $firstRow = true;

        foreach ($reversed as $row) {
            $country = $row->countryCode ?: ($prevCountry ?? '??');
            $deltaMin = max(0, $row->minutesFromPrevious);
            $prevCountry = $country;

            // On first row (destination), don't subtract — we start AT destination
            if ($firstRow) {
                $firstRow = false;
                // Still check bans — if arrival is during a ban, we need to adjust
                $clock = $this->handleBans('bwd', $clock, $country, $bansByCountry, $itinerary, $state, $driverCount,
                    $row->lat, $row->lng);
                if ($deltaMin <= 0) {
                    continue;
                }
            }

            if ($deltaMin <= 0) {
                continue;
            }

            $toDrive = $deltaMin;

            while ($toDrive > 0.0001) {
                $clock = $this->handleBans('bwd', $clock, $country, $bansByCountry, $itinerary, $state, $driverCount,
                    $row->lat, $row->lng);

                // Cap at next ban
                $maxChunk = $toDrive;
                $programLeft = INF;
                if ($driverCount < 2) {
                    $programLeft = $this->soloProgramLeftBackwards($state, $clock);
                    $maxChunk = min($maxChunk, $state['blockRemaining'], $state['dailyRemaining'], $programLeft);
                } else {
                    $programLeft = $this->crewProgramLeftBackwards($state, $clock);
                    $maxChunk = min($maxChunk, $state['blockRemaining'], $state['crewRemaining'], $programLeft);
                }
                $maxChunk = $this->capAtNextBan('bwd', $clock, $maxChunk, $country, $bansByCountry,
                    $row->lat, $row->lng);

                // If a tachograph limit stops us from driving, handle it
                if ($maxChunk < 0.0001) {
                    // Crew out of driving time or out of program: the 9h rest comes before the swap, as in the forward walk ({@see crewProgramLeftBackwards()}).
                    if ($driverCount >= 2 && ($state['crewRemaining'] < 0.0001 || $programLeft < 0.0001)) {
                        $restMin = self::DAILY_REST_REDUCED;
                        $clock = $this->insertBreak('bwd', $clock, $restMin, 'crew_rest', $itinerary, $state);
                        $this->resetTachographLimits($state, $driverCount);
                        $state['breakCount']++;
                        $state['totalRestMin'] += $restMin;

                        continue;
                    }

                    // Crew mode: 5-min driver swap when block is exhausted
                    if ($driverCount >= 2 && $state['blockRemaining'] < 0.0001) {
                        $clock = $this->insertBreak('bwd', $clock, self::CREW_CHANGE_PAUSE_MIN, 'crew_change', $itinerary, $state);
                        $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
                        $state['crewChangeCount'] = ($state['crewChangeCount'] ?? 0) + 1;
                        $state['totalRestMin'] += self::CREW_CHANGE_PAUSE_MIN;

                        continue;
                    }

                    // The day or the program is used up: the daily rest, the mirror of the branch in {@see runForward()}.
                    if ($driverCount < 2 && ($state['dailyRemaining'] < 0.0001 || $programLeft < 0.0001)) {
                        $restMin = $this->dailyRestMinutes($state);
                        $clock = $this->insertBreak('bwd', $clock, $restMin, 'daily_rest', $itinerary, $state);
                        $this->resetTachographLimits($state, $driverCount);
                        $state['breakCount']++;
                        $state['dailyRestCount']++;
                        $state['totalRestMin'] += $restMin;

                        continue;
                    }
                    if ($driverCount < 2 && $state['blockRemaining'] < 0.0001) {
                        $clock = $this->insertBreak('bwd', $clock, self::BREAK_45_MIN, 'break_45min', $itinerary, $state);
                        $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
                        $state['breakCount']++;
                        $state['totalRestMin'] += self::BREAK_45_MIN;

                        continue;
                    }
                    break;
                }

                $chunkStart = $clock->copy()->subMinutes($maxChunk);

                if ($maxChunk > 0) {
                    $coords = ['lat' => $row->lat, 'lng' => $row->lng];
                    $state['lastCoords'] = $coords;

                    $itinerary[] = [
                        'type' => 'drive',
                        'start' => $chunkStart->copy(),
                        'end' => $clock->copy(),
                        'duration_min' => round($maxChunk, 1),
                        'country' => $country,
                        'coords' => $coords,
                        'note' => null,
                    ];

                    if ($driverCount < 2) {
                        $state['blockRemaining'] -= $maxChunk;
                        $state['dailyRemaining'] -= $maxChunk;
                    } else {
                        $state['blockRemaining'] -= $maxChunk;
                        $state['crewRemaining'] -= $maxChunk;
                    }
                    $state['totalDrivenMin'] += $maxChunk;
                }

                $clock = $chunkStart;
                $toDrive -= $maxChunk;
            }
        }

        $itinerary = $this->mergeConsecutiveDrives(array_reverse($itinerary));

        $weekly = self::weeklyLimitIn(
            $itinerary,
            $driverCount,
            0.0,
            0.0,
            self::fixedWeekStart(($itinerary[0]['start'] ?? $clock)->getTimestamp()),
        );

        return [
            'etd' => $clock,
            'itinerary' => $itinerary,
            'stats' => $this->forwardStats($state, $driverCount) + self::weeklyLimitStats($weekly),
        ];
    }

    // ─── Fixed week: the 56h / 90h report ─────────────────────────

    /**
     * Monday 00:00 UTC of the fixed week that `$timestamp` falls in, as whole seconds: the Unix epoch began on a
     * Thursday, so the first Monday is the epoch + 4 days.
     */
    public static function fixedWeekStart(int $timestamp): int
    {
        $sinceMonday = $timestamp - 345600;

        return $timestamp - ((($sinceMonday % self::WEEK_SECONDS) + self::WEEK_SECONDS) % self::WEEK_SECONDS);
    }

    /**
     * How much more a driver may drive in the current fixed week: 56h minus what he has driven, and also 90h on the
     * pair (last week, current week) minus what he has driven in both. Never below 0.
     */
    public static function weekDrivingHeadroom(float $drivenMin, float $lastWeekMin): float
    {
        return max(0.0, min(
            self::WEEKLY_DRIVING_MAX_MIN - $drivenMin,
            self::FORTNIGHT_DRIVING_MAX_MIN - $lastWeekMin - $drivenMin,
        ));
    }

    /**
     * The week figures rolled forward to the week that starts at `$toWeekStartTs`: when exactly one week has passed
     * the current one becomes "last", otherwise "last" is 0; the current one starts from 0. No rest empties them:
     * only passing Monday 00:00 UTC does. An anchor that is newer or equal is not rolled.
     *
     * @return array{week_driven_min: float, last_week_driven_min: float, week_start_ts: int}
     */
    private static function rolledWeek(float $drivenMin, float $lastWeekMin, int $weekStartTs, int $toWeekStartTs): array
    {
        if ($toWeekStartTs > $weekStartTs) {
            $lastWeekMin = $toWeekStartTs - $weekStartTs === self::WEEK_SECONDS ? $drivenMin : 0.0;
            $drivenMin = 0.0;
            $weekStartTs = $toWeekStartTs;
        }

        return ['week_driven_min' => $drivenMin, 'last_week_driven_min' => $lastWeekMin, 'week_start_ts' => $weekStartTs];
    }

    /**
     * The first moment at which the itinerary's driving would exceed 56h / 90h. Pure: it reads only the `type`, `start`
     * and `end` of the `drive` events, in order, after the simulation is done; it changes nothing and calls nothing in
     * the engine, so it cannot move an ETA. A `drive` that crosses Monday 00:00 UTC is counted in two pieces; on
     * entering a newer week the figures are rolled ({@see rolledWeek()}). A crew is one driver-equivalent: the ceiling
     * is `$driverCount` times the headroom, and every minute of `drive` uses `1 / $driverCount` of the counter.
     * The figures returned are unrounded and uncut (they may pass 3360), rolled to the end of the last `drive`.
     *
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return array{at: ?CarbonInterface, kind: ?string, week_driven_min: float, last_week_driven_min: float, week_start_ts: int}
     */
    public static function weeklyLimitIn(
        array $itinerary,
        int $driverCount,
        float $weekDrivenMin,
        float $lastWeekDrivenMin,
        int $weekStartTs,
    ): array {
        $drivers = max(1, $driverCount);
        $driven = max(0.0, $weekDrivenMin);
        $last = max(0.0, $lastWeekDrivenMin);
        $at = null;
        $kind = null;

        foreach ($itinerary as $event) {
            if (($event['type'] ?? null) !== 'drive') {
                continue;
            }

            $end = self::preciseTimestamp($event['end']);
            $cursor = self::preciseTimestamp($event['start']);

            while ($cursor < $end) {
                $chunkWeekStart = self::fixedWeekStart((int) floor($cursor));
                $chunkEnd = min($end, $chunkWeekStart + self::WEEK_SECONDS);

                [
                    'week_driven_min' => $driven,
                    'last_week_driven_min' => $last,
                    'week_start_ts' => $weekStartTs,
                ] = self::rolledWeek($driven, $last, $weekStartTs, $chunkWeekStart);

                $chunkMin = ($chunkEnd - $cursor) / 60;
                $room = self::weekDrivingHeadroom($driven, $last) * $drivers;

                if ($at === null && $chunkMin > $room + 0.0001) {
                    $at = $event['start']->copy()->setTimestamp((int) round($cursor + $room * 60));
                    $kind = self::FORTNIGHT_DRIVING_MAX_MIN - $last - $driven < self::WEEKLY_DRIVING_MAX_MIN - $driven ? '90h' : '56h';
                }

                $driven += $chunkMin / $drivers;
                $cursor = $chunkEnd;
            }
        }

        return [
            'at' => $at,
            'kind' => $kind,
            'week_driven_min' => $driven,
            'last_week_driven_min' => $last,
            'week_start_ts' => $weekStartTs,
        ];
    }

    /**
     * The two additive keys of `stats`; without a result (empty route) both are `null`.
     *
     * @param  array{at: ?CarbonInterface, kind: ?string}|null  $weekly
     * @return array{weekly_limit_at: ?string, weekly_limit_kind: ?string}
     */
    private static function weeklyLimitStats(?array $weekly): array
    {
        return [
            'weekly_limit_at' => ($weekly['at'] ?? null)?->toIso8601String(),
            'weekly_limit_kind' => $weekly['kind'] ?? null,
        ];
    }

    private static function preciseTimestamp(CarbonInterface $moment): float
    {
        return $moment->getTimestamp() + $moment->micro / 1_000_000;
    }

    // ─── Private: Ban Handling (unified forward/backward) ──────────

    /**
     * Check if the current clock falls inside a driving ban for the given country, and keep waiting
     * until it falls inside none: bans that touch or overlap are resolved one after the other, each
     * wait its own event.
     *
     * Forward ('fwd'): fast-forward past the ban end (or apply smart pause).
     * Backward ('bwd'): jump backward to before the ban started (or apply smart pause).
     *
     * @param  'fwd'|'bwd'  $direction
     * @param  array  $bansByCountry  Pre-computed bans indexed by country with start_ts/end_ts + Carbon refs
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function handleBans(
        string $direction,
        CarbonInterface $clock,
        string $country,
        array $bansByCountry,
        array &$itinerary,
        array &$state,
        int $driverCount,
        ?float $lat = null,
        ?float $lng = null,
        int $weeklyRestMinutes = 2700,
        ?CarbonInterface &$weeklyDeadline = null,
        bool $enteredRested = false,
    ): CarbonInterface {
        $banCount = count($bansByCountry[$country] ?? []);

        for ($pass = 0; $pass <= $banCount * 2; $pass++) {
            $next = $this->resolveOneBan($direction, $clock, $country, $bansByCountry, $itinerary, $state, $driverCount,
                $lat, $lng, $weeklyRestMinutes, $weeklyDeadline, $enteredRested);
            if ($next === null) {
                break;
            }
            $clock = $next;
        }

        return $clock;
    }

    /**
     * Wait out the first ban that holds the clock, if any.
     *
     * A wait touching the one before it is judged together with it ({@see contiguousBanWaits()}): when it and the
     * wait still to come add up to 8h or more, and the driver did not rest right before (a rest, a stop that is a
     * rest by {@see restOfStay()}, or `$enteredRested` when no event comes before them), the touching waits are
     * replaced by a single rest that starts where the first one started. Its length is rounded up to the minute, so
     * no seconds of waiting are left after it. The 9h reduction is counted only once the length of the rest is known
     * and only under 11h, as at stops; a rest of 24h or more is a weekly rest and is counted only as that.
     *
     * A wait of 45 minutes or more (touching ones included) resets the 4h30 block, like any stay of 45 minutes.
     *
     * @param  'fwd'|'bwd'  $direction
     * @param  array  $bansByCountry  Pre-computed bans indexed by country with start_ts/end_ts + Carbon refs
     * @return CarbonInterface|null The clock after the wait, or null when no ban holds it
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function resolveOneBan(
        string $direction,
        CarbonInterface $clock,
        string $country,
        array $bansByCountry,
        array &$itinerary,
        array &$state,
        int $driverCount,
        ?float $lat,
        ?float $lng,
        int $weeklyRestMinutes,
        ?CarbonInterface &$weeklyDeadline,
        bool $enteredRested,
    ): ?CarbonInterface {
        $bans = $bansByCountry[$country] ?? [];
        if (empty($bans)) {
            return null;
        }

        $clockTs = $clock->timestamp;

        foreach ($bans as $ban) {
            $startTs = $ban['start_ts'];
            if ($direction === 'fwd' && $startTs > $clockTs) {
                break;
            }
            if ($this->banExcludesPoint($ban, $lat, $lng)) {
                continue;
            }
            // Fast integer comparison — avoids Carbon::greaterThan/lessThan overhead.
            $endTs = $ban['end_ts'];
            $insideBan = $direction === 'fwd'
                ? ($clockTs >= $startTs && $clockTs < $endTs)
                : ($clockTs > $startTs && $clockTs <= $endTs);
            if ($insideBan) {
                $targetEdge = ($direction === 'fwd' ? $ban['end'] : $ban['start'])->copy()->setTimezone($clock->getTimezone());
                $remainingWaitSec = abs($clockTs - $targetEdge->timestamp);
                $contiguous = $this->contiguousBanWaits($direction, $itinerary, $clock);
                $totalWaitSec = (int) round($contiguous['minutes'] * 60) + $remainingWaitSec;

                $isLongWait = $totalWaitSec >= self::SMART_PAUSE_THRESHOLD_H * 3600;
                $reachesWeeklyDeadline = $direction === 'fwd' && $weeklyDeadline !== null
                    && $targetEdge->timestamp >= $weeklyDeadline->timestamp;

                if ($isLongWait || $reachesWeeklyDeadline) {
                    // Don't convert to rest if the driver ALREADY rested — avoid back-to-back rests.
                    // At a leg boundary the itinerary is empty, so $enteredRested carries the
                    // "previous leg ended on a rest" signal across the split. A wait that reaches the weekly
                    // deadline is judged below, whatever its length and whether or not the driver rested.
                    $alreadyRested = ! $isLongWait || ($contiguous['before'] !== null
                        ? $this->isRestEvent($contiguous['before'], $state)
                        : $enteredRested);

                    $totalWaitH = $totalWaitSec / 3600;
                    $waitMin = (int) ceil($totalWaitSec / 60);
                    $baseRestMin = $driverCount >= 2
                        ? self::DAILY_REST_REDUCED
                        : self::dailyRestFor($state['reducedRestCount']);

                    // Absorb the full ban into the rest — don't leave a residual ban_wait
                    // Cap at configured weekly rest duration to avoid absurd rests
                    $restMin = $alreadyRested
                        ? (int) min($waitMin, $weeklyRestMinutes)
                        : (int) min(max($baseRestMin, $waitMin), $weeklyRestMinutes);

                    $restAnchor = $clock;
                    if ($contiguous['count'] > 0) {
                        $firstWait = $itinerary[count($itinerary) - $contiguous['count']];
                        $restAnchor = $direction === 'fwd' ? $firstWait['start'] : $firstWait['end'];
                    }

                    $restType = $restMin >= 1440 ? 'weekly_rest' : 'smart_daily_rest';
                    $crossesWeeklyDeadline = $direction === 'fwd' && $weeklyDeadline !== null
                        && $restAnchor->copy()->addMinutes($restMin)->greaterThanOrEqualTo($weeklyDeadline);

                    // The weekly deadline falls in this rest or in the ban wait, however short and however the driver
                    // got to it: the truck stands still anyway, so it is the weekly rest from its start, not a daily rest
                    // or a wait followed by another weekly one (as at stops and at the daily rest in runForward()).
                    // Forward only: the ETD has no weekly deadline.
                    if ($restType === 'smart_daily_rest' && $crossesWeeklyDeadline) {
                        $restMin = max($waitMin, $weeklyRestMinutes);
                        $restType = 'weekly_rest';
                    }

                    if (! $alreadyRested || $crossesWeeklyDeadline) {
                        if ($contiguous['count'] > 0) {
                            $absorbed = array_splice($itinerary, -$contiguous['count']);
                            foreach ($absorbed as $wait) {
                                $state['totalRestMin'] -= $wait['duration_min'];
                            }
                            $state['banWaitCount'] -= $contiguous['count'];
                        }

                        if ($restType === 'smart_daily_rest' && $driverCount < 2 && $restMin < self::DAILY_REST_NORMAL) {
                            $this->countReducedRest($state);
                        }

                        $afterRest = $direction === 'fwd'
                            ? $restAnchor->copy()->addMinutes($restMin)
                            : $restAnchor->copy()->subMinutes($restMin);

                        $itinerary[] = [
                            'type' => $restType,
                            'start' => $direction === 'fwd' ? $restAnchor->copy() : $afterRest->copy(),
                            'end' => $direction === 'fwd' ? $afterRest->copy() : $restAnchor->copy(),
                            'duration_min' => $restMin,
                            'country' => $country,
                            'coords' => $state['lastCoords'],
                            'note' => $restMin > $baseRestMin
                                ? 'Driving ban '.round($totalWaitH, 1).'h absorbed into rest'
                                : 'Driving ban ≥8h converted to daily rest',
                        ];

                        $this->resetTachographLimits($state, $driverCount);
                        $state['breakCount']++;
                        $state['totalRestMin'] += $restMin;
                        if ($restType === 'weekly_rest') {
                            $state['weeklyRestCount'] = ($state['weeklyRestCount'] ?? 0) + 1;
                            $state['reducedRestCount'] = 0;
                        } else {
                            $state['dailyRestCount']++;
                        }
                        // Reset weekly deadline: 144h from the END of this rest
                        if ($restType === 'weekly_rest' && $weeklyDeadline !== null) {
                            $weeklyDeadline = $afterRest->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);
                        }

                        return $afterRest;
                    }
                    // Already rested — fall through to regular ban_wait
                }

                // Short ban — jump to the target edge
                $waitMin = $clock->diffInMinutes($targetEdge, true);
                $itinerary[] = [
                    'type' => 'ban_wait',
                    'start' => $direction === 'fwd' ? $clock->copy() : $targetEdge->copy(),
                    'end' => $direction === 'fwd' ? $targetEdge->copy() : $clock->copy(),
                    'duration_min' => $waitMin,
                    'country' => $country,
                    'coords' => $state['lastCoords'],
                ];
                $state['banWaitCount']++;
                $state['totalRestMin'] += $waitMin;

                if ($totalWaitSec >= self::BREAK_45_MIN * 60) {
                    $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
                }

                return $targetEdge->copy();
            }
        }

        return null;
    }

    /**
     * The `ban_wait` events at the tail of the itinerary that touch the clock, with no gap between them.
     *
     * Going forward the tail is in chronological order: the last one ends at the clock, the one before it ends where
     * this one starts. Going backward the tail is in reverse order: the last one starts at the clock, the one before it
     * starts where this one ends. `before` is the event before them in the itinerary (going backward, the one after
     * them in time), which decides whether the driver has just rested; `null` when the itinerary holds nothing but
     * waits.
     *
     * @param  'fwd'|'bwd'  $direction
     * @param  list<array<string, mixed>>  $itinerary
     * @return array{count: int, minutes: float, before: array<string, mixed>|null}
     */
    private function contiguousBanWaits(string $direction, array $itinerary, CarbonInterface $clock): array
    {
        $count = 0;
        $seconds = 0;
        $joinTs = $clock->timestamp;

        for ($i = count($itinerary) - 1; $i >= 0; $i--) {
            $event = $itinerary[$i];
            $startTs = $event['start']->timestamp;
            $endTs = $event['end']->timestamp;

            if (($event['type'] ?? '') !== 'ban_wait' || ($direction === 'fwd' ? $endTs : $startTs) !== $joinTs) {
                break;
            }

            $joinTs = $direction === 'fwd' ? $startTs : $endTs;
            $seconds += $endTs - $startTs;
            $count++;
        }

        return [
            'count' => $count,
            'minutes' => $seconds / 60,
            'before' => $i >= 0 ? $itinerary[$i] : null,
        ];
    }

    /**
     * Whether the event is a rest: one the simulator inserted, or a planned stop that {@see restOfStay()} counted as a
     * daily or weekly rest ({@see stopoversAt()} keeps the end of the last such stop in `stayRestEndTs`).
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $state
     */
    private function isRestEvent(array $event, array $state): bool
    {
        if (in_array($event['type'] ?? '', ['daily_rest', 'smart_daily_rest', 'weekly_rest', 'crew_rest'], true)) {
            return true;
        }

        return isset($state['stayRestEndTs']) && $event['end']->timestamp === $state['stayRestEndTs'];
    }

    /**
     * Cap the driving chunk so we don't drive into a ban.
     *
     * Forward: cap at ban start so chunkEnd doesn't extend into the ban.
     * Backward: cap at ban end so chunkStart doesn't extend before the ban.
     *
     * A chunk capped exactly on the edge leaves the clock on it, which {@see handleBans()} counts as
     * inside the ban when approaching it (forward: the start, backward: the end), so the next pass waits.
     *
     * @param  'fwd'|'bwd'  $direction
     */
    private function capAtNextBan(
        string $direction,
        CarbonInterface $clock,
        float $maxChunk,
        string $country,
        array $bansByCountry,
        ?float $lat = null,
        ?float $lng = null,
    ): float {
        $bans = $bansByCountry[$country] ?? [];
        if (empty($bans)) {
            return $maxChunk;
        }

        $clockTs = $clock->timestamp;
        $chunkSec = (int) ($maxChunk * 60);
        $borderTs = $direction === 'fwd'
            ? $clockTs + $chunkSec
            : $clockTs - $chunkSec;

        $nearest = $maxChunk;

        foreach ($bans as $ban) {
            $startTs = $ban['start_ts'];
            if ($direction === 'fwd' && $startTs >= $borderTs) {
                break;
            }
            if ($this->banExcludesPoint($ban, $lat, $lng)) {
                continue;
            }

            $endTs = $ban['end_ts'];

            if ($direction === 'fwd') {
                if ($borderTs > $startTs && $clockTs < $startTs) {
                    $nearest = min($nearest, ($startTs - $clockTs) / 60);
                }
            } elseif ($borderTs < $endTs && $clockTs > $endTs) {
                $nearest = min($nearest, ($clockTs - $endTs) / 60);
            }
        }

        return $nearest < $maxChunk ? max(0.0, (float) $nearest) : $maxChunk;
    }

    // ─── Private: Break Insertion (unified forward/backward) ────────

    /**
     * Insert a break/rest event.
     *
     * Forward: break starts at clock, ends durationMin later.
     * Backward: break ends at clock, starts durationMin earlier.
     *
     * @param  'fwd'|'bwd'  $direction
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function insertBreak(
        string $direction,
        CarbonInterface $clock,
        int $durationMin,
        string $type,
        array &$itinerary,
        array &$state,
    ): CarbonInterface {
        $edge = $direction === 'fwd'
            ? $clock->copy()->addMinutes($durationMin)
            : $clock->copy()->subMinutes($durationMin);

        $itinerary[] = [
            'type' => $type,
            'start' => $direction === 'fwd' ? $clock->copy() : $edge->copy(),
            'end' => $direction === 'fwd' ? $edge->copy() : $clock->copy(),
            'duration_min' => $durationMin,
            'coords' => $state['lastCoords'],
        ];

        return $edge;
    }

    // ─── Private: Helpers (shared) ──────────────────────────────────

    /**
     * Check whether a ban's bounding box excludes the given GPS point.
     */
    private function banExcludesPoint(array $ban, ?float $lat, ?float $lng): bool
    {
        if ($lat === null || $lng === null) {
            return false;
        }
        if (! isset($ban['bounding_box'])) {
            return false;
        }
        $box = $ban['bounding_box'];

        return $lat < ($box['min_lat'] ?? -90)
            || $lat > ($box['max_lat'] ?? 90)
            || $lng < ($box['min_lng'] ?? -180)
            || $lng > ($box['max_lng'] ?? 180);
    }

    /**
     * Insert weekly rest NOW (regardless of deadline) — used when the deadline
     * is imminent and a daily rest would be redundant.
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function weeklyRestNow(
        CarbonInterface $clock,
        CarbonInterface &$deadline,
        int $weeklyRestMinutes,
        array &$itinerary,
        array &$state,
        int $driverCount,
    ): CarbonInterface {
        $itinerary[] = [
            'type' => 'weekly_rest',
            'start' => $clock->copy(),
            'end' => $clock->copy()->addMinutes($weeklyRestMinutes),
            'duration_min' => $weeklyRestMinutes,
            'country' => null,
            'coords' => $state['lastCoords'] ?? null,
            'note' => 'Mandatory weekly rest (EU 561/2006)',
        ];
        $clock = $clock->copy()->addMinutes($weeklyRestMinutes);
        $state['weeklyRestCount'] = ($state['weeklyRestCount'] ?? 0) + 1;
        $state['totalRestMin'] += $weeklyRestMinutes;
        $state['breakCount']++;
        $this->resetTachographLimits($state, $driverCount);
        $state['reducedRestCount'] = 0;
        $deadline = $clock->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);

        return $clock;
    }

    /**
     * Insert mandatory weekly rest if clock has passed the deadline.
     * Resets the deadline for the next cycle (rest_end + 144h).
     *
     * @param  CarbonInterface  $deadline  By reference: the inserted rest moves it to its end + 144h, in the caller's variable
     * @param  array<string, mixed>  $state
     * @param  array<int, array<string, mixed>>  $itinerary
     */
    private function enforceWeeklyRest(
        CarbonInterface $clock,
        CarbonInterface &$deadline,
        int $weeklyRestMinutes,
        array &$itinerary,
        array &$state,
        int $driverCount = 1,
    ): CarbonInterface {
        if ($clock->lessThan($deadline)) {
            return $clock;
        }

        // Weekly rest deadline crossed — insert mandatory rest

        $itinerary[] = [
            'type' => 'weekly_rest',
            'start' => $clock->copy(),
            'end' => $clock->copy()->addMinutes($weeklyRestMinutes),
            'duration_min' => $weeklyRestMinutes,
            'country' => null,
            'coords' => $state['lastCoords'] ?? null,
            'note' => 'Mandatory weekly rest (EU 561/2006)',
        ];

        $clock = $clock->copy()->addMinutes($weeklyRestMinutes);
        $state['weeklyRestCount'] = ($state['weeklyRestCount'] ?? 0) + 1;
        $state['totalRestMin'] += $weeklyRestMinutes;
        $state['breakCount']++;
        $this->resetTachographLimits($state, $driverCount);
        $state['reducedRestCount'] = 0;

        // Reset deadline: 144h from the END of this rest
        $deadline = $clock->copy()->addMinutes(self::WEEKLY_WORK_LIMIT_MIN);

        return $clock;
    }

    /**
     * Reset tachograph limits after a daily rest or smart pause.
     * @param  array<string, mixed>  $state
     */
    private function resetTachographLimits(array &$state, int $driverCount): void
    {
        if ($driverCount < 2) {
            $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
            $state['dailyRemaining'] = self::DAILY_DRIVING_NORMAL;
            // The 13/15h program starts at the first move after the rest, see {@see soloProgramLeft()}.
            $state['soloProgramUntil'] = null;
            $state['soloDutyEnd'] = null;
        } else {
            $state['blockRemaining'] = self::DRIVING_BLOCK_MIN;
            $state['crewRemaining'] = self::CREW_MAX_DRIVING_MIN;
            // The 21h program starts at the first move after the rest, see {@see crewProgramLeft()}.
            $state['crewProgramUntil'] = null;
            $state['crewDutyEnd'] = null;
        }
    }

    /**
     * The crew program walked backwards: the working period ends at arrival (or at the start of the
     * rest after it) and lasts at most 21h, whatever the crew does in it: driving, swaps, waiting
     * out bans. The mirror of {@see crewProgramLeft()}: without it, a departure computed backwards
     * came out later than the crew can actually leave to arrive on time.
     *
     * @param  array<string, mixed>  $state
     */
    private function crewProgramLeftBackwards(array &$state, CarbonInterface $clock): float
    {
        $state['crewDutyEnd'] ??= $clock->getTimestamp();

        return max(0.0, self::CREW_PROGRAM_MIN - ($state['crewDutyEnd'] - $clock->getTimestamp()) / 60);
    }

    /**
     * The solo program walked backwards: the working day ends at arrival (or at the start of the rest after it) and
     * lasts at most as long as the program of {@see soloProgramFor()}, whatever the driver does in it. The mirror
     * of {@see soloProgramLeft()}.
     *
     * @param  array<string, mixed>  $state
     */
    private function soloProgramLeftBackwards(array &$state, CarbonInterface $clock): float
    {
        $state['soloDutyEnd'] ??= $clock->getTimestamp();

        return max(0.0, self::soloProgramFor($state['reducedRestCount']) - ($state['soloDutyEnd'] - $clock->getTimestamp()) / 60);
    }

    /**
     * What is left of the solo driver's daily program, in minutes. Like the crew's ({@see crewProgramLeft()}), it is an
     * absolute moment: it starts at the first calculation after a rest (or at the very beginning, when it is unknown
     * how much was used), at 15h while the driver has reductions left and at 13h after the third, and it runs whatever
     * the driver does. Ramps, bans and breaks pass out of it without adding anything.
     *
     * @param  array<string, mixed>  $state
     */
    private function soloProgramLeft(array &$state, CarbonInterface $clock): float
    {
        $state['soloProgramUntil'] ??= $clock->getTimestamp() + self::soloProgramFor($state['reducedRestCount']) * 60;

        return max(0.0, ($state['soloProgramUntil'] - $clock->getTimestamp()) / 60);
    }

    /**
     * What is left of the crew program, in minutes. The clock starts at the first calculation after a
     * rest (or at the very beginning, when it is unknown how much was used) and runs whatever the crew does.
     *
     * @param  array<string, mixed>  $state
     */
    private function crewProgramLeft(array &$state, CarbonInterface $clock): float
    {
        $state['crewProgramUntil'] ??= $clock->getTimestamp() + self::CREW_PROGRAM_MIN * 60;

        return max(0.0, ($state['crewProgramUntil'] - $clock->getTimestamp()) / 60);
    }

    /**
     * The driver used up his day before departure: the daily rest first (for a crew, the 9h crew
     * rest), then the road.
     *
     * The rest is counted from when he stopped, not from now. A driver parked since 19:04 has already
     * done part of it, and one who has stood long enough leaves now, on a full day. When the weekly
     * rest deadline falls inside it, it is the weekly rest itself, as on the road.
     *
     * @param  array<int, array<string, mixed>>  $itinerary
     * @param  array<string, mixed>  $state
     */
    private function restBeforeDriving(
        CarbonInterface $clock,
        ?CarbonInterface $restingSince,
        CarbonInterface &$weeklyDeadline,
        int $weeklyRestMinutes,
        array &$itinerary,
        array &$state,
        int $driverCount,
    ): CarbonInterface {
        $crew = $driverCount >= 2;
        $programDone = $crew
            ? ($state['crewProgramUntil'] ?? null) !== null && $this->crewProgramLeft($state, $clock) < 0.0001
            : ($state['soloProgramUntil'] ?? null) !== null && $this->soloProgramLeft($state, $clock) < 0.0001;

        if (! $programDone && ($crew ? $state['crewRemaining'] >= 0.0001 : $state['dailyRemaining'] >= 0.0001)) {
            return $clock;
        }

        $restMin = $crew ? self::DAILY_REST_REDUCED : $this->dailyRestMinutes($state);
        $began = $restingSince !== null && $restingSince->lt($clock) ? $restingSince->copy() : $clock->copy();
        $end = $began->copy()->addMinutes($restMin);

        if ($end->greaterThanOrEqualTo($weeklyDeadline) && $end->greaterThan($clock)) {
            return $this->weeklyRestNow($clock, $weeklyDeadline, $weeklyRestMinutes, $itinerary, $state, $driverCount);
        }

        if ($end->greaterThan($clock)) {
            $minutes = (int) $clock->diffInMinutes($end);
            $itinerary[] = [
                'type' => $crew ? 'crew_rest' : 'daily_rest',
                'start' => $clock->copy(),
                'end' => $end->copy(),
                'duration_min' => $minutes,
                'coords' => $state['lastCoords'] ?? null,
                'note' => 'Day used up; daily rest counted from '.$began->toIso8601String(),
            ];
            $state['breakCount']++;
            $state['dailyRestCount'] += $crew ? 0 : 1;
            $state['totalRestMin'] += $minutes;
            $clock = $end;
        }

        $this->resetTachographLimits($state, $driverCount);

        return $clock;
    }

    /**
     * Determine daily rest duration per EU 561/2006:
     * - First 3 daily rests between weekly rests are 9h (reduced)
     * - After 3 reductions, switch to 11h (normal)
     * - Counter resets at weekly rest
     * @param  array<string, mixed>  $state
     */
    private function dailyRestMinutes(array &$state): int
    {
        $rest = self::dailyRestFor($state['reducedRestCount']);

        if ($rest === self::DAILY_REST_REDUCED) {
            $state['reducedRestCount']++;
        }

        return $rest;
    }

    // ─── Private: Helpers ───────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function initDriverState(int $driverCount, int $initialBlockMinutes = 270, int $initialDailyMinutes = 540): array
    {
        $blockMin = max(1, min($initialBlockMinutes, self::DRIVING_BLOCK_MIN));
        // A 0 stays 0: the day is used up, and {@see restBeforeDriving()} puts the rest first.
        $dailyMin = max(0, min($initialDailyMinutes, self::DAILY_DRIVING_NORMAL));

        if ($driverCount >= 2) {
            return [
                'blockRemaining' => (float) $blockMin,
                'crewRemaining' => (int) ($dailyMin * self::CREW_MAX_DRIVING_MIN / self::DAILY_DRIVING_NORMAL),
                'totalDrivenMin' => 0,
                'breakCount' => 0,
                'crewChangeCount' => 0,
                'banWaitCount' => 0,
                // Kept in step with the solo shape: a crew reaches the daily-rest counter too,
                // through the ban-absorbed-into-rest path in {@see handleBans()}.
                'dailyRestCount' => 0,
                'totalRestMin' => 0,
                'reducedRestCount' => 0,
                'driver_count' => $driverCount,
                'lastCoords' => null,
                // The 21h program starts at the first move, see {@see crewProgramLeft()}.
                'crewProgramUntil' => null,
                'weekDriven' => 0.0,
                'lastWeekDriven' => 0.0,
                'weekStartTs' => null,
            ];
        }

        return [
            'blockRemaining' => (float) $blockMin,
            'dailyRemaining' => (float) $dailyMin,
            'totalDrivenMin' => 0,
            'breakCount' => 0,
            'crewChangeCount' => 0,
            'banWaitCount' => 0,
            'dailyRestCount' => 0,
            'totalRestMin' => 0,
            'reducedRestCount' => 0,
            'driver_count' => $driverCount,
            'lastCoords' => null,
            // The 13/15h program starts at the first move, see {@see soloProgramLeft()}.
            'soloProgramUntil' => null,
            'weekDriven' => 0.0,
            'lastWeekDriven' => 0.0,
            'weekStartTs' => null,
        ];
    }

    /**
     * The stats when there is nothing to drive: the same keys as {@see forwardStats()}, with what was left at the start
     * (for a crew also the driving minutes the caller passed, capped as in {@see simulateEta()}).
     *
     * @return array<string, mixed>
     */
    private function emptyStats(int $driverCount = 1, int $initialBlockMinutes = 270, int $initialDailyMinutes = 540, ?int $crewDriveMinutes = null): array
    {
        $state = $this->initDriverState($driverCount, $initialBlockMinutes, $initialDailyMinutes);

        if ($driverCount >= 2 && $crewDriveMinutes !== null) {
            $state['crewRemaining'] = max(0, min($crewDriveMinutes, self::CREW_MAX_DRIVING_MIN));
        }

        return $this->forwardStats($state, $driverCount);
    }

    /**
     * Merge consecutive drive segments that share the same country and are adjacent
     * (end of one = start of next) into a single segment for a cleaner itinerary.
     * The duration of the merged segment is taken from the interval, not from the sum of the rounded durations
     * of the pieces (at 0.75 min a piece, rounding to 0.8 would inflate the driving by ~7%).
     *
     * The itinerary must be in chronological order: the backward walk of {@see simulateEtd()} reverses it first.
     */
    private function mergeConsecutiveDrives(array $itinerary): array
    {
        if (count($itinerary) < 2) {
            return $itinerary;
        }

        $merged = [];
        $current = null;

        foreach ($itinerary as $event) {
            if ($event['type'] !== 'drive') {
                if ($current !== null) {
                    $merged[] = $current;
                    $current = null;
                }
                $merged[] = $event;

                continue;
            }

            if ($current === null) {
                $current = $event;

                continue;
            }

            // Merge if same country and adjacent in time
            if (
                $current['country'] === $event['country']
                && $current['end']->equalTo($event['start'])
            ) {
                $current['end'] = $event['end'];
                $current['duration_min'] = round((float) $current['start']->diffInMinutes($current['end']), 1);
            } else {
                $merged[] = $current;
                $current = $event;
            }
        }

        if ($current !== null) {
            $merged[] = $current;
        }

        return $this->absorbTinyDrives($merged);
    }

    /**
     * Drives under 3 seconds ("Drive 0 min") do not appear in the itinerary: the clock has already passed
     * them, so their time goes into the event next to them, first a drive (the one before, otherwise the one
     * after), only then any other neighbour. That way the itinerary has no gaps and ends exactly at the ETA,
     * or starts exactly at the ETD.
     *
     * It runs only after merging ({@see mergeConsecutiveDrives()}): a country with dense points, each piece
     * under 3 seconds, is first merged into one whole drive; measured before, it would have vanished into its
     * neighbour. The itinerary comes in chronological order.
     *
     * @param  array<int, array<string, mixed>>  $itinerary
     * @return list<array<string, mixed>>
     */
    private function absorbTinyDrives(array $itinerary): array
    {
        $isTiny = fn (array $event): bool => $event['type'] === 'drive'
            && ($event['duration_min'] < self::MIN_DRIVE_EVENT_MIN
                || (float) $event['start']->diffInMinutes($event['end']) < self::MIN_DRIVE_EVENT_MIN);
        $absorb = function (array $into, array $tiny): array {
            $into['start'] = $tiny['start']->lessThan($into['start']) ? $tiny['start'] : $into['start'];
            $into['end'] = $tiny['end']->greaterThan($into['end']) ? $tiny['end'] : $into['end'];

            if ($into['type'] === 'drive') {
                $into['duration_min'] = round((float) $into['start']->diffInMinutes($into['end']), 1);
            }

            return $into;
        };

        $itinerary = array_values($itinerary);
        $result = [];
        $carry = null;

        foreach ($itinerary as $position => $event) {
            if ($carry !== null) {
                $event = $absorb($event, $carry);
                $carry = null;
            }

            $previous = $result === [] ? null : $result[array_key_last($result)];
            $next = $itinerary[$position + 1] ?? null;

            if (! $isTiny($event)) {
                $result[] = $event;
            } elseif ($previous !== null && $previous['type'] === 'drive') {
                $result[array_key_last($result)] = $absorb($previous, $event);
            } elseif ($next !== null && $next['type'] === 'drive') {
                $carry = $event;
            } elseif ($previous !== null) {
                $result[array_key_last($result)] = $absorb($previous, $event);
            } elseif ($next !== null) {
                $carry = $event;
            } else {
                $result[] = $event;
            }
        }

        return $result;
    }
}
