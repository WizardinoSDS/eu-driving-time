<?php

namespace EuDrivingTime;

use Carbon\CarbonInterface;

/**
 * Immutable result of simulating a single route leg (origin → destination).
 *
 * Pairs the leg's timeline/statistics with the {@see DriverState} the driver
 * exits with, so a planner can chain the next leg from where this one ended.
 *
 * Carries no planner-specific coupling: consumable by any planner with the same shape.
 */
final class LegResult
{
    /**
     * @param  CarbonInterface  $departure  When the leg starts
     * @param  CarbonInterface  $arrival  Tacho-aware ETA at the leg's destination
     * @param  array  $itinerary  Event timeline (drive/break/rest/ban_wait) for this leg
     * @param  array  $stats  Per-leg simulation statistics (same shape as Simulator::simulateEta)
     * @param  DriverState  $exitState  Driver state to carry into the next leg
     */
    private function __construct(
        public readonly CarbonInterface $departure,
        public readonly CarbonInterface $arrival,
        public readonly array $itinerary,
        public readonly array $stats,
        public readonly DriverState $exitState,
    ) {}

    public static function make(
        CarbonInterface $departure,
        CarbonInterface $arrival,
        array $itinerary,
        array $stats,
        DriverState $exitState,
    ): self {
        return new self($departure, $arrival, $itinerary, $stats, $exitState);
    }

    /**
     * An empty leg — nothing to drive. Arrival equals departure and the driver
     * state is unchanged.
     */
    public static function empty(CarbonInterface $departure, DriverState $entryState): self
    {
        return new self(
            departure: $departure->copy(),
            arrival: $departure->copy(),
            itinerary: [],
            stats: [
                'total_driving_min' => 0,
                'break_count' => 0,
                'crew_change_count' => 0,
                'ban_wait_count' => 0,
                'daily_rest_count' => 0,
                'weekly_rest_count' => 0,
                'total_rest_min' => 0,
                'driver_count' => $entryState->driverCount,
                'final_block_remaining_min' => $entryState->driverCount < 2
                    ? round($entryState->blockRemainingMin, 1)
                    : null,
                'final_daily_remaining_min' => round($entryState->driverCount < 2
                    ? ($entryState->dailyRemainingMin ?? (float) Simulator::DAILY_DRIVING_NORMAL)
                    : ($entryState->crewRemainingMin ?? (float) Simulator::CREW_MAX_DRIVING_MIN), 1),
                'weekly_limit_at' => null,
                'weekly_limit_kind' => null,
            ],
            exitState: $entryState,
        );
    }

    /** Total driving minutes on this leg (excludes breaks/rests/bans). */
    public function drivingMinutes(): float
    {
        return (float) ($this->stats['total_driving_min'] ?? 0);
    }

    /** Total rest/break/ban-wait minutes inserted on this leg. */
    public function restMinutes(): float
    {
        return (float) ($this->stats['total_rest_min'] ?? 0);
    }

    /** Wall-clock duration of the leg (driving + rests + bans). */
    public function durationMinutes(): float
    {
        return (float) $this->departure->diffInMinutes($this->arrival);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'departure' => $this->departure->toIso8601String(),
            'arrival' => $this->arrival->toIso8601String(),
            'duration_min' => round($this->durationMinutes(), 1),
            'itinerary' => array_map(fn ($e) => [
                'type' => $e['type'],
                'start' => $e['start'] instanceof CarbonInterface
                    ? $e['start']->toIso8601String() : $e['start'],
                'end' => $e['end'] instanceof CarbonInterface
                    ? $e['end']->toIso8601String() : $e['end'],
                'duration_min' => $e['duration_min'] ?? null,
                'country' => $e['country'] ?? null,
                'coords' => $e['coords'] ?? null,
                'note' => $e['note'] ?? null,
            ], $this->itinerary),
            'stats' => $this->stats,
            'exit_state' => $this->exitState->toArray(),
        ];
    }
}
