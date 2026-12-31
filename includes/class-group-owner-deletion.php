<?php
/**
 * Group owner deletion class.
 *
 * @package PRC\Platform\Quiz
 */

namespace PRC\Platform\Quiz;

use WP_Error;

/**
 * Anonymizes a group node when its owner deletes their account.
 *
 * User Accounts must not be a dependency of this plugin, and its account
 * deletion must know whether the node was anonymized. So it calls a filter
 * once for each quiz group row of the reader, and reads the result:
 *
 *     $anonymized = apply_filters( 'prc_platform_anonymize_quiz_group', null, $uid, array(
 *         'site_id'  => $site_id,
 *         'quiz_id'  => $quiz_id,
 *         'group_id' => $group_id,
 *     ) );
 *
 * - `null`: this plugin is not active on the site of the request.
 * - `true`: `owner` and `name` are `Groups::DELETED_OWNER`, or the group needs
 *   no write (it is gone, already anonymized, or has another owner).
 * - `WP_Error`: the node may still hold the owner. The caller stops and the
 *   reader tries again.
 */
class Group_Owner_Deletion {
	public const FILTER = 'prc_platform_anonymize_quiz_group';

	/**
	 * Constructor.
	 *
	 * @param object $loader Plugin loader.
	 */
	public function __construct( $loader ) {
		$loader->add_filter( self::FILTER, $this, 'filter_anonymize_quiz_group', 10, 3 );
	}

	/**
	 * Handle `apply_filters( 'prc_platform_anonymize_quiz_group', null, $uid, $group )`.
	 *
	 * @hook prc_platform_anonymize_quiz_group
	 * @param mixed $result A result from an earlier callback, else null.
	 * @param mixed $uid    Firebase uid of the owner who is deleting their account.
	 * @param mixed $group  `array{ site_id: int, quiz_id: int, group_id: string }`.
	 * @return mixed True or a WP_Error; an earlier non-null result as is.
	 */
	public function filter_anonymize_quiz_group( $result, $uid = '', $group = array() ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( ! is_string( $uid ) || '' === $uid ) {
			return new WP_Error( 'prc_quiz_group_anonymize_invalid', self::FILTER . ' needs a uid string.' );
		}
		if ( ! is_array( $group ) || ! is_numeric( $group['site_id'] ?? null ) || ! is_numeric( $group['quiz_id'] ?? null ) || ! is_string( $group['group_id'] ?? null ) ) {
			return new WP_Error( 'prc_quiz_group_anonymize_invalid', self::FILTER . ' needs site_id, quiz_id, and group_id.' );
		}

		$site_id = (int) $group['site_id'];
		if ( $site_id < 1 || (int) $group['quiz_id'] < 1 ) {
			return new WP_Error( 'prc_quiz_group_anonymize_invalid', self::FILTER . ' needs a site_id and a quiz_id above 0.' );
		}
		if ( get_current_blog_id() !== $site_id && ! is_multisite() ) {
			// A single site has no other blog, so the node does not exist.
			return true;
		}

		$groups = self::groups_on_site(
			$site_id,
			array(
				'quiz_id'  => (int) $group['quiz_id'],
				'group_id' => $group['group_id'],
			)
		);

		$anonymized = $groups->anonymize_owner( $uid );
		if ( true === $anonymized ) {
			self::purge_cached_group( $site_id, $group['group_id'] );
		}
		return $anonymized;
	}

	/**
	 * Drop the cached copies of a group, which may still hold the owner's group name.
	 *
	 * @param int    $site_id  Blog ID of the quiz.
	 * @param string $group_id Group ID.
	 */
	private static function purge_cached_group( int $site_id, string $group_id ): void {
		if ( get_current_blog_id() === $site_id ) {
			Object_Cache::purge_group_data( $group_id );
			return;
		}
		switch_to_blog( $site_id );
		try {
			Object_Cache::purge_group_data( $group_id );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * A group on the quiz-builder target of its own blog.
	 *
	 * The target prefix is `{blogId}/` and comes from the current blog when
	 * the target is resolved, so a group of another blog is built inside
	 * switch_to_blog().
	 *
	 * @param int   $site_id Blog ID of the quiz.
	 * @param array $args    Groups arguments.
	 * @return Groups
	 */
	private static function groups_on_site( int $site_id, array $args ): Groups {
		if ( get_current_blog_id() === $site_id ) {
			return new Groups( $args );
		}
		switch_to_blog( $site_id );
		try {
			return new Groups( $args );
		} finally {
			restore_current_blog();
		}
	}
}
