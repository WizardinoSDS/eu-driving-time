<?php

namespace EuDrivingTime;

/**
 * What kind of rest a stand-still amounts to, by the one rule in {@see Simulator::restOfStay()}.
 */
enum StayRest
{
    /** Under 45 minutes: neither a break nor a rest; the block, the day and the reductions stay as they were. */
    case None;

    /** 45 minutes or more but less than the daily rest due: the 45 minute break, the 4h30 block starts from zero, the day and the reductions stay. */
    case Break;

    /** A whole daily rest: the day is refilled, no reduction is used. */
    case Daily;

    /** A reduced 9h daily rest: the day is refilled and one reduction is used. */
    case ReducedDaily;

    /** A weekly rest: the day is refilled, the reductions are given back, the weekly deadline moves. */
    case Weekly;
}
