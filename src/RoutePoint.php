<?php

namespace EuDrivingTime;

use InvalidArgumentException;

/**
 * One point of a route: how long it takes to reach it from the previous point, and the country it lies in.
 *
 * The country code is kept upper-case and trimmed, so `' de '` and `'DE'` match the same driving bans.
 * Coordinates are optional; without them the simulation still runs and the itinerary carries null coordinates.
 * A point without coordinates is treated as inside any bounding-box ban: its position is unknown, so the ban applies.
 */
final class RoutePoint
{
    public readonly string $countryCode;

    /**
     * @param  int  $sequence  Position of the point along the route; the engine orders points by it
     * @param  float  $minutesFromPrevious  Driving minutes from the previous point (0 for the first one)
     * @param  string  $countryCode  ISO 3166-1 alpha-2 code of the country the point lies in
     * @param  float|null  $lat  Latitude, when known
     * @param  float|null  $lng  Longitude, when known
     */
    public function __construct(
        public readonly int $sequence,
        public readonly float $minutesFromPrevious,
        string $countryCode,
        public readonly ?float $lat = null,
        public readonly ?float $lng = null,
    ) {
        if ($minutesFromPrevious < 0) {
            throw new InvalidArgumentException('minutesFromPrevious must not be negative.');
        }

        $this->countryCode = strtoupper(trim($countryCode));
    }
}
