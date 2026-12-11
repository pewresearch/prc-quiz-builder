<?php
/**
 * Firebase databases that hold quiz data.
 *
 * @package PRC\Platform\Quiz
 */

namespace PRC\Platform\Quiz;

use PRC\Platform\Firebase;
use PRC\Platform\Firebase\Database_Registry;
use PRC\Platform\Firebase\Database_Target;

/**
 * Resolves the database targets quiz code reads and writes.
 *
 * Quiz data (`quiz/{id}/…`, `quizTotals/{id}`) sits under the quiz-builder
 * target's path prefix. Group owner membership (`users/{uid}/groups`) sits at
 * the root of the user-accounts database. Until a name's URL constant is set,
 * its target is the old default database with no prefix.
 */
final class Quiz_Database {
	/**
	 * Quiz-builder target, or null when Firebase is unavailable.
	 *
	 * @param array $options HTTP timeouts in seconds (`timeout`, `connect_timeout`); `0` removes one.
	 * @return Database_Target|null
	 */
	public static function quiz_builder( array $options = array() ): ?Database_Target {
		return self::has_firebase() ? self::resolve( Database_Registry::QUIZ_BUILDER, $options ) : null;
	}

	/**
	 * User-accounts target, or null when Firebase is unavailable.
	 *
	 * @param array $options HTTP timeouts in seconds (`timeout`, `connect_timeout`); `0` removes one.
	 * @return Database_Target|null
	 */
	public static function user_accounts( array $options = array() ): ?Database_Target {
		return self::has_firebase() ? self::resolve( Database_Registry::USER_ACCOUNTS, $options ) : null;
	}

	/**
	 * Object-cache namespace for values read from the quiz-builder target.
	 *
	 * Differs between the old and the new database, so a value cached before
	 * the cutover is not served after it.
	 *
	 * @return string
	 */
	public static function cache_scope(): string {
		$target = self::quiz_builder();
		return null === $target ? 'unavailable' : $target->scope;
	}

	/**
	 * Whether the prc-firebase classes are loaded.
	 *
	 * @return bool
	 */
	private static function has_firebase(): bool {
		return class_exists( Firebase::class ) && class_exists( Database_Registry::class );
	}

	/**
	 * Resolve a target, treating an error the same as a missing database.
	 *
	 * @param string $name    Logical database name.
	 * @param array  $options HTTP timeouts.
	 * @return Database_Target|null
	 */
	private static function resolve( string $name, array $options ): ?Database_Target {
		$target = ( new Firebase() )->get_database_target( $name, $options );
		return $target instanceof Database_Target ? $target : null;
	}
}
