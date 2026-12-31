<?php
/**
 * The REST API class.
 *
 * This class is responsible for registering and handling the REST API endpoints for the quiz plugin.
 *
 * @package PRC\Platform\Quiz
 * @since 1.0.0
 * @version 1.0.0
 */

namespace PRC\Platform\Quiz;

use PRC\Primitives\Concurrency\Claim_Store;
use PRC\Primitives\Concurrency\Run_Result;
use PRC\Primitives\Concurrency\Table_Claim_Store;
use WP_REST_Request, WP_Error;

use function PRC\Primitives\Concurrency\run_once;

/**
 * The REST API class.
 *
 * This class is responsible for registering and handling the REST API endpoints for the quiz plugin.
 *
 * @package PRC\Platform\Quiz
 * @since 1.0.0
 * @version 1.0.0
 */
class Rest_API {
	/**
	 * Quickly disable the REST API in emergency situations.
	 *
	 * @var bool
	 */
	public static $rest_disabled = false;

	/**
	 * Quizzes loaded per query when collecting IDs for the Submissions sort.
	 *
	 * @var int
	 */
	private const LIBRARY_ID_BATCH_SIZE = 500;

	/**
	 * Seconds that one submission holds its run_once lease.
	 *
	 * Every Firebase request stops after `Archetypes::HTTP_TIMEOUT` (3) seconds. A
	 * group submission makes at most four requests (the archetype read, the group
	 * check, the group write, the archetype write) and two Google token fetches, one
	 * for each database handle. That is six requests, 18 seconds, plus a few seconds
	 * for the claim table and PHP. A request that dies leaves the lease for no longer
	 * than this. A unit test counts the requests and keeps the TTL above that sum plus 5 s.
	 *
	 * @var int
	 */
	private const SUBMISSION_LEASE_TTL = 30;

	/**
	 * Times a request that finds the lease busy checks again before it answers 409.
	 *
	 * @var int
	 */
	private const SUBMISSION_BUSY_ATTEMPTS = 20;

	/**
	 * Microseconds between those checks. Twenty checks wait two seconds at most.
	 *
	 * @var int
	 */
	private const SUBMISSION_BUSY_WAIT_US = 100000;

	/**
	 * Constructor.
	 *
	 * @param object $loader The loader.
	 */
	public function __construct( $loader ) {
		if ( null !== $loader ) {
			$loader->add_action( 'rest_api_init', $this, 'register_rest_endpoints' );
		}
	}

	/**
	 * Validate a quiz post ID.
	 *
	 * @param mixed $param The REST parameter value.
	 * @return bool
	 */
	private function is_valid_quiz_id( $param ) {
		return is_numeric( $param ) && 0 < absint( $param );
	}

	/**
	 * Load a quiz post that exists, is the quiz post type, and is published.
	 *
	 * @param int $quiz_id The quiz id.
	 * @return \WP_Post|WP_Error
	 */
	private function get_published_quiz( int $quiz_id ) {
		$post = get_post( $quiz_id );
		if ( ! $post || Plugin::$post_type !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'quiz_not_found',
				'ERROR: quiz/404. Quiz not found.',
				array( 'status' => 404 )
			);
		}

		return $post;
	}

	/**
	 * Read the controller block's Allow submissions setting from the quiz content.
	 *
	 * A missing attribute means the block default, which is on. Content without a
	 * controller block has no submit UI, so it accepts no submissions.
	 *
	 * @param \WP_Post $post The published quiz post.
	 * @return bool
	 */
	private function quiz_accepts_submissions( $post ): bool {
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
	 * Error for a quiz whose editor turned Allow submissions off.
	 *
	 * @param int    $quiz_id The quiz id.
	 * @param string $route   Route label for the error message.
	 * @return WP_Error
	 */
	private function submissions_closed_error( int $quiz_id, string $route ): WP_Error {
		return new \WP_Error(
			'quiz_submissions_closed',
			'ERROR: ' . $route . '/403. QUIZ_ID: ' . $quiz_id . '. This quiz is not accepting submissions.',
			array( 'status' => 403 )
		);
	}

	/**
	 * Resolve community-group capability from a quiz post.
	 *
	 * @param int $quiz_id Quiz post ID.
	 * @return array
	 */
	private function get_group_capability( int $quiz_id ): array {
		$post = get_post( $quiz_id );
		if ( ! $post instanceof \WP_Post ) {
			return Group_Capability::none();
		}
		return Group_Capability::from_content( (string) $post->post_content );
	}

	/**
	 * Register REST endpoints.
	 *
	 * @hook rest_api_init
	 */
	public function register_rest_endpoints() {
		register_rest_route(
			'prc-api/v3',
			'quiz/create-group',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_create_group' ),
				'args'                => array(
					'quizId' => array(
						'validate_callback' => function ( $param ) {
							return $this->is_valid_quiz_id( $param );
						},
					),
				),
				'permission_callback' => array( $this, 'authenticate_firebase_user' ),
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/get-group',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_quiz_group' ),
				'args'                => array(
					'groupId' => array(
						'validate_callback' => function ( $param ) {
							return is_string( $param );
						},
					),
					'quizId'  => array(
						'validate_callback' => function ( $param ) {
							return $this->is_valid_quiz_id( $param );
						},
					),
				),
				'permission_callback' => function () {
					return true;
				},
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_submit_quiz' ),
				'args'                => array(
					'quizId'  => array(
						'validate_callback' => function ( $param ) {
							return $this->is_valid_quiz_id( $param );
						},
					),
					'groupId' => array(
						'validate_callback' => function ( $param ) {
							return is_string( $param );
						},
					),
				),
				'permission_callback' => function () {
					return true;
				},
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/purge-archetypes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_purge_archetypes' ),
				'args'                => array(
					'quizId' => array(
						'validate_callback' => function ( $param ) {
							return $this->is_valid_quiz_id( $param );
						},
					),
				),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/library',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_quiz_library' ),
				'args'                => array(
					'page'           => array(
						'type'    => 'integer',
						'default' => 1,
					),
					'per_page'       => array(
						'type'    => 'integer',
						'default' => 20,
					),
					'search'         => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'status'         => array(
						'type'              => 'string',
						'default'           => 'publish,draft,pending,private',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'orderby'        => array(
						'type'    => 'string',
						'default' => 'date',
						'enum'    => array( 'date', 'modified', 'title', 'submissions', 'questions' ),
					),
					'order'          => array(
						'type'    => 'string',
						'default' => 'desc',
						'enum'    => array( 'asc', 'desc', 'ASC', 'DESC' ),
					),
					'quiz_type'      => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'display_type'   => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'research_team'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'groups_enabled' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'watchingOnly'   => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
					'activeEditors'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				),
				'permission_callback' => function () {
					return current_user_can( Quiz_List::get_capability() );
				},
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/audiences',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'restfully_list_audiences' ),
					'args'                => array(
						'quiz_id' => array(
							'required' => true,
							'type'     => 'integer',
						),
					),
					'permission_callback' => array( $this, 'can_edit_quiz_from_request' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'restfully_delete_audience' ),
					'args'                => array(
						'quiz_id'      => array(
							'required' => true,
							'type'     => 'integer',
						),
						'verification' => array(
							'required' => false,
							'type'     => 'string',
						),
						'key'          => array(
							'required' => false,
							'type'     => 'string',
						),
					),
					'permission_callback' => array( $this, 'can_edit_quiz_from_request' ),
				),
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/build-audience',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_build_audience' ),
				'args'                => array(
					'quiz_id'      => array(
						'required' => true,
						'type'     => 'integer',
					),
					'verification' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'verified',
					),
				),
				'permission_callback' => array( $this, 'can_edit_quiz_from_request' ),
			)
		);
		register_rest_route(
			'prc-api/v3',
			'quiz/audience-jobs/(?P<job_id>qz_[a-z0-9]{13,32})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_audience_job' ),
				'args'                => array(
					'job_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
				'permission_callback' => array( $this, 'can_access_audience_job' ),
			)
		);
	}

	/**
	 * Whether the current user can edit the quiz named in the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_edit_quiz_from_request( WP_REST_Request $request ): bool {
		$quiz_id = (int) $request->get_param( 'quiz_id' );
		return $quiz_id > 0 && current_user_can( 'edit_post', $quiz_id );
	}

	/**
	 * GET quiz/audiences
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function restfully_list_audiences( WP_REST_Request $request ) {
		$quiz_id = (int) $request->get_param( 'quiz_id' );
		$post    = get_post( $quiz_id );
		if ( ! $post || Plugin::$post_type !== $post->post_type ) {
			return new WP_Error(
				'invalid_quiz',
				'Quiz not found.',
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response( Audience_Service::list_for_quiz( $quiz_id ) );
	}

	/**
	 * POST quiz/build-audience — start an async audience job.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function restfully_build_audience( WP_REST_Request $request ) {
		$quiz_id          = (int) $request->get_param( 'quiz_id' );
		$raw_verification = $request->get_param( 'verification' );
		$verification     = is_string( $raw_verification ) && '' !== $raw_verification
			? $raw_verification
			: 'verified';

		$result = Audience_Service::start_job( $quiz_id, $verification );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 202 );
	}

	/**
	 * GET quiz/audience-jobs/{job_id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function restfully_get_audience_job( WP_REST_Request $request ) {
		if ( ! class_exists( '\PRC\Platform\Email_Builder\Audience_Job' ) ) {
			return new WP_Error(
				'missing_email_builder',
				'Email Builder is required to poll quiz audience jobs.',
				array( 'status' => 500 )
			);
		}

		$view = \PRC\Platform\Email_Builder\Audience_Job::status( (string) $request['job_id'] );
		if ( is_wp_error( $view ) ) {
			return $view;
		}

		return rest_ensure_response( $view );
	}

	/**
	 * Whether the current user can poll the named quiz audience job.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function can_access_audience_job( WP_REST_Request $request ): bool {
		if ( ! class_exists( '\PRC\Platform\Email_Builder\Audience_Job' ) ) {
			return false;
		}
		$job = get_option(
			\PRC\Platform\Email_Builder\Audience_Job::job_option_key( (string) $request['job_id'] ),
			null
		);
		if ( ! is_array( $job ) ) {
			return current_user_can( 'edit_posts' );
		}

		return \PRC\Platform\Email_Builder\Audience_Job::current_user_can_access( $job );
	}

	/**
	 * DELETE quiz/audiences
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function restfully_delete_audience( WP_REST_Request $request ) {
		$quiz_id      = (int) $request->get_param( 'quiz_id' );
		$verification = $request->get_param( 'verification' );
		$key          = $request->get_param( 'key' );

		if ( empty( $verification ) && empty( $key ) ) {
			return new WP_Error(
				'missing_audience_identity',
				'Provide verification or key.',
				array( 'status' => 400 )
			);
		}

		$result = Audience_Service::delete(
			$quiz_id,
			is_string( $verification ) ? $verification : null,
			is_string( $key ) ? $key : null
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Permission callback — verifies the X-PRC-User-Token Firebase ID token.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return bool|WP_Error
	 */
	public function authenticate_firebase_user( WP_REST_Request $request ) {
		$result = ( new \PRC\Platform\Firebase() )->authorize_rest_request( $request );
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = (int) ( $data['status'] ?? 401 );
			return new WP_Error(
				$result->get_error_code(),
				'ERROR: group_create/' . $status . '. ' . $result->get_error_message(),
				array( 'status' => $status )
			);
		}
		return true;
	}

	/**
	 * Extract a Turnstile captcha token from a create-group request body.
	 *
	 * @param array $data Decoded JSON body.
	 */
	protected function get_captcha_token_from_request_data( array $data ): string {
		$token = isset( $data['captchaToken'] ) ? (string) $data['captchaToken'] : '';
		if ( '' !== $token ) {
			return $token;
		}

		if (
			isset( $data['fields'] ) &&
			is_array( $data['fields'] ) &&
			function_exists( '\\PRC\\Platform\\find_captcha_token_in_form_fields' )
		) {
			return \PRC\Platform\find_captcha_token_in_form_fields( $data['fields'] );
		}

		return '';
	}

	/**
	 * Verify a Turnstile captcha token for group-create requests.
	 *
	 * Off-platform (missing helper) or unconfigured Turnstile secrets allow
	 * continuation — matching the shared platform contract.
	 *
	 * @param string $token Client-supplied captcha token.
	 * @return true|WP_Error
	 */
	protected function verify_group_create_captcha( string $token ) {
		if ( ! function_exists( '\\PRC\\Platform\\verify_captcha' ) ) {
			return true;
		}

		$remote_ip = function_exists( '\\PRC\\Platform\\get_client_ip' )
			? \PRC\Platform\get_client_ip()
			: '';

		if ( ! \PRC\Platform\verify_captcha( $token, '' !== $remote_ip ? $remote_ip : null ) ) {
			return new WP_Error(
				'captcha_failed',
				'ERROR: group_create/403. Captcha verification failed.',
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Create a group.
	 *
	 * @param string $group_name The group name.
	 * @param int    $owner_id The owner id.
	 * @param int    $quiz_id The quiz id.
	 * @param array  $clusters The clusters data.
	 * @param array  $answers All answer uuids for the quiz.
	 * @return string|WP_Error
	 */
	public function create_group( $group_name, $owner_id, $quiz_id = false, $clusters = array(), $answers = array() ) {
		if ( false === $quiz_id ) {
			return new WP_Error(
				'invalid_quiz_id',
				'ERROR: group_create/400. Invalid quiz id.',
				array( 'status' => 400 )
			);
		}
		if ( empty( $clusters ) ) {
			return new WP_Error(
				'no_clusters',
				'ERROR: group_create/404. No clusters found.',
				array( 'status' => 404 )
			);
		}

		$groups = new Groups(
			array(
				'quiz_id'    => $quiz_id,
				'group_name' => $group_name,
				'owner_id'   => $owner_id,
			)
		);

		$new_group_id = $groups->create_group(
			$clusters,
			$answers,
		);

		if ( is_wp_error( $new_group_id ) ) {
			return $new_group_id;
		}

		// Clear any short-lived missing sentinel so early URL visitors recover.
		Object_Cache::invalidate_group_data( (string) $new_group_id );

		$group_url = $groups->generate_group_url();

		return array(
			'group_id'  => $new_group_id,
			'group_url' => $group_url,
		);
	}

	/**
	 * Update a group.
	 *
	 * @param string      $quiz_id The quiz id.
	 * @param string      $group_id The group id.
	 * @param array       $submission The submission.
	 * @param string      $score The score / cluster identifier.
	 * @param string|null $submission_id The client-generated submission id, or null for a counter increment.
	 * @return true|WP_Error
	 */
	public function update_group( $quiz_id, $group_id, $submission, $score, $submission_id = null ) {
		$groups = new Groups(
			array(
				'quiz_id'  => $quiz_id,
				'group_id' => $group_id,
			)
		);

		$existing_group = $groups->group_exists();

		if ( is_wp_error( $existing_group ) ) {
			return $existing_group;
		}

		if ( false === $existing_group ) {
			return new WP_Error(
				'group_not_found',
				'Group not found.',
				array( 'status' => 404 )
			);
		}

		$success = $groups->update_group( $submission, $score, $submission_id );

		if ( is_wp_error( $success ) ) {
			return $success;
		}

		if ( true !== $success ) {
			return new WP_Error(
				'group_not_updated',
				'Group could not be updated.',
				array( 'status' => 500 )
			);
		}

		Object_Cache::invalidate_group_data( (string) $group_id );

		return true;
	}

	/**
	 * Get the run_once key for one quiz submission.
	 *
	 * @param int    $quiz_id       The quiz id.
	 * @param string $submission_id The client-generated submission id.
	 * @return string
	 */
	protected function get_submission_run_key( $quiz_id, $submission_id ) {
		return 'quiz_' . $quiz_id . '_' . $submission_id;
	}

	/**
	 * Get the claim store that keeps the final result of each submission.
	 *
	 * @return Claim_Store
	 */
	protected function get_submission_claim_store(): Claim_Store {
		return new Table_Claim_Store();
	}

	/**
	 * Validate a client-generated submission id.
	 *
	 * @param mixed $submission_id The submission id.
	 * @return bool
	 */
	protected function is_valid_submission_id( $submission_id ) {
		return is_string( $submission_id ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{8,128}$/', $submission_id );
	}

	/**
	 * Create a group.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string|false
	 */
	public function restfully_create_group( WP_REST_Request $request ) {
		$quiz_id = absint( $request->get_param( 'quizId' ) );
		$quiz    = $this->get_published_quiz( $quiz_id );

		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}

		$data = json_decode( $request->get_body(), true );
		if ( empty( $data ) || ! is_array( $data ) ) {
			return new \WP_Error( 'invalid_data', 'ERROR: group_create/400. Invalid data.', array( 'status' => 400 ) );
		}

		$captcha_check = $this->verify_group_create_captcha(
			$this->get_captcha_token_from_request_data( $data )
		);
		if ( is_wp_error( $captcha_check ) ) {
			return $captcha_check;
		}

		$owner_id = \PRC\Platform\Firebase::get_request_uid( $request );
		if ( '' === $owner_id ) {
			return new \WP_Error(
				'invalid_token',
				'ERROR: group_create/401. Invalid authentication token.',
				array( 'status' => 401 )
			);
		}

		$capability = $this->get_group_capability( $quiz_id );
		if ( empty( $capability['allowed'] ) ) {
			return new \WP_Error(
				'groups_not_allowed',
				'ERROR: group_create/403. This quiz cannot use community groups. Use a typology quiz or add score buckets first.',
				array( 'status' => 403 )
			);
		}

		$group_name = $data['groupName'];
		$answers    = $data['answers'];
		$clusters   = isset( $data['clusters'] ) && is_array( $data['clusters'] ) ? $data['clusters'] : array();
		if ( array() === $clusters && 'buckets' === $capability['source'] ) {
			$clusters = $capability['clusters'];
		}

		$result = $this->create_group(
			$group_name,
			$owner_id,
			$quiz_id,
			$clusters,
			$answers
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Optionally seed the group with the owner's own submission when creating
		// a group from the results page (owner_submission and owner_score present).
		$owner_submission = isset( $data['ownerSubmission'] ) && is_array( $data['ownerSubmission'] ) ? $data['ownerSubmission'] : null;
		$owner_score      = isset( $data['ownerScore'] ) ? $data['ownerScore'] : null;

		if ( ! empty( $owner_submission ) && null !== $owner_score && '' !== $owner_score && $this->quiz_accepts_submissions( $quiz ) ) {
			$fallback      = is_string( $owner_score ) ? $owner_score : (string) $result['group_id'];
			$group_cluster = Group_Capability::resolve_cluster_key( $owner_score, $capability, $fallback );
			if ( is_string( $group_cluster ) && '' !== $group_cluster ) {
				$this->update_group( $quiz_id, $result['group_id'], $owner_submission, $group_cluster );
			}
		}

		return $result;
	}

	/**
	 * Handle scoring the user submission, return hash id.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string|false
	 */
	public function restfully_submit_quiz( WP_REST_Request $request ) {
		$start_time = microtime( true );
		$success    = false;
		$quiz_id    = absint( $request->get_param( 'quizId' ) );

		if ( true === self::$rest_disabled ) {
			return new \WP_Error(
				'quiz-submission-error',
				'ERROR: quiz_submit/403. QUIZ_ID: ' . $quiz_id . '. Quiz submissions are currently disabled. Your submission has been saved locally, please wait and try again at a later time.'
			);
		}

		$quiz = $this->get_published_quiz( $quiz_id );

		if ( is_wp_error( $quiz ) ) {
			return $quiz;
		}

		if ( ! $this->quiz_accepts_submissions( $quiz ) ) {
			return $this->submissions_closed_error( $quiz_id, 'quiz_submit' );
		}

		$user_data = json_decode( $request->get_body(), true );

		if ( ! is_array( $user_data ) ) {
			return new \WP_Error(
				'invalid_data',
				'ERROR: quiz_submit/400. Invalid submission data.',
				array( 'status' => 400 )
			);
		}

		$archetype_hash = $user_data['hash'] ?? null;
		$submission     = $user_data['userSubmission'] ?? null;
		$score          = $user_data['score'] ?? null;
		$submission_id  = isset( $user_data['submissionId'] )
			? sanitize_text_field( (string) $user_data['submissionId'] )
			: null;

		if ( ! Archetypes::is_valid_hash( $archetype_hash ) || ! is_array( $submission ) ) {
			return new \WP_Error(
				'invalid_submission',
				'ERROR: quiz_submit/400. Invalid quiz submission.',
				array( 'status' => 400 )
			);
		}

		if ( null !== $submission_id && ! $this->is_valid_submission_id( $submission_id ) ) {
			return new \WP_Error(
				'invalid_submission_id',
				'ERROR: quiz_submit/400. Invalid submission id.',
				array( 'status' => 400 )
			);
		}

		$group_id = $request->get_param( 'groupId' );

		if ( null === $submission_id ) {
			return $this->respond_to_submission(
				$this->process_quiz_submission( $quiz_id, $archetype_hash, $submission, $score, $group_id, $start_time )
			);
		}

		$outcome  = null;
		$attempts = 0;
		do {
			$result = run_once(
				$this->get_submission_run_key( $quiz_id, $submission_id ),
				function () use ( &$outcome, $quiz_id, $archetype_hash, $submission, $score, $group_id, $start_time, $submission_id ): Run_Result {
					$outcome = $this->process_quiz_submission( $quiz_id, $archetype_hash, $submission, $score, $group_id, $start_time, $submission_id );
					if ( is_wp_error( $outcome ) ) {
						return Run_Result::retryable( $outcome->get_error_code() );
					}
					if ( $this->is_unpersisted_outcome( $outcome ) ) {
						return Run_Result::retryable( 'unpersisted' );
					}
					return Run_Result::final( (string) wp_json_encode( $outcome ) );
				},
				$this->get_submission_claim_store(),
				self::SUBMISSION_LEASE_TTL
			);
		} while ( Run_Result::BUSY === $result->status && $this->wait_for_busy_submission( ++$attempts ) );

		if ( Run_Result::BUSY === $result->status ) {
			return new \WP_Error(
				'submission_processing',
				'ERROR: quiz_submit/409. This quiz submission is already being processed.',
				array( 'status' => 409 )
			);
		}

		if ( ! $result->ran && Run_Result::FINAL === $result->status ) {
			$stored = json_decode( $result->value, true );
			if ( is_array( $stored ) ) {
				return rest_ensure_response( array_merge( $stored, array( 'idempotent' => true ) ) );
			}
		}

		if ( null === $outcome ) {
			return new \WP_Error(
				'submission_unavailable',
				'ERROR: quiz_submit/503. This quiz submission could not be checked. Please try again in a few minutes.',
				array( 'status' => 503 )
			);
		}

		return $this->respond_to_submission( $outcome );
	}

	/**
	 * Wait a moment while another request holds the lease for this submission.
	 *
	 * The other request usually finishes in milliseconds. Checking again lets this
	 * request replay its stored result, or take over when it stored none.
	 *
	 * @param int $attempt Which check this is, from 1.
	 * @return bool True to check again, false to answer 409.
	 */
	protected function wait_for_busy_submission( int $attempt ): bool {
		if ( $attempt > self::SUBMISSION_BUSY_ATTEMPTS ) {
			return false;
		}
		usleep( self::SUBMISSION_BUSY_WAIT_US );
		return true;
	}

	/**
	 * Tell whether a submission was answered without being saved.
	 *
	 * A normal quiz still shows in-session results when Firebase is down, and
	 * answers `persisted: false`. That answer must not become the stored result,
	 * or a retry after Firebase recovers would replay it and never count.
	 *
	 * @param array|WP_Error $outcome Response data, or the error to return.
	 * @return bool True when the outcome says `persisted` is false.
	 */
	protected function is_unpersisted_outcome( $outcome ): bool {
		return is_array( $outcome ) && array_key_exists( 'persisted', $outcome ) && false === $outcome['persisted'];
	}

	/**
	 * Turn the outcome of one submission into a REST response.
	 *
	 * @param array|WP_Error $outcome Response data, or the error to return.
	 * @return \WP_REST_Response|WP_Error
	 */
	protected function respond_to_submission( $outcome ) {
		return is_wp_error( $outcome ) ? $outcome : rest_ensure_response( $outcome );
	}

	/**
	 * Count one quiz submission: group tally, then archetype.
	 *
	 * Runs at most once per submission id, inside run_once(). It has no marker
	 * code of its own.
	 *
	 * @param int         $quiz_id        The quiz id.
	 * @param string      $archetype_hash The archetype hash.
	 * @param array       $submission     The answers.
	 * @param mixed       $score          The score.
	 * @param mixed       $group_id       The group id from the request.
	 * @param float       $start_time     Request start, from microtime( true ).
	 * @param string|null $submission_id The submission id, which keys the group node, or null.
	 * @return array|WP_Error Response data, or the error to return.
	 */
	protected function process_quiz_submission( $quiz_id, $archetype_hash, $submission, $score, $group_id, $start_time, $submission_id = null ) {
		// Per-IP rate limiting: 100 submissions per quiz per minute (fixed window).
		// Runs inside run_once(), after a stored result is replayed, so replays
		// do not consume throttle slots. Fail open when the platform helper is absent.
		if ( function_exists( '\\PRC\\Platform\\rate_limit_hit' ) ) {
			$client_ip = function_exists( '\\PRC\\Platform\\get_client_ip' )
				? \PRC\Platform\get_client_ip()
				: '';
			if ( '' === $client_ip ) {
				$client_ip = 'unknown';
			}
			$throttle_key = 'prc_quiz_submit_' . md5( $client_ip . '_' . $quiz_id );
			if ( \PRC\Platform\rate_limit_hit(
				$throttle_key,
				Object_Cache::THROTTLE_LIMIT,
				Object_Cache::THROTTLE_WINDOW,
				Object_Cache::THROTTLE_GROUP
			) ) {
				return new \WP_Error(
					'rate_limited',
					'Too many submissions. Please try again later.',
					array( 'status' => 429 )
				);
			}
		}

		$is_group = ! empty( $group_id ) && is_string( $group_id );

		$archetypes = new Archetypes(
			array(
				'quiz_id' => $quiz_id,
				'hash'    => $archetype_hash,
			)
		);

		$firebase_available = $archetypes->is_available();

		// Group quizzes require Firebase to update shared tallies — hard-fail when unavailable.
		if ( $is_group && ! $firebase_available ) {
			return new \WP_Error(
				'group-submission-error',
				'Group results could not be saved because the results service is temporarily unavailable. Please try again in a few minutes.',
				array( 'status' => 503 )
			);
		}

		$group_cluster = null;
		if ( $is_group ) {
			$capability    = $this->get_group_capability( $quiz_id );
			$group_cluster = Group_Capability::resolve_cluster_key( $score, $capability, $archetype_hash );
			if ( ! is_string( $group_cluster ) || '' === $group_cluster ) {
				return new \WP_Error(
					'group-submission-error',
					'An error occurred when updating this group. The submission score could not be matched to a result group.',
					array( 'status' => 400 )
				);
			}
		}

		$end_time = microtime( true );
		// Get the end time in seconds with microseconds.
		$execution_time = ( $end_time - $start_time ) / 60;
		$response_data  = array(
			'hash' => $archetype_hash,
			'time' => $execution_time,
		);

		// Normal quizzes can still show in-session results without Firebase persistence.
		if ( ! $firebase_available ) {
			$response_data['persisted'] = false;

			return $response_data;
		}

		// Read the archetype before any group write. A failed read returns
		// 500, stores no result, and does not add the reader to the group, so
		// a retry of this submissionId counts once.
		$existing_archetype = $archetypes->get_archetype();
		if ( is_wp_error( $existing_archetype ) ) {
			return new \WP_Error( 'quiz-submission-error', 'ERROR: quiz_submit/500. ' . $existing_archetype->get_error_message(), array( 'status' => 500 ) );
		}

		if ( $is_group ) {
			$updated = $this->update_group( $quiz_id, $group_id, $submission, $group_cluster, $submission_id );
			if ( true !== $updated ) {
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				return new \WP_Error(
					'group-submission-error',
					'An error occurred when updating this group. We have saved your answers and your place. Wait a few minutes and try again, if you still encounter issues please contact technical support.',
					array( 'status' => 500 )
				);
			}
		}

		if ( false === $existing_archetype ) {
			$success = $archetypes->create_archetype( $submission, $score, $submission_id );
		} else {
			// Atomic increment, sent after the response is flushed. A failure is logged, not shown to the visitor.
			Submission_Counts::after_response(
				static function () use ( $archetypes, $quiz_id, $submission_id ): void {
					$hit = $archetypes->log_archetype_hit( $submission_id );
					if ( is_wp_error( $hit ) ) {
						Submission_Counts::log_failure( 'archetype hit quiz ' . $quiz_id, $hit );
					}
				}
			);
			$success = true;
		}

		if ( is_wp_error( $success ) ) {
			return new \WP_Error( 'quiz-submission-error', 'ERROR: quiz_submit/500. ' . $success->get_error_message(), array( 'status' => 500 ) );
		}

		$response_data['persisted'] = true;

		do_action( 'prc_quiz_log_submission', $quiz_id );

		return $response_data;
	}

	/**
	 * Get a quiz group.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string|false
	 */
	public function restfully_get_quiz_group( WP_REST_Request $request ) {
		$group_id = $request->get_param( 'groupId' );
		$quiz_id  = absint( $request->get_param( 'quizId' ) );
		$group    = $this->get_group( $group_id, $quiz_id > 0 ? $quiz_id : null );

		return rest_ensure_response( $group );
	}

	/**
	 * Get a group results url.
	 *
	 * @param string $group_id The group id.
	 * @param string $quiz_id The quiz id.
	 * @return string|WP_Error
	 */
	protected function get_group_results_url( $group_id, $quiz_id ) {
		$permalink = get_permalink( $quiz_id );
		if ( ! $permalink ) {
			return new \WP_Error( 'group_results_url_error', 'ERROR: group_results_url/404. QUIZ_ID: ' . $quiz_id . '. Could not get permalink for quiz id: ' . $quiz_id );
		}
		return $permalink . 'results/?group=' . $group_id;
	}

	/**
	 * Get a group.
	 *
	 * @param string   $group_id The group id.
	 * @param int|null $quiz_id  Optional quiz post ID. Required for Firebase RTDB lookup under quiz/{id}/groups/{group}.
	 * @return array|WP_Error
	 */
	public function get_group( $group_id, $quiz_id = null ) {
		$args = array(
			'group_id' => $group_id,
		);
		if ( null !== $quiz_id && (int) $quiz_id > 0 ) {
			$args['quiz_id'] = (int) $quiz_id;
		}

		$groups = new Groups( $args );
		$group  = $groups->get_group();
		if ( is_wp_error( $group ) ) {
			return $group;
		}
		if ( ! $group ) {
			return new \WP_Error( 'group_not_found', 'ERROR: group_get/404. GROUP_ID: ' . $group_id . '. Group not found, please check the url you were given by your group administrator.', array( 'status' => 404 ) );
		}
		// Ensure group is cast as an object.
		$group = (object) $group;

		// Guard against malformed Firebase payloads missing quiz_id (PRC-PLATFORM-PHP-RG).
		$resolved_quiz_id = null;
		if ( isset( $group->quiz_id ) && '' !== $group->quiz_id && null !== $group->quiz_id ) {
			$resolved_quiz_id = (int) $group->quiz_id;
		} elseif ( null !== $quiz_id && (int) $quiz_id > 0 ) {
			$resolved_quiz_id = (int) $quiz_id;
		}

		if ( null === $resolved_quiz_id || $resolved_quiz_id <= 0 ) {
			return new \WP_Error(
				'quiz_not_found',
				'ERROR: group_get/404. GROUP_ID: ' . $group_id . '. Group is missing quiz_id; pass quizId or contact technical support.',
				array( 'status' => 404 )
			);
		}

		if ( null === get_post( $resolved_quiz_id ) ) {
			return new \WP_Error( 'quiz_not_found', 'ERROR: group_get/404. QUIZ_ID: ' . $resolved_quiz_id . '. Quiz not found, please contact technical support.', array( 'status' => 404 ) );
		}

		$typology_groups = self::decode_group_field( $group->typology_groups ?? null );
		if ( empty( $typology_groups ) && isset( $group->clusters ) ) {
			$typology_groups = self::decode_group_field( $group->clusters );
		}
		$answers = self::decode_group_field( $group->answers ?? null );

		$group_results_url = $this->get_group_results_url( $group_id, $resolved_quiz_id );
		$resolved_group_id = isset( $group->group_id ) ? $group->group_id : $group_id;

		return array(
			'group_id'        => $resolved_group_id,
			'name'            => $group->name ?? '',
			'quiz_id'         => $resolved_quiz_id,
			'created'         => $group->created ?? '',
			'typology_groups' => $typology_groups,
			'answers'         => $answers,
			'total'           => isset( $group->total ) ? (int) $group->total : 0,
			'results_url'     => is_wp_error( $group_results_url ) ? null : $group_results_url,
			'group_url'       => get_permalink( $resolved_quiz_id ) . '?group=' . $resolved_group_id,
			'quiz_name'       => get_the_title( $resolved_quiz_id ),
		);
	}

	/**
	 * Decode a group field that may already be an array (Firebase) or a JSON string (legacy).
	 *
	 * @param mixed $value Raw field value.
	 * @return array
	 */
	private static function decode_group_field( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && '' !== $value ) {
			$decoded = json_decode( $value, true );
			return is_array( $decoded ) ? $decoded : array();
		}
		return array();
	}

	/**
	 * Purge the archetypes.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string|WP_Error
	 */
	public function restfully_purge_archetypes( WP_REST_Request $request ) {
		$quiz_id = absint( $request->get_param( 'quizId' ) );
		// Check user has manage_options capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'purge_archetypes_error', 'ERROR: purge_archetypes/403. You do not have permission to purge archetypes.', array( 'status' => 403 ) );
		}
		// Check if quiz id is valid.
		if ( empty( $quiz_id ) ) {
			return new \WP_Error( 'purge_archetypes_error', 'ERROR: purge_archetypes/400. Quiz ID is required.', array( 'status' => 400 ) );
		}
		// Check that post exists and is of quiz type.
		$post = get_post( $quiz_id );
		if ( ! $post || Plugin::$post_type !== $post->post_type ) {
			return new \WP_Error( 'purge_archetypes_error', 'ERROR: purge_archetypes/404. Quiz not found.', array( 'status' => 404 ) );
		}

		$archetypes   = new Archetypes(
			array(
				'quiz_id' => $quiz_id,
			)
		);
		$purge_result = $archetypes->purge_archetypes();

		if ( is_wp_error( $purge_result ) ) {
			return $purge_result;
		}

		return rest_ensure_response(
			array(
				'message'      => 'Archetypes purged successfully for quiz: ' . $quiz_id,
				'purge_result' => $purge_result,
			)
		);
	}

	/**
	 * List quizzes for the DataViews admin screen.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return \WP_REST_Response
	 */
	public function restfully_get_quiz_library( WP_REST_Request $request ) {
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		$statuses = array_values(
			array_filter(
				array_map( 'sanitize_key', explode( ',', (string) $request->get_param( 'status' ) ) )
			)
		);
		if ( empty( $statuses ) ) {
			$statuses = array( 'publish', 'draft', 'pending', 'private' );
		}

		$query_args = array(
			'post_type'              => Plugin::$post_type,
			'post_status'            => $statuses,
			'perm'                   => 'editable',
			'posts_per_page'         => $per_page,
			'paged'                  => $page,
			'no_found_rows'          => false,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
		);

		$order   = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'ASC' : 'DESC';
		$orderby = (string) $request->get_param( 'orderby' );

		// Counts live in Firebase, so this sort cannot be a SQL ORDER BY. It runs
		// after the filtered query, in PHP, on cached totals.
		$sort_by_submissions = 'submissions' === $orderby;

		switch ( $orderby ) {
			case 'submissions':
				$query_args['orderby'] = 'date';
				break;
			case 'questions':
				$query_args['orderby']  = 'meta_value_num';
				$query_args['meta_key'] = Quiz_List::META_QUESTION_COUNT; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				break;
			case 'title':
			case 'modified':
				$query_args['orderby'] = $orderby;
				break;
			default:
				$query_args['orderby'] = 'date';
				break;
		}
		$query_args['order'] = $order;

		$meta_query = $this->build_library_meta_query( $request );
		if ( ! empty( $meta_query ) ) {
			$query_args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		// Sorting or filtering on mirrored meta keys would hide quizzes whose
		// meta has not been written yet.
		if ( isset( $query_args['meta_key'] ) || ! empty( $meta_query ) ) {
			Quiz_List::run_backfill_batch();
		}

		$research_team = (string) $request->get_param( 'research_team' );
		if ( '' !== $research_team && taxonomy_exists( 'research-teams' ) ) {
			$slugs = array_values(
				array_filter( array_map( 'sanitize_title', explode( ',', $research_team ) ) )
			);
			if ( ! empty( $slugs ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				$query_args['tax_query'] = array(
					array(
						'taxonomy' => 'research-teams',
						'field'    => 'slug',
						'terms'    => $slugs,
					),
				);
			}
		}

		// Shell providers (Working on / Active editors / Workflow) map request args → WP_Query.
		$query_args = apply_filters(
			'prc_wp_admin_dataview_query_args',
			$query_args,
			$request,
			Plugin::$post_type
		);

		$search = (string) $request->get_param( 'search' );
		if ( class_exists( '\PRC\Platform\Wp_Admin_Dataview\Search_Query' ) ) {
			$query_args = \PRC\Platform\Wp_Admin_Dataview\Search_Query::apply( $query_args, $search, $statuses );
		} elseif ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$query = $sort_by_submissions
			? $this->query_library_sorted_by_submissions( $query_args, $order, $per_page, $page )
			: new \WP_Query( $query_args );

		$summaries = Submission_Counts::get_summaries( wp_list_pluck( $query->posts, 'ID' ) );

		$rows = array_map(
			function ( $post ) use ( $summaries ) {
				return apply_filters(
					'prc_wp_admin_dataview_shape_row',
					$this->shape_library_row( $post, $summaries[ (int) $post->ID ] ?? array() ),
					$post,
					Plugin::$post_type
				);
			},
			$query->posts
		);

		$response = rest_ensure_response( $rows );
		$response->header( 'X-WP-Total', (string) (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (string) (int) $query->max_num_pages );

		return $response;
	}

	/**
	 * Run the library query sorted by total submissions, then paginate.
	 *
	 * Runs the fully filtered query for IDs only, sorts the IDs in PHP on the
	 * cached Firebase totals, slices the requested page, and loads just that
	 * page's posts. Paging stays correct because the total and page count come
	 * from the full filtered ID list. Fine at quiz-library scale (wp-admin only).
	 *
	 * @param array  $query_args Fully built, filtered WP_Query args for the list.
	 * @param string $order      ASC or DESC.
	 * @param int    $per_page   Page size.
	 * @param int    $page       1-based page number.
	 * @return \WP_Query Page query with `found_posts` and `max_num_pages` set for the full list.
	 */
	private function query_library_sorted_by_submissions( array $query_args, string $order, int $per_page, int $page ): \WP_Query {
		$ids   = $this->get_all_library_ids( $query_args );
		$ids   = Submission_Counts::sort_ids_by_total( $ids, $order );
		$total = count( $ids );

		$page_ids = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

		$page_query = new \WP_Query(
			array(
				'post_type'              => $query_args['post_type'],
				'post_status'            => $query_args['post_status'],
				'post__in'               => array() === $page_ids ? array( 0 ) : $page_ids,
				'orderby'                => 'post__in',
				'posts_per_page'         => max( 1, count( $page_ids ) ),
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
			)
		);

		$page_query->found_posts   = $total;
		$page_query->max_num_pages = (int) ceil( $total / $per_page );

		return $page_query;
	}

	/**
	 * Load every quiz ID matching the filtered library query, in bounded pages.
	 *
	 * @param array $query_args Fully built, filtered WP_Query args for the list.
	 * @return int[]
	 */
	private function get_all_library_ids( array $query_args ): array {
		$batch_args = array_merge(
			$query_args,
			array(
				'fields'                 => 'ids',
				'posts_per_page'         => self::LIBRARY_ID_BATCH_SIZE,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		// Date or search relevance ties would otherwise reorder between batches and drop or repeat IDs.
		// Callers re-sort the IDs, so a unique order is all the batches need.
		$batch_args['orderby'] = array( 'ID' => 'DESC' );
		unset( $batch_args['order'] );

		$ids      = array();
		$paged    = 1;
		$has_more = true;
		while ( $has_more ) {
			$batch_args['paged'] = $paged;
			$batch               = array_map( 'intval', ( new \WP_Query( $batch_args ) )->posts );
			$ids                 = array_merge( $ids, $batch );
			$has_more            = count( $batch ) === self::LIBRARY_ID_BATCH_SIZE;
			++$paged;
		}

		return $ids;
	}

	/**
	 * Build the meta_query for the library list filters.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return array
	 */
	private function build_library_meta_query( WP_REST_Request $request ): array {
		$meta_query = array();

		$quiz_type = array_values(
			array_filter( array_map( 'sanitize_key', explode( ',', (string) $request->get_param( 'quiz_type' ) ) ) )
		);
		if ( ! empty( $quiz_type ) ) {
			$meta_query[] = array(
				'key'     => Quiz_List::META_TYPE,
				'value'   => $quiz_type,
				'compare' => 'IN',
			);
		}

		$display_type = array_values(
			array_filter( array_map( 'sanitize_key', explode( ',', (string) $request->get_param( 'display_type' ) ) ) )
		);
		if ( ! empty( $display_type ) ) {
			$meta_query[] = array(
				'key'     => Quiz_List::META_DISPLAY_TYPE,
				'value'   => $display_type,
				'compare' => 'IN',
			);
		}

		$groups_enabled = (string) $request->get_param( 'groups_enabled' );
		if ( '' !== $groups_enabled ) {
			$meta_query[] = array(
				'key'     => Quiz_List::META_GROUPS_ENABLED,
				'value'   => in_array( $groups_enabled, array( '1', 'true' ), true ) ? '1' : '0',
				'compare' => '=',
			);
		}

		return $meta_query;
	}

	/**
	 * Shape a quiz post into a library row for the DataViews UI.
	 *
	 * Falls back to parsing block markup when the list meta has not been synced
	 * yet, and stores the result so later requests read it from meta.
	 *
	 * @param \WP_Post $post    The quiz post.
	 * @param array    $summary Submission summary (`total`, `first_24_hours`, `first_week`) from `Submission_Counts::get_summaries()`.
	 * @return array
	 */
	private function shape_library_row( \WP_Post $post, array $summary = array() ): array {
		$type = (string) get_post_meta( $post->ID, Quiz_List::META_TYPE, true );

		if ( '' === $type ) {
			$parsed = Quiz_List::parse_list_meta( (string) $post->post_content );
			Quiz_List::store_list_meta( $post->ID, $parsed );
			$type           = $parsed['type'];
			$display_type   = $parsed['display_type'];
			$groups_enabled = (bool) $parsed['groups_enabled'];
			$question_count = (int) $parsed['question_count'];
		} else {
			$display_type   = (string) get_post_meta( $post->ID, Quiz_List::META_DISPLAY_TYPE, true );
			$groups_enabled = (bool) get_post_meta( $post->ID, Quiz_List::META_GROUPS_ENABLED, true );
			$question_count = (int) get_post_meta( $post->ID, Quiz_List::META_QUESTION_COUNT, true );
		}

		$research_teams = array();
		if ( taxonomy_exists( 'research-teams' ) ) {
			$terms = get_the_terms( $post, 'research-teams' );
			if ( is_array( $terms ) ) {
				$research_teams = array_map(
					static fn( \WP_Term $term ) => array(
						'slug'  => $term->slug,
						'label' => $term->name,
					),
					$terms
				);
			}
		}

		return array(
			'id'             => (int) $post->ID,
			'title'          => get_the_title( $post ),
			'status'         => $post->post_status,
			'previousStatus' => (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true ),
			'date'           => mysql2date( 'c', $post->post_date, false ),
			'modified'       => mysql2date( 'c', $post->post_modified, false ),
			'edit_url'       => (string) get_edit_post_link( $post->ID, 'raw' ),
			'view_url'       => (string) get_permalink( $post->ID ),
			'author'         => (string) get_the_author_meta( 'display_name', $post->post_author ),
			'quiz_type'      => $type,
			'display_type'   => $display_type,
			'groups_enabled' => $groups_enabled,
			'question_count' => $question_count,
			'submissions'    => (int) ( $summary['total'] ?? 0 ),
			'first_24_hours' => (int) ( $summary['first_24_hours'] ?? 0 ),
			'first_week'     => (int) ( $summary['first_week'] ?? 0 ),
			'research_teams' => $research_teams,
		);
	}
}
