<?php
declare( strict_types=1 );

namespace EditorialAssistant\Utils;

/**
 * Sliding-window per-user rate limiter backed by transients.
 *
 * Stores a list of request timestamps in a transient keyed to
 * (action, user_id). On each check it prunes timestamps older than the
 * window, then either allows the request (appending the current timestamp)
 * or rejects it.
 *
 * Transients are a best-effort primitive — they can evict under memory
 * pressure, in which case the limiter resets (allows). That is the correct
 * failure direction for a rate limiter: under-limiting is safer than over-
 * limiting. The window is short (60 s) so any eviction gap is brief.
 *
 * Usage:
 *   $limiter = new RateLimiter( 'editorial_assistant_ai', 10, 60 );
 *   if ( ! $limiter->allow( get_current_user_id() ) ) {
 *       return new WP_Error( 'rate_limited', '...', array( 'status' => 429 ) );
 *   }
 */
final class RateLimiter {

	/**
	 * @param string $action      Unique key for this limiter instance, e.g. 'editorial_assistant_ai'.
	 * @param int    $max_calls   Maximum number of calls allowed within the window.
	 * @param int    $window_secs Rolling window length in seconds.
	 */
	public function __construct(
		private readonly string $action,
		private readonly int $max_calls,
		private readonly int $window_secs
	) {
	}

	/**
	 * Check whether a request is allowed and, if so, record it.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool  true = allowed, false = rate limit exceeded.
	 */
	public function allow( int $user_id ): bool {
		$key       = $this->transient_key( $user_id );
		$now       = time();
		$cutoff    = $now - $this->window_secs;

		$timestamps = get_transient( $key );
		if ( ! is_array( $timestamps ) ) {
			$timestamps = array();
		}

		// Prune timestamps outside the rolling window.
		$timestamps = array_values( array_filter( $timestamps, static fn( $ts ) => $ts > $cutoff ) );

		if ( count( $timestamps ) >= $this->max_calls ) {
			return false;
		}

		$timestamps[] = $now;
		set_transient( $key, $timestamps, $this->window_secs + 5 );

		return true;
	}

	/**
	 * How many seconds until the oldest call in the window expires.
	 * Returns 0 if the user is not currently rate-limited.
	 */
	public function retry_after( int $user_id ): int {
		$key    = $this->transient_key( $user_id );
		$now    = time();
		$cutoff = $now - $this->window_secs;

		$timestamps = get_transient( $key );
		if ( ! is_array( $timestamps ) ) {
			return 0;
		}

		$active = array_values( array_filter( $timestamps, static fn( $ts ) => $ts > $cutoff ) );
		if ( count( $active ) < $this->max_calls ) {
			return 0;
		}

		// Oldest timestamp + window_secs = when the next slot opens.
		return max( 0, (int) ( $active[0] + $this->window_secs - $now ) );
	}

	private function transient_key( int $user_id ): string {
		// Transient keys must be ≤ 172 chars. This is well within that.
		return 'ea_rl_' . $this->action . '_' . $user_id;
	}
}
