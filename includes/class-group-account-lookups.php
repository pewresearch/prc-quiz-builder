<?php
/**
 * Quiz group lookups that prc-user-accounts asks for.
 *
 * @package PRC\Platform\Quiz
 */

declare(strict_types=1);

namespace PRC\Platform\Quiz;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers two filters, so prc-user-accounts can show a reader's quiz groups
 * without a dependency on this plugin. Each filter starts at `null` and gets
 * the blog, the quiz, and the group of one ownership row, as in
 * `apply_filters( 'prc_platform_quiz_group_links', null, $site_id, $quiz_id, $group_id )`.
 *
 * - Links: `array{ quiz_title: string, results_url: string }`, or null when
 *   the quiz is not on that blog. `results_url` is empty until the quiz is
 *   published: a draft permalink has no results page. No Firebase read.
 * - Response count: the responses in the group node (int), false when there
 *   is no group node, or a WP_Error when the read failed. See
 *   Groups::response_count(). The tallies and the answers are never read.
 *
 * A row can belong to another blog. Post IDs and the quiz-builder path prefix
 * belong to one blog, so each answer runs on the row's blog.
 */
final class Group_Account_Lookups {
	public const LINKS_FILTER = 'prc_platform_quiz_group_links';

	public const RESPONSE_COUNT_FILTER = 'prc_platform_quiz_group_response_count';

	private const GROUP_ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

	/**
	 * Constructor.
	 *
	 * @param object $loader Plugin loader.
	 */
	public function __construct( $loader ) {
		$loader->add_filter( self::LINKS_FILTER, $this, 'filter_links', 10, 4 );
		$loader->add_filter( self::RESPONSE_COUNT_FILTER, $this, 'filter_response_count', 10, 4 );
	}

	/**
	 * The quiz title and the group results URL.
	 *
	 * @hook prc_platform_quiz_group_links
	 * @param mixed $result   A result from an earlier callback, else null.
	 * @param mixed $site_id  Blog ID of the quiz.
	 * @param mixed $quiz_id  Quiz post ID.
	 * @param mixed $group_id Group ID.
	 * @return mixed `array{ quiz_title: string, results_url: string }`, null, or an earlier result as is.
	 */
	public function filter_links( $result, $site_id = 0, $quiz_id = 0, $group_id = '' ) {
		if ( null !== $result || ! self::is_valid( $site_id, $quiz_id, $group_id ) ) {
			return $result;
		}
		return self::on_blog(
			(int) $site_id,
			static function () use ( $quiz_id, $group_id ): ?array {
				$post_type = get_post_type( (int) $quiz_id );
				if ( Plugin::$post_type !== $post_type ) {
					return null;
				}
				return array(
					'quiz_title'  => (string) get_post_field( 'post_title', (int) $quiz_id, 'raw' ),
					'results_url' => 'publish' === get_post_status( (int) $quiz_id ) ? Groups::results_url_for( (int) $quiz_id, $group_id ) : '',
				);
			}
		);
	}

	/**
	 * The number of responses in the group node.
	 *
	 * @hook prc_platform_quiz_group_response_count
	 * @param mixed $result   A result from an earlier callback, else null.
	 * @param mixed $site_id  Blog ID of the quiz.
	 * @param mixed $quiz_id  Quiz post ID.
	 * @param mixed $group_id Group ID.
	 * @return mixed An int, false when there is no group node, a WP_Error, null, or an earlier result as is.
	 */
	public function filter_response_count( $result, $site_id = 0, $quiz_id = 0, $group_id = '' ) {
		if ( null !== $result || ! self::is_valid( $site_id, $quiz_id, $group_id ) ) {
			return $result;
		}
		return self::on_blog(
			(int) $site_id,
			static fn() => ( new Groups(
				array(
					'quiz_id'  => (int) $quiz_id,
					'group_id' => $group_id,
				)
			) )->response_count()
		);
	}

	/**
	 * Whether the three parts name one group.
	 *
	 * @param mixed $site_id  Blog ID.
	 * @param mixed $quiz_id  Quiz post ID.
	 * @param mixed $group_id Group ID.
	 * @return bool
	 */
	private static function is_valid( $site_id, $quiz_id, $group_id ): bool {
		return is_int( $site_id ) && $site_id > 0
			&& is_int( $quiz_id ) && $quiz_id > 0
			&& is_string( $group_id ) && 1 === preg_match( self::GROUP_ID_PATTERN, $group_id );
	}

	/**
	 * Run a callback on a blog. Null when that blog does not exist.
	 *
	 * @param int      $site_id  Blog ID.
	 * @param callable $callback Work to run.
	 * @return mixed
	 */
	private static function on_blog( int $site_id, callable $callback ) {
		if ( get_current_blog_id() === $site_id ) {
			return $callback();
		}
		if ( ! is_multisite() || null === get_site( $site_id ) ) {
			return null;
		}
		switch_to_blog( $site_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}
}
