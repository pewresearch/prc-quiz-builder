<?php
/**
 * Archetypes class.
 *
 * @package PRC\Platform\Quiz
 */

namespace PRC\Platform\Quiz;

use WP_Error;

/**
 * Archetypes class.
 *
 * Archetypes live at `quiz/{quiz_id}/archetypes/{hash}` on the quiz-builder
 * target.
 */
class Archetypes {
	/**
	 * Post meta key for the per-quiz archetype object-cache generation.
	 *
	 * Bumped on purge so existing positive cache entries become unreachable
	 * without enumerating Firebase children or flushing the cache group.
	 *
	 * @var string
	 */
	public const CACHE_GENERATION_META_KEY = '_prc_quiz_archetypes_cache_gen';

	/**
	 * Seconds a Firebase request may take, connect and transfer, including the
	 * Google token fetch. A quiz submission budgets its lease from this.
	 *
	 * @var int
	 */
	public const HTTP_TIMEOUT = 3;

	/**
	 * Seconds Firebase may take to accept the connection.
	 *
	 * @var int
	 */
	public const HTTP_CONNECT_TIMEOUT = 1;

	/**
	 * Seconds a confirmed missing archetype is remembered by the display path.
	 *
	 * A write path never reads the marker, and a successful create overwrites it
	 * with the stored archetype, so a result saved after a miss shows at once.
	 *
	 * @var int
	 */
	public const MISSING_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds one request holds the refill lock for a hash.
	 *
	 * A little longer than a Firebase request may take, so a dead holder does not
	 * block the hash for long.
	 *
	 * @var int
	 */
	public const REFILL_LOCK_TTL = 5;

	/**
	 * How many times a request that lost the refill lock checks the cache.
	 *
	 * @var int
	 */
	public const REFILL_WAIT_STEPS = 3;

	/**
	 * Microseconds between those checks.
	 *
	 * @var int
	 */
	public const REFILL_WAIT_STEP_MICROSECONDS = 150000;

	/**
	 * Child of an archetype that holds one entry per counted submission:
	 * quiz/{quizId}/archetypes/{hash}/hit_ids/{submissionId}. It sorts before
	 * `score` and `submission`, which is how `get_archetype()` leaves it out.
	 *
	 * @var string
	 */
	public const HIT_IDS_KEY = 'hit_ids';

	/**
	 * First key `get_archetype()` reads. The keys that follow are `score` and `submission`.
	 *
	 * @var string
	 */
	private const READ_FROM_KEY = 'score';

	/**
	 * The valid hash regex.
	 *
	 * @var string
	 */
	protected static $valid_hash_regex = '/^[a-f0-9]{32}$/';

	/**
	 * The quiz ID.
	 *
	 * @var string
	 */
	public $quiz_id;

	/**
	 * The hash.
	 *
	 * @var string
	 */
	public $hash;

	/**
	 * Quiz-builder database target, or null when Firebase is unavailable.
	 *
	 * @var \PRC\Platform\Firebase\Database_Target|null
	 */
	public $target;

	/**
	 * Constructor.
	 *
	 * @param array $args The arguments.
	 */
	public function __construct( $args ) {
		$args          = wp_parse_args(
			$args,
			array(
				'quiz_id' => null,
				'hash'    => null,
			)
		);
		$this->target  = Quiz_Database::quiz_builder(
			array(
				'timeout'         => self::HTTP_TIMEOUT,
				'connect_timeout' => self::HTTP_CONNECT_TIMEOUT,
			)
		);
		$this->quiz_id = $args['quiz_id'];
		if ( ! $this->is_valid_hash( $args['hash'] ) ) {
			return;
		}
		$this->hash = $args['hash'];
	}

	/**
	 * Is valid hash.
	 *
	 * @param mixed $md5 The md5.
	 * @return bool
	 */
	public static function is_valid_hash( $md5 = false ) {
		return is_string( $md5 ) && 1 === preg_match( self::$valid_hash_regex, $md5 );
	}

	/**
	 * Whether Firebase Realtime Database is available for archetype operations.
	 *
	 * @return bool
	 */
	public function is_available() {
		return null !== $this->target;
	}

	/**
	 * WP_Error returned when Firebase is not configured.
	 *
	 * @return WP_Error
	 */
	protected function firebase_unavailable_error() {
		return new WP_Error(
			'firebase_not_configured',
			'Firebase database is not configured.',
			array( 'status' => 503 )
		);
	}

	/**
	 * Setup the quiz entry.
	 *
	 * @return array|WP_Error
	 */
	public function setup_quiz_entry() {
		if ( ! $this->is_available() ) {
			return $this->firebase_unavailable_error();
		}

		$quiz_path = $this->target->path( 'quiz/' . $this->quiz_id );
		try {
			// Check if the quiz exists in the db, if not, lets set it up.
			$quiz_entry = $this->target->db->getReference( $quiz_path )->getValue();
			if ( empty( $quiz_entry ) ) {
				$quiz_entry = array(
					'archetypes' => '',
				);
				$this->target->db->getReference( $quiz_path )->set( $quiz_entry );
			}
		} catch ( \Kreait\Firebase\Exception\DatabaseException $e ) {
			return new WP_Error(
				'firebase_error',
				'Quiz entry setup failed.',
				array( 'status' => 503 )
			);
		}
		return $quiz_entry;
	}

	/**
	 * Purge the archetypes.
	 *
	 * Firebase clear remains a single `set( null )`. Object-cache invalidation
	 * is O(1): bump the per-quiz generation so prior positive keys (which
	 * include the old generation) miss. Avoids downloading/deleting N hashes
	 * and avoids a broad cache-group flush.
	 *
	 * @return mixed|WP_Error
	 */
	public function purge_archetypes() {
		if ( ! $this->is_available() ) {
			return $this->firebase_unavailable_error();
		}

		$this->bump_cache_generation();

		try {
			return $this->target->db->getReference( $this->target->path( 'quiz/' . $this->quiz_id . '/archetypes' ) )->set( null );
		} catch ( \Kreait\Firebase\Exception\DatabaseException $e ) {
			return new WP_Error(
				'firebase_error',
				'Archetype purge failed.',
				array( 'status' => 503 )
			);
		}
	}

	/**
	 * Current archetype object-cache generation for a quiz.
	 *
	 * @param mixed $quiz_id Quiz post ID.
	 * @return int
	 */
	public static function get_cache_generation( $quiz_id ): int {
		$gen = get_post_meta( (int) $quiz_id, self::CACHE_GENERATION_META_KEY, true );
		return is_numeric( $gen ) ? (int) $gen : 0;
	}

	/**
	 * Bump the per-quiz archetype cache generation (logical invalidation).
	 *
	 * @return int New generation value.
	 */
	public function bump_cache_generation(): int {
		$next = self::get_cache_generation( $this->quiz_id ) + 1;
		update_post_meta( (int) $this->quiz_id, self::CACHE_GENERATION_META_KEY, $next );
		return $next;
	}

	/**
	 * Get the archetype reference.
	 *
	 * An empty hash would address the parent `quiz/{id}/archetypes` node, so it
	 * throws instead. Every caller checks the hash first.
	 *
	 * @throws \LogicException When the object has no valid hash.
	 * @return string
	 */
	protected function archetype_ref() {
		if ( empty( $this->hash ) ) {
			throw new \LogicException( 'An archetype reference needs a valid hash.' );
		}
		return $this->target->path( 'quiz/' . $this->quiz_id . '/archetypes/' . $this->hash );
	}

	/**
	 * Build an archetype object-cache key for a quiz + hash pair.
	 *
	 * Includes the per-quiz generation so a purge can invalidate all prior
	 * positive entries without enumerating them, and the database scope so an
	 * entry read from the old database is not served after the cutover.
	 *
	 * @param mixed  $quiz_id Quiz post ID.
	 * @param string $hash    Archetype hash.
	 * @param string $scope   Database scope (`Database_Target::$scope`).
	 * @return string
	 */
	public static function build_cache_key( $quiz_id, string $hash, string $scope ): string {
		return md5(
			wp_json_encode(
				array(
					'scope'   => $scope,
					'quiz_id' => $quiz_id,
					'hash'    => $hash,
					'gen'     => self::get_cache_generation( $quiz_id ),
				)
			)
		);
	}

	/**
	 * Get the cache key.
	 *
	 * @return string
	 */
	public function get_cache_key() {
		return self::build_cache_key( $this->quiz_id, (string) $this->hash, (string) $this->target?->scope );
	}

	/**
	 * Get the object-cache key for the short-lived "RTDB unavailable" marker.
	 *
	 * @return string
	 */
	protected function get_unavailable_cache_key() {
		return $this->get_cache_key() . '_unavailable';
	}

	/**
	 * Get the object-cache key for the "archetype confirmed missing" marker.
	 *
	 * @return string
	 */
	protected function get_missing_cache_key() {
		return $this->get_cache_key() . '_missing';
	}

	/**
	 * Get the object-cache key for the refill lock.
	 *
	 * @return string
	 */
	protected function get_refill_lock_key() {
		return $this->get_cache_key() . '_lock';
	}

	/**
	 * Wait briefly for the request that holds the refill lock to fill the cache.
	 *
	 * Bounded, so a slow or dead holder costs this request at most the wait and
	 * not the holder's full Firebase timeout.
	 *
	 * @return array|false|WP_Error|null The holder's result, or null when it is not ready.
	 */
	protected function wait_for_peer_fill() {
		for ( $i = 0; $i < self::REFILL_WAIT_STEPS; $i++ ) {
			usleep( self::REFILL_WAIT_STEP_MICROSECONDS );
			$filled = wp_cache_get( $this->get_cache_key(), Object_Cache::ARCHETYPES_GROUP );
			if ( false !== $filled ) {
				return $filled;
			}
			if ( false !== wp_cache_get( $this->get_missing_cache_key(), Object_Cache::ARCHETYPES_GROUP ) ) {
				return false;
			}
			if ( false !== wp_cache_get( $this->get_unavailable_cache_key(), Object_Cache::ARCHETYPES_GROUP ) ) {
				return new WP_Error( 'firebase_error', 'Archetype lookup recently failed.', array( 'status' => 503 ) );
			}
		}
		return null;
	}

	/**
	 * Get an archetype for a quiz by hash from Firebase.
	 * If the archetype does not exist, return false.
	 * RTDB connection failures return WP_Error (distinct from missing).
	 *
	 * A request without a valid hash returns false and never reaches Firebase.
	 *
	 * @param bool $return_as_array         Whether to return the archetype as an array.
	 * @param bool $force_refresh           Whether to force a refresh of the cache.
	 * @param bool $use_unavailable_marker  Whether this is a read-only display path. It short-circuits with a
	 *                                      WP_Error while a recent RTDB failure is marked in the object cache,
	 *                                      remembers a confirmed miss, and lets one request per hash refill the
	 *                                      cache. Write paths leave it off so they always try RTDB.
	 * @return array|object|false|WP_Error
	 */
	public function get_archetype( $return_as_array = false, $force_refresh = false, $use_unavailable_marker = false ) {
		if ( empty( $this->hash ) ) {
			return false;
		}

		$cache_key = $this->get_cache_key();
		$cache     = wp_cache_get( $cache_key, Object_Cache::ARCHETYPES_GROUP );
		if ( false !== $cache && false === $force_refresh ) {
			return false === $return_as_array ? (object) $cache : $cache;
		}

		if ( ! $this->is_available() ) {
			return false;
		}

		$display_path = $use_unavailable_marker && false === $force_refresh;
		$holds_lock   = false;
		if ( $display_path ) {
			if ( false !== wp_cache_get( $this->get_missing_cache_key(), Object_Cache::ARCHETYPES_GROUP ) ) {
				return false;
			}
			if ( false !== wp_cache_get( $this->get_unavailable_cache_key(), Object_Cache::ARCHETYPES_GROUP ) ) {
				return new WP_Error(
					'firebase_error',
					'Archetype lookup recently failed.',
					array( 'status' => 503 )
				);
			}
			$holds_lock = wp_cache_add( $this->get_refill_lock_key(), 1, Object_Cache::ARCHETYPES_GROUP, self::REFILL_LOCK_TTL );
			if ( ! $holds_lock ) {
				$peer = $this->wait_for_peer_fill();
				if ( null !== $peer ) {
					return is_array( $peer ) && false === $return_as_array ? (object) $peer : $peer;
				}
			}
		}

		try {
			// Keys sort as hit_ids, hits, score, submission. Starting at `score` skips the
			// hit ledger, so the read does not grow with the number of submissions.
			$existing_archetype = $this->target->db->getReference( $this->archetype_ref() )->orderByKey()->startAt( self::READ_FROM_KEY )->getValue();
		} catch ( \Throwable $e ) {
			wp_cache_set( $this->get_unavailable_cache_key(), 1, Object_Cache::ARCHETYPES_GROUP, Object_Cache::ARCHETYPES_UNAVAILABLE_TTL );
			return new WP_Error(
				'firebase_error',
				'Archetype lookup failed.',
				array( 'status' => 503 )
			);
		} finally {
			if ( $holds_lock ) {
				wp_cache_delete( $this->get_refill_lock_key(), Object_Cache::ARCHETYPES_GROUP );
			}
		}

		if ( empty( $existing_archetype ) ) {
			if ( $display_path ) {
				wp_cache_set( $this->get_missing_cache_key(), 1, Object_Cache::ARCHETYPES_GROUP, self::MISSING_TTL );
			}
			return false;
		}

		if ( false === $force_refresh ) {
			wp_cache_set( $cache_key, $existing_archetype, Object_Cache::ARCHETYPES_GROUP, Object_Cache::ARCHETYPES_TTL );
		}

		return false === $return_as_array ? (object) $existing_archetype : $existing_archetype;
	}

	/**
	 * Whether a submit payload includes a score.
	 *
	 * Knowledge quizzes award 0 when every answer is Not sure. PHP empty( 0 )
	 * is true, so callers must not use empty() for this check.
	 *
	 * @param mixed $score Score from the submit payload.
	 * @return bool
	 */
	public static function is_provided_score( $score ): bool {
		if ( null === $score || false === $score ) {
			return false;
		}
		if ( is_string( $score ) ) {
			return '' !== trim( $score );
		}
		return true;
	}

	/**
	 * Whether a value is safe as a submission id key in the hit ledger.
	 *
	 * @param mixed $submission_id The submission id.
	 * @return bool
	 */
	protected static function is_valid_submission_id( $submission_id ): bool {
		return is_string( $submission_id ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{8,128}$/', $submission_id );
	}

	/**
	 * Create an archetype.
	 *
	 * With a `$submission_id` the archetype is written as a multi-path update:
	 * `score`, `submission`, and the submission's entry in the hit ledger. An update
	 * does not clear the ledger entries of other submissions, and a replay of the same
	 * submission writes the same values, so the count stays at one.
	 * Without a `$submission_id` the node is set with `hits` at 1.
	 *
	 * @param array       $submission    The submission.
	 * @param int|string  $score         The score. Zero is valid.
	 * @param string|null $submission_id Client-generated submission id, or null.
	 * @return array|WP_Error
	 */
	public function create_archetype(
		$submission = null,
		$score = null,
		$submission_id = null,
	) {
		if ( ! $this->is_available() ) {
			return $this->firebase_unavailable_error();
		}
		if ( empty( $this->hash ) ) {
			return new WP_Error( 'no-archetype', 'No archetype hash provided.' );
		}
		if ( empty( $submission ) ) {
			return new WP_Error( 'no-submission', 'No submission provided.' );
		}
		if ( ! self::is_provided_score( $score ) ) {
			return new WP_Error( 'no-score', 'No score provided.' );
		}
		if ( null !== $submission_id && ! self::is_valid_submission_id( $submission_id ) ) {
			return new WP_Error( 'invalid_submission_id', 'Invalid submission id.', array( 'status' => 400 ) );
		}
		$new_archetype = array(
			'score'      => $score,
			'submission' => $submission,
		);
		try {
			if ( null !== $submission_id ) {
				$ref = $this->archetype_ref();
				$this->target->db->getReference()->update(
					array(
						$ref . '/score'      => $score,
						$ref . '/submission' => $submission,
						$ref . '/' . self::HIT_IDS_KEY . '/' . $submission_id => true,
					)
				);
			} else {
				$new_archetype['hits'] = 1;
				$this->target->db->getReference( $this->archetype_ref() )->set( $new_archetype );
			}
		} catch ( \Kreait\Firebase\Exception\DatabaseException $e ) {
			return new WP_Error(
				'firebase_error',
				'Archetype creation failed.',
				array( 'status' => 503 )
			);
		}
		// Prime the cache with the payload just written so the creator's own redirect to the results page is a hit.
		wp_cache_set( $this->get_cache_key(), $new_archetype, Object_Cache::ARCHETYPES_GROUP, Object_Cache::ARCHETYPES_TTL );
		wp_cache_delete( $this->get_missing_cache_key(), Object_Cache::ARCHETYPES_GROUP );
		return $new_archetype;
	}

	/**
	 * Log an archetype hit.
	 *
	 * With a `$submission_id` the hit is one entry in the archetype's hit ledger,
	 * `hit_ids/{submissionId}`, set to true. A replay of the same submission sets the
	 * same entry, so it counts once even when two requests ran the submission.
	 * Without a `$submission_id` a server-side increment on `hits` adds one.
	 * Concurrent submits never lose a hit and no read is needed first. Callers must
	 * have confirmed the archetype exists (the submit routes do, via `get_archetype()`);
	 * a write to a purged archetype would recreate a bare node, which
	 * `get_archetype()` reads as missing.
	 *
	 * @param string|null $submission_id Client-generated submission id, or null.
	 * @return true|WP_Error
	 */
	public function log_archetype_hit( $submission_id = null ) {
		if ( ! $this->is_available() ) {
			return $this->firebase_unavailable_error();
		}
		if ( empty( $this->hash ) ) {
			return new WP_Error( 'no-archetype', 'No archetype hash provided.' );
		}
		if ( null !== $submission_id && ! self::is_valid_submission_id( $submission_id ) ) {
			return new WP_Error( 'invalid_submission_id', 'Invalid submission id.', array( 'status' => 400 ) );
		}

		try {
			if ( null !== $submission_id ) {
				$this->target->db->getReference( $this->archetype_ref() . '/' . self::HIT_IDS_KEY . '/' . $submission_id )->set( true );
			} else {
				$this->target->db->getReference( $this->archetype_ref() )->update(
					array( 'hits' => array( '.sv' => array( 'increment' => 1 ) ) )
				);
			}
		} catch ( \Kreait\Firebase\Exception\DatabaseException $e ) {
			return new WP_Error(
				'firebase_error',
				'Archetype hit logging failed.',
				array( 'status' => 503 )
			);
		}
		return true;
	}
}
