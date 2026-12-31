<?php
/**
 * Centralized object-cache group names and TTLs for quiz builder.
 *
 * Domains stay separate on purpose: submissions, throttle, group data,
 * archetypes, and analytics must not share a group or payload.
 *
 * @package PRC\Platform\Quiz
 */

namespace PRC\Platform\Quiz;

/**
 * Object cache constants and shared group-data read-through helper.
 */
class Object_Cache {
	/**
	 * Cache group for community group Firebase payloads (SSR / bindings).
	 */
	public const GROUP_DATA_GROUP = 'prc_quiz_group_data';

	/**
	 * TTL for community group data (seconds).
	 */
	public const GROUP_DATA_TTL = 600;

	/**
	 * Human-readable group-data TTL in minutes (UI copy).
	 */
	public const GROUP_DATA_TTL_MINUTES = 10;

	/**
	 * TTL for typed "missing group" sentinel (seconds).
	 *
	 * Short on purpose so a not-yet-created group can appear after create
	 * without waiting the full positive TTL.
	 */
	public const GROUP_DATA_MISSING_TTL = 30;

	/**
	 * TTL for the stale copy of a group (seconds).
	 *
	 * It is read only while another request holds the refresh lock or the
	 * last read failed, so a cold key never sends every request to Firebase.
	 */
	public const GROUP_DATA_STALE_TTL = DAY_IN_SECONDS;

	/**
	 * TTL for the "Firebase read failed" sentinel (seconds).
	 *
	 * Short on purpose, like ARCHETYPES_UNAVAILABLE_TTL: it only stops a burst
	 * of requests from each waiting on a failing read.
	 */
	public const GROUP_DATA_ERROR_TTL = 15;

	/**
	 * TTL of the refresh lock (seconds).
	 *
	 * Longer than one group read (Archetypes::HTTP_TIMEOUT plus
	 * HTTP_CONNECT_TIMEOUT), so the lock does not expire during a slow read.
	 */
	public const GROUP_DATA_LOCK_TTL = 10;

	/**
	 * How many times a request without a stale copy checks for the refreshed value.
	 */
	public const GROUP_DATA_LOCK_WAIT_ATTEMPTS = 5;

	/**
	 * Pause between those checks (microseconds).
	 */
	public const GROUP_DATA_LOCK_WAIT_USEC = 100000;

	/**
	 * Namespaced key for typed cache sentinels (avoids Firebase field collisions).
	 */
	public const GROUP_DATA_SENTINEL_KEY = '__prc_quiz_cache';

	/**
	 * Sentinel value for a confirmed Firebase miss.
	 */
	public const GROUP_DATA_SENTINEL_MISSING = 'missing';

	/**
	 * Sentinel value for a failed Firebase read.
	 */
	public const GROUP_DATA_SENTINEL_ERROR = 'error';

	/**
	 * Cache group for per-hash archetype payloads.
	 */
	public const ARCHETYPES_GROUP = 'prc_quiz_builder_archetypes';

	/**
	 * TTL for archetype payloads (seconds).
	 */
	public const ARCHETYPES_TTL = DAY_IN_SECONDS;

	/**
	 * TTL for the "RTDB unavailable" marker on an archetype read (seconds).
	 *
	 * Short on purpose: it only stops a burst of viewers of one result link
	 * from each waiting on a failing RTDB read, and clears itself quickly.
	 */
	public const ARCHETYPES_UNAVAILABLE_TTL = 15;

	/**
	 * Cache group for submission idempotency markers and processing locks.
	 */
	public const SUBMISSIONS_GROUP = 'prc_quiz_submissions';

	/**
	 * Cache group for per-IP submit throttling.
	 */
	public const THROTTLE_GROUP = 'prc_quiz_throttle';

	/**
	 * Max non-idempotent submissions per quiz per IP per throttle window.
	 */
	public const THROTTLE_LIMIT = 100;

	/**
	 * Throttle window length (seconds).
	 */
	public const THROTTLE_WINDOW = MINUTE_IN_SECONDS;

	/**
	 * Cache group for editor group-analytics payloads.
	 */
	public const GROUP_ANALYTICS_GROUP = 'prc_quiz_group_analytics';

	/**
	 * TTL for editor group-analytics payloads (seconds).
	 */
	public const GROUP_ANALYTICS_TTL = 300;

	/**
	 * Cache group for submission-count reads (per-quiz reports and the totals index).
	 */
	public const SUBMISSION_COUNTS_GROUP = 'prc_quiz_submission_counts';

	/**
	 * TTL for submission-count reads (seconds).
	 *
	 * Counts are advisory analytics; 90s keeps editor polling and DataViews
	 * paging off Firebase without hiding a submit for long.
	 */
	public const SUBMISSION_COUNTS_TTL = 90;

	/**
	 * TTL for the "counts store unavailable" marker (seconds).
	 *
	 * Short on purpose so a Firebase blip does not pin readers to the
	 * postmeta fallback, while still stopping a burst of failing reads.
	 */
	public const SUBMISSION_COUNTS_UNAVAILABLE_TTL = 15;

	/**
	 * Whether a cached value is the typed missing-group sentinel.
	 *
	 * @param mixed $value Cached value.
	 * @return bool
	 */
	public static function is_missing_sentinel( $value ): bool {
		return is_array( $value )
			&& ( $value[ self::GROUP_DATA_SENTINEL_KEY ] ?? null ) === self::GROUP_DATA_SENTINEL_MISSING;
	}

	/**
	 * Build the typed missing-group sentinel payload.
	 *
	 * @return array<string, string>
	 */
	public static function missing_sentinel(): array {
		return array(
			self::GROUP_DATA_SENTINEL_KEY => self::GROUP_DATA_SENTINEL_MISSING,
		);
	}

	/**
	 * Read-through cache for community group data, with one Firebase read at a time per group.
	 *
	 * Positive arrays are cached for GROUP_DATA_TTL, with a stale copy for
	 * GROUP_DATA_STALE_TTL. Firebase misses (`false`) are cached as a typed
	 * sentinel for GROUP_DATA_MISSING_TTL and returned as false to callers.
	 * A WP_Error is cached as a sentinel for GROUP_DATA_ERROR_TTL; while it
	 * lives, callers get the stale copy, or the error when there is none.
	 *
	 * On a miss, only the request that gets the lock calls the fetcher. The
	 * others return the stale copy. Without one they wait up to
	 * GROUP_DATA_LOCK_WAIT_ATTEMPTS * GROUP_DATA_LOCK_WAIT_USEC for the new
	 * value, then call the fetcher themselves, so a slow or dead lock holder
	 * costs them the wait and never an error page.
	 *
	 * @param string   $group_id Group id.
	 * @param callable $fetcher  Zero-arg callable that returns array|false|\WP_Error.
	 * @return array|false|\WP_Error
	 */
	public static function get_group_data( string $group_id, callable $fetcher ) {
		$key    = self::group_data_key( $group_id );
		$cached = self::read_group_data( $key );
		if ( null !== $cached ) {
			return $cached;
		}

		$lock_key   = $key . ':lock';
		$holds_lock = wp_cache_add( $lock_key, 1, self::GROUP_DATA_GROUP, self::GROUP_DATA_LOCK_TTL );
		if ( ! $holds_lock ) {
			$peer = self::wait_for_group_data( $key );
			if ( null !== $peer ) {
				return $peer;
			}
		}

		$purge_generation = wp_cache_get( $key . ':purged', self::GROUP_DATA_GROUP );
		try {
			$group = $fetcher();
		} finally {
			if ( $holds_lock ) {
				wp_cache_delete( $lock_key, self::GROUP_DATA_GROUP );
			}
		}

		// A purge during the read means the result may predate it, so it must not be cached.
		if ( wp_cache_get( $key . ':purged', self::GROUP_DATA_GROUP, true ) !== $purge_generation ) {
			return $group;
		}

		if ( is_array( $group ) ) {
			wp_cache_set( $key, $group, self::GROUP_DATA_GROUP, self::GROUP_DATA_TTL );
			wp_cache_set( $key . ':stale', $group, self::GROUP_DATA_GROUP, self::GROUP_DATA_STALE_TTL );
			// A purge between the check above and these writes must still win.
			if ( wp_cache_get( $key . ':purged', self::GROUP_DATA_GROUP, true ) !== $purge_generation ) {
				wp_cache_delete( $key, self::GROUP_DATA_GROUP );
				wp_cache_delete( $key . ':stale', self::GROUP_DATA_GROUP );
			}
			return $group;
		}

		if ( false === $group ) {
			wp_cache_set(
				$key,
				self::missing_sentinel(),
				self::GROUP_DATA_GROUP,
				self::GROUP_DATA_MISSING_TTL
			);
			wp_cache_delete( $key . ':stale', self::GROUP_DATA_GROUP );
			return false;
		}

		if ( is_wp_error( $group ) ) {
			wp_cache_set(
				$key,
				array(
					self::GROUP_DATA_SENTINEL_KEY => self::GROUP_DATA_SENTINEL_ERROR,
					'code'                        => $group->get_error_code(),
					'message'                     => $group->get_error_message(),
				),
				self::GROUP_DATA_GROUP,
				self::GROUP_DATA_ERROR_TTL
			);
			$stale = wp_cache_get( $key . ':stale', self::GROUP_DATA_GROUP );
			return is_array( $stale ) ? $stale : $group;
		}

		return $group;
	}

	/**
	 * The cached value of a group key, resolved for callers.
	 *
	 * @param string $key Group data cache key.
	 * @return array|false|\WP_Error|null Null when nothing usable is cached.
	 */
	private static function read_group_data( string $key ) {
		$cached = wp_cache_get( $key, self::GROUP_DATA_GROUP );
		if ( self::is_missing_sentinel( $cached ) ) {
			return false;
		}
		if ( is_array( $cached ) && self::GROUP_DATA_SENTINEL_ERROR === ( $cached[ self::GROUP_DATA_SENTINEL_KEY ] ?? null ) ) {
			$stale = wp_cache_get( $key . ':stale', self::GROUP_DATA_GROUP );
			if ( is_array( $stale ) ) {
				return $stale;
			}
			return new \WP_Error( (string) ( $cached['code'] ?? 'firebase_error' ), (string) ( $cached['message'] ?? '' ), array( 'status' => 503 ) );
		}
		if ( is_array( $cached ) ) {
			return $cached;
		}
		return null;
	}

	/**
	 * The value to return while another request refreshes a group.
	 *
	 * @param string $key Group data cache key.
	 * @return array|false|\WP_Error|null Null when the holder has not filled the cache in time.
	 */
	private static function wait_for_group_data( string $key ) {
		$stale = wp_cache_get( $key . ':stale', self::GROUP_DATA_GROUP );
		if ( is_array( $stale ) ) {
			return $stale;
		}
		for ( $attempt = 0; $attempt < self::GROUP_DATA_LOCK_WAIT_ATTEMPTS; $attempt++ ) {
			usleep( self::GROUP_DATA_LOCK_WAIT_USEC );
			$cached = self::read_group_data( $key );
			if ( null !== $cached ) {
				return $cached;
			}
		}
		return null;
	}

	/**
	 * Invalidate cached community group data after a write.
	 *
	 * Keeps the stale copy, so requests that arrive during the next read still get the group.
	 *
	 * @param string $group_id Group id.
	 */
	public static function invalidate_group_data( string $group_id ): void {
		wp_cache_delete( self::group_data_key( $group_id ), self::GROUP_DATA_GROUP );
	}

	/**
	 * Delete every cached copy of a group, including the stale copy.
	 *
	 * For changes that must not be served again, such as an anonymized owner.
	 * The object cache is per blog, so call it on the blog of the quiz.
	 *
	 * @param string $group_id Group id.
	 */
	public static function purge_group_data( string $group_id ): void {
		$key = self::group_data_key( $group_id );
		wp_cache_delete( $key, self::GROUP_DATA_GROUP );
		wp_cache_delete( $key . ':stale', self::GROUP_DATA_GROUP );
		wp_cache_set( $key . ':purged', uniqid( '', true ), self::GROUP_DATA_GROUP, self::GROUP_DATA_STALE_TTL );
	}

	/**
	 * Group data cache key, scoped to the database the group is read from.
	 *
	 * @param string $group_id Group id.
	 * @return string
	 */
	private static function group_data_key( string $group_id ): string {
		return Quiz_Database::cache_scope() . ':' . $group_id;
	}
}
