<?php
/**
 * Time spent waiting for Meta during a storefront request.
 *
 * @package FacebookPixelPlugin
 */

/*
* Copyright (C) 2017-present, Meta, Inc.
*
* This program is free software; you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation; version 2 of the License.
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*/

namespace FacebookPixelPlugin\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The settings fetch and all synchronous senders share one allowance.
 * Charge only time spent making requests, never the time WordPress takes
 * between events. The retry worker has its own budget.
 */
final class MetaRequestBudget {
    const TOTAL_MS = 2000;
    // A shorter attempt could time out on a normal reply and start the
    // site-wide transport cooldown, so queue the events instead.
    const MIN_ATTEMPT_MS = 1000;

    /**
     * Milliseconds already spent in this PHP request.
     *
     * @var int
     */
    private static $spent_ms = 0;

    /**
     * Returns the remaining network time in milliseconds.
     *
     * @return int
     */
    public static function remaining_ms() {
        return max( 0, self::TOTAL_MS - self::$spent_ms );
    }

    /**
     * Avoid starting a request with too little time to connect.
     *
     * @return bool
     */
    public static function can_start() {
        return self::remaining_ms() >= self::MIN_ATTEMPT_MS;
    }

    /**
     * Charge a completed call, including timeouts and failed requests.
     *
     * @param float $start Monotonic start time in nanoseconds.
     * @return int Elapsed milliseconds.
     */
    public static function record( $start ) {
        $elapsed         = (int) ( ( hrtime( true ) - $start ) / 1000000 );
        self::$spent_ms += $elapsed;
        return $elapsed;
    }
}
