<?php
/**
 * Server-side rules for a quiz result.
 *
 * @package PRC\Platform\Quiz
 */

declare(strict_types=1);

namespace PRC\Platform\Quiz;

use function PRC\Primitives\BlockUtils\resolve_reference_blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether a quiz takes submissions, and what a set of answers is worth.
 *
 * Every route that stores a result (quiz submit, Quiz Cast finalize) uses
 * these rules, so a stored result never rests on values the caller chose.
 */
class Scoring {
	/**
	 * Results blocks whose browser scorer sends a group slug as the score.
	 */
	public const GROUP_SCORER_BLOCKS = array(
		'prc-quiz/civic-personality-results',
		'prc-quiz/political-typology-results',
		'prc-quiz/religious-typology-results',
	);

	/**
	 * Read the controller block's Allow submissions setting from the quiz content.
	 *
	 * A missing attribute means the block default, which is on. Content without a
	 * controller block has no submit UI, so it accepts no submissions.
	 *
	 * @param \WP_Post $post The published quiz post.
	 * @return bool
	 */
	public static function accepts_submissions( $post ): bool {
		$content = (string) $post->post_content;
		if ( '' === trim( $content ) || ! function_exists( 'parse_blocks' ) ) {
			return false;
		}
		$controller = Group_Capability::find_controller_block( parse_blocks( $content ) );
		if ( null === $controller ) {
			return false;
		}
		$attrs = is_array( $controller['attrs'] ?? null ) ? $controller['attrs'] : array();
		return array_key_exists( 'allowSubmissions', $attrs ) ? (bool) $attrs['allowSubmissions'] : true;
	}

	/**
	 * Build the stored result of a submission from the quiz's own answers.
	 *
	 * Every answer id must be an answer on the quiz, once. The hash is the md5 of
	 * the ids joined by commas, as scoring.js builds it. The score is the sum of
	 * the quiz's points for those answers. Typology quizzes score in the browser
	 * (parseSubmissionRequest) and send a group slug, so that score is kept: any
	 * score on a `typology` quiz, and a `groupN` slug on a `freeform` quiz that
	 * has one of GROUP_SCORER_BLOCKS.
	 *
	 * @param array $quiz         The quiz, from get_quiz_data(). Read it once to score many submissions.
	 * @param array $submission   Answer ids from the caller.
	 * @param mixed $client_score Score from the caller.
	 * @return array|\WP_Error `submission`, `hash`, `score`, and `points` (the sum
	 *                         of the quiz's points), or the error to return.
	 */
	public static function score_submission( array $quiz, array $submission, $client_score = null ) {
		$points  = $quiz['points'];
		$answers = array();
		foreach ( $submission as $answer_uuid ) {
			if ( ! is_string( $answer_uuid ) || ! array_key_exists( $answer_uuid, $points ) || in_array( $answer_uuid, $answers, true ) ) {
				return new \WP_Error(
					'invalid_submission',
					'ERROR: quiz_submit/400. Invalid quiz submission.',
					array( 'status' => 400 )
				);
			}
			$answers[] = $answer_uuid;
		}

		if ( array() === $answers ) {
			return new \WP_Error(
				'invalid_submission',
				'ERROR: quiz_submit/400. Invalid quiz submission.',
				array( 'status' => 400 )
			);
		}

		$total = 0;
		foreach ( $answers as $answer_uuid ) {
			$total += $points[ $answer_uuid ];
		}
		if ( is_float( $total ) && floor( $total ) === $total ) {
			$total = (int) $total;
		}

		$is_group_slug = is_string( $client_score ) && 1 === preg_match( '/^group\d+$/', $client_score );
		$keeps_client  = 'typology' === $quiz['type'] || ( 'freeform' === $quiz['type'] && $quiz['group_scorer'] && $is_group_slug );

		return array(
			'submission' => $answers,
			'hash'       => md5( implode( ',', $answers ) ),
			'score'      => $keeps_client ? $client_score : $total,
			'points'     => $total,
		);
	}

	/**
	 * Read the quiz type and the points of every answer block on a quiz.
	 *
	 * Follows the same references as Group_Capability::find_controller_block(),
	 * so scoring reads the answers that the quiz renders.
	 *
	 * @param int $quiz_id The quiz id.
	 * @return array `type` (controller type), `points` (answer uuid => points, in
	 *               the order of the quiz), and `group_scorer` (the quiz has one
	 *               of GROUP_SCORER_BLOCKS).
	 */
	public static function get_quiz_data( int $quiz_id ): array {
		$data = array(
			'type'         => 'quiz',
			'points'       => array(),
			'group_scorer' => false,
		);
		$post = get_post( $quiz_id );
		if ( ! $post instanceof \WP_Post || ! function_exists( 'parse_blocks' ) ) {
			return $data;
		}

		$blocks     = parse_blocks( (string) $post->post_content );
		$controller = Group_Capability::find_controller_block( $blocks );
		$type       = $controller['attrs']['type'] ?? null;
		if ( is_string( $type ) && '' !== $type ) {
			$data['type'] = $type;
		}
		$seen = array();
		self::collect_blocks( $blocks, $data, $seen );

		return $data;
	}

	/**
	 * Collect answer points and group scorer blocks from a parsed block tree.
	 *
	 * @param array               $blocks Parsed blocks.
	 * @param array               $data   Quiz data from get_quiz_data(), by reference.
	 * @param array<string, true> $seen   Visited reference keys, by reference.
	 */
	private static function collect_blocks( array $blocks, array &$data, array &$seen ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( 'prc-quiz/answer' === ( $block['blockName'] ?? '' ) && isset( $attrs['uuid'] ) && is_string( $attrs['uuid'] ) && '' !== $attrs['uuid'] ) {
				$value                            = $attrs['points'] ?? 0;
				$data['points'][ $attrs['uuid'] ] = is_numeric( $value ) ? $value + 0 : 0;
			}
			if ( in_array( $block['blockName'] ?? '', self::GROUP_SCORER_BLOCKS, true ) ) {
				$data['group_scorer'] = true;
			}
			$referenced = resolve_reference_blocks( $block, $seen );
			if ( array() !== $referenced ) {
				self::collect_blocks( $referenced, $data, $seen );
			}
			$inner = $block['innerBlocks'] ?? array();
			if ( is_array( $inner ) && array() !== $inner ) {
				self::collect_blocks( $inner, $data, $seen );
			}
		}
	}
}
