<?php
/**
 * Quiz Builder Plugin
 *
 * @package PRC\Platform\Quiz
 */

namespace PRC\Platform\Quiz;

use WP_Error;

/**
 * The core plugin class, responsible for loading all dependencies, defining
 * the plugin version, and registering the hooks that define the plugin.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      3.5.0
 * @package    PRC\Platform\Quiz
 * @author     Seth Rubenstein <srubenstein@pewresearch.org>
 */
class Plugin {
	/**
	 * The post type for quizzes.
	 *
	 * @var string
	 */
	public static $post_type = 'quiz';

	/**
	 * Maximum number of revisions kept per quiz.
	 *
	 * Quiz content is a large block tree copied into every revision, so an
	 * unbounded history makes the editor's revisions REST request very slow.
	 *
	 * @var int
	 */
	public const REVISIONS_TO_KEEP = 25;

	/**
	 * Priority of the quiz `pre_render_block` filters.
	 *
	 * Late on purpose. Some `pre_render_block` filters on the platform return null
	 * at priority 10, which discards what an earlier filter supplied.
	 *
	 * @var int
	 */
	public const PRE_RENDER_PRIORITY = 20;

	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name    The string used to uniquely identify this plugin.
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected $version;

	/**
	 * The active theme.
	 *
	 * @var mixed
	 */
	protected $active_theme;

	/**
	 * Define the core functionality of the platform as initialized by hooks.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		$this->version     = PRC_QUIZ_VERSION;
		$this->plugin_name = 'prc-quiz-builder';

		$this->load_dependencies();
		$this->define_dependencies();
		$this->define_patterns();
		$this->init_blocks();
	}

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function load_dependencies() {
		// Load plugin loading class.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-loader.php';
		// Firebase database targets for quiz data and group owner membership.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-quiz-database.php';
		// Shared object-cache group/TTL constants (used by archetypes, groups, REST, analytics).
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-object-cache.php';
		// Edge cache headers for anonymous quiz and results pages.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-edge-cache.php';
		// Community-group capability (typology or non-empty score buckets).
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-group-capability.php';
		// Server-side rules for a stored result: submit and Quiz Cast finalize.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-scoring.php';
		// 1. Initialize Archetypes system.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-archetypes.php';
		// 2. Initialize Groups system.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-groups.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-group-account-lookups.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-group-owner-deletion.php';
		// 3. Initialize the Rest API class.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-rest-api.php';
		// 4. Submission counts (Firebase) and analytics class.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-submission-counts.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-analytics.php';
		// 4b. WP Abilities API category + analytics ability.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-ability-categories.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-ability.php';
		// 5. Initialize the inspector sidebar panel.
		require_once plugin_dir_path( __DIR__ ) . '/includes/inspector-sidebar-panel/class-inspector-sidebar-panel.php';
		// 6. Audience service (shared by CLI + REST).
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-audience-service.php';
		// 6b. WP-CLI: build newsletter audience from quiz group owners.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-cli-build-audience.php';
		// 7. WP-CLI: ad hoc quiz report read/update.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-cli-report.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-histogram-population.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-quiz-state.php';
		$bindings_dir = ( 'local' === wp_get_environment_type() ? 'src' : 'build' ) . '/bindings';
		require_once plugin_dir_path( __DIR__ ) . '/' . $bindings_dir . '/class-quiz-binding-resolver.php';
		require_once plugin_dir_path( __DIR__ ) . '/' . $bindings_dir . '/class-quiz-bindings.php';
		require_once plugin_dir_path( __DIR__ ) . '/' . $bindings_dir . '/class-block-bits.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-block-supports.php';
		// 8. Quizzes DataViews list screen (replaces the classic list table).
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-quiz-list.php';

		// Load block files.
		$this->load_blocks();

		// Initialize the loader.
		$this->loader = new Loader();

		// Register the block library manifest file.
		$this->register_block_library_manifest();
	}

	/**
	 * Define the dependencies for the plugin.
	 */
	/**
	 * Register block patterns from the plugin patterns directory.
	 */
	private function define_patterns() {
		$this->loader->add_action( 'plugins_loaded', $this, 'register_patterns', 5 );
	}

	/**
	 * Load binding companion patterns via the platform pattern loader.
	 *
	 * @hook plugins_loaded
	 */
	public function register_patterns(): void {
		if ( ! function_exists( '\PRC\Platform\Core\Patterns\register_plugin_patterns' ) ) {
			return;
		}

		\PRC\Platform\Core\Patterns\register_plugin_patterns(
			'prc-quiz-builder',
			PRC_QUIZ_DIR . '/patterns',
			array(
				'category_label' => __( 'Quiz Builder', 'prc-quiz' ),
				'text_domain'    => 'prc-quiz',
			)
		);
	}

	/**
	 * Define the dependencies for the plugin.
	 */
	private function define_dependencies() {
		new Analytics( $this->get_loader() );
		new Ability_Categories( $this->get_loader() );
		new Ability( $this->get_loader() );
		new Rest_API( $this->get_loader() );
		new Group_Owner_Deletion( $this->get_loader() );
		new Inspector_Sidebar_Panel( $this->get_loader() );
		new Block_Supports( $this->get_loader() );
		new Quiz_List( $this->get_loader() );
		new Group_Account_Lookups( $this->get_loader() );
		new Edge_Cache( $this->get_loader() );

		add_action(
			'prc_email_builder_register_audience_builders',
			array( Audience_Service::class, 'register_builder' )
		);

		// Priority 5 ensures the quiz post type (and its declared supports like
		// `prc-publication-listing`) is registered before any other plugin runs
		// `get_post_types_by_support()` at the default init/10 priority — most
		// notably prc-publication-listing's `_post_visibility` taxonomy binding.
		$this->loader->add_action( 'init', $this, 'register_quiz_post_type', 5 );
		$this->loader->add_action( 'init', $this, 'register_feature_flags', 5 );
		$this->loader->add_action( 'init', $this, 'register_rewrite_rules' );
		$this->loader->add_filter( 'query_vars', $this, 'register_query_vars' );
		$this->loader->add_filter( 'prc_research_teams_rewrite_config', $this, 'register_research_teams_config' );
		$this->loader->add_filter( 'wp_' . self::$post_type . '_revisions_to_keep', $this, 'limit_revisions_to_keep' );
		$this->loader->add_filter( 'rest_revision_query', $this, 'default_revisions_per_page', 10, 2 );
		$this->loader->add_action( 'init', $this, 'init_quiz_block_on_new_post' );
		$this->loader->add_filter( 'prc_iframe_content', $this, 'filter_iframe_content' );
		$this->loader->add_action( 'wp_enqueue_scripts', $this, 'register_quiz_components', 0 );
		$this->loader->add_action( 'admin_enqueue_scripts', $this, 'register_quiz_components', 0 );
		$this->loader->add_action( 'prc_platform_on_post_init', $this, 'init_quiz_db_entry_on_new_post', 100 );

		// Register quiz cookie information with WP Consent API.
		$this->loader->add_action( 'init', $this, 'register_quiz_cookie_info' );
	}

	/**
	 * Register the feature flags a rollout experiment can turn on.
	 *
	 * @hook init priority 5
	 */
	public function register_feature_flags(): void {
		if ( ! function_exists( '\PRC\Primitives\Feature_Flags\register_feature_flag' ) ) {
			return;
		}

		\PRC\Primitives\Feature_Flags\register_feature_flag(
			Pages::SKIP_HIDDEN_PAGES_FLAG,
			array(
				'label'       => __( 'Quiz: skip hidden pages on results links', 'prc-quiz-builder' ),
				'description' => __( 'A quiz results page no longer renders the question pages it hides. The questions and answers still reach the results blocks as page data.', 'prc-quiz-builder' ),
			)
		);
	}

	/**
	 * Get the block directory names under a blocks directory.
	 *
	 * Only a directory with a block.json is a block. Webpack also writes
	 * JS-only entries (admin-dataview, admin-dataview-fields) into build/.
	 * The bindings block class is required by the constructor.
	 *
	 * @param string $blocks_dir Absolute path to `src` or `build`.
	 * @return string[] Block directory names.
	 */
	public static function get_block_names( string $blocks_dir ): array {
		$dirs = glob( $blocks_dir . '/*', GLOB_ONLYDIR );
		if ( ! is_array( $dirs ) ) {
			return array();
		}
		$names = array();
		foreach ( $dirs as $dir ) {
			$name = basename( $dir );
			if ( 'bindings' === $name || ! file_exists( $dir . '/block.json' ) ) {
				continue;
			}
			$names[] = $name;
		}
		return $names;
	}

	/**
	 * Include a block PHP class file.
	 *
	 * Runs during plugin bootstrap (before `init`), so it must not call
	 * translation functions.
	 *
	 * @param string $blocks_dir      Relative blocks directory (`src` or `build`).
	 * @param string $block_file_name The block directory name.
	 * @return WP_Error|null
	 */
	private function include_block( string $blocks_dir, string $block_file_name ): WP_Error|null {
		$block_file_path = $blocks_dir . '/' . $block_file_name . '/class-' . $block_file_name . '.php';
		if ( file_exists( plugin_dir_path( __DIR__ ) . $block_file_path ) ) {
			require_once plugin_dir_path( __DIR__ ) . $block_file_path;
			return null;
		}
		return new WP_Error(
			'prc_quiz_block_missing',
			'prc-quiz-builder: block class missing: ' . $block_file_path,
			array( 'path' => $block_file_path )
		);
	}

	/**
	 * Log a missing block class at most once an hour per path.
	 *
	 * The check runs on every PHP request, so without a limit one broken
	 * deploy writes a log line per request.
	 *
	 * @param WP_Error $error The include_block() error.
	 * @return bool True when the line was logged.
	 */
	public static function log_missing_block( WP_Error $error ): bool {
		$data = $error->get_error_data();
		$path = is_array( $data ) && isset( $data['path'] ) ? (string) $data['path'] : $error->get_error_message();
		if ( function_exists( 'wp_cache_add' ) && ! wp_cache_add( 'missing-block:' . md5( $path ), 1, 'prc-quiz-builder', HOUR_IN_SECONDS ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $error->get_error_message() );
		return true;
	}

	/**
	 * Include all block classes from the environment's blocks directory.
	 *
	 * @return void
	 */
	private function load_blocks(): void {
		$blocks_dir = 'local' === wp_get_environment_type() ? 'src' : 'build';
		foreach ( self::get_block_names( PRC_QUIZ_DIR . '/' . $blocks_dir ) as $block ) {
			$loaded = $this->include_block( $blocks_dir, $block );
			if ( is_wp_error( $loaded ) ) {
				self::log_missing_block( $loaded );
			}
		}
	}

	/**
	 * Register the block library manifest.
	 *
	 * @since 3.5.0
	 */
	public function register_block_library_manifest() {
		wp_register_block_metadata_collection(
			PRC_QUIZ_DIR . '/build',
			PRC_QUIZ_DIR . '/build/blocks-manifest.php'
		);
	}

	/**
	 * Initialize the quiz blocks.
	 *
	 * @since    3.5.0
	 */
	private function init_blocks() {
		// Synced quiz (embeddable by ref).
		new Synced_Quiz( $this->get_loader() );
		new Quiz_Bindings( $this->get_loader() );
		new Block_Bits( $this->get_loader() );
		// Core Quiz application blocks.
		new Controller( $this->get_loader() );
		new Answer( $this->get_loader() );
		new Question( $this->get_loader() );
		new Page( $this->get_loader() );
		new Pages( $this->get_loader() );
		new Progress_Bar( $this->get_loader() );
		new Mute_Audio( $this->get_loader() );
		// Results blocks.
		new Group_Results( $this->get_loader() );
		new Results( $this->get_loader() );
		new Result_Histogram( $this->get_loader() );
		new Result_Table( $this->get_loader() );
	}

	/**
	 * Register the query vars.
	 *
	 * @hook query_vars
	 *
	 * @param array $vars The query vars.
	 * @return array The query vars.
	 */
	public function register_query_vars( $vars ) {
		$vars[] .= 'quizArchetype';
		$vars[] .= 'quizGroup';
		$vars[] .= 'quizGroupDomain';
		$vars[] .= 'quizShowResults';
		$vars[] .= 'quizShareQuiz';
		$vars[] .= 'quizEmbed';
		return $vars;
	}

	/**
	 * Register the rewrite rules.
	 * /quiz/{quiz-slug}/ - The quiz page.
	 * /quiz/{quiz-slug}/results/{archetype-hash}/ - A user's results page.
	 * /quiz/{quiz-slug}/group/{group-id}/ - The quiz page, with a group enabled.
	 * /quiz/{quiz-slug}/group/{group-id}/results/ - The results page for a group.
	 * /quiz/{quiz-slug}/group/{group-id}/results/{archetype-hash}/ - The user's results page, with a group enabled.
	 * /quiz/{quiz-slug}/group/{group-domain}/{group-id}/results/ - The results page for a group, with a group org enabled. i.e. /politics/quiz/political-typology/stanford-edu/xyawer1823na213/results/
	 *
	 * @hook init
	 */
	public function register_rewrite_rules() {
		$rules = array(
			'quiz/([^/]+)/results/([a-zA-Z0-9-]+)/?$' => 'index.php?quiz=$matches[1]&quizArchetype=$matches[2]&quizShowResults=true',
			'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/?$'   => 'index.php?quiz=$matches[1]&quizGroup=$matches[2]',
			'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/results/?$' => 'index.php?quiz=$matches[1]&quizGroup=$matches[2]&quizShowResults=true',
			'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/results/([a-zA-Z0-9-]+)/?$' => 'index.php?quiz=$matches[1]&quizGroup=$matches[2]&quizArchetype=$matches[3]&quizShowResults=true',
			'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/([a-zA-Z0-9-]+)/results/?$' => 'index.php?quiz=$matches[1]&quizGroup=$matches[2]&quizGroupDomain=$matches[3]&quizShowResults=true',
			'quiz/([^/]+)/embed/?$'                   => 'index.php?quiz=$matches[1]&iframe=true',
			'quiz/([^/]+)/iframe/?$'                  => 'index.php?quiz=$matches[1]&iframe=true',
		);
		foreach ( $rules as $rule => $query ) {
			add_rewrite_rule( $rule, $query, 'top' );
		}
	}

	/**
	 * Register quiz rewrite configuration for research team prefixed URLs.
	 *
	 * This provides the quiz URL patterns for research-team-prefixed URLs like
	 * /politics/quiz/political-typology/ instead of just /quiz/political-typology/.
	 *
	 * @hook prc_research_teams_rewrite_config
	 *
	 * @param array $config The rewrite configuration.
	 * @return array Modified configuration.
	 */
	public function register_research_teams_config( $config ) {
		$config['quiz'] = array(
			'slug_pattern'       => 'quiz/([^/]+)',
			'query_string'       => 'quiz=$matches[2]',
			'supports'           => array( 'iframe', 'embed', 'attachment' ),
			'attachment_pattern' => 'quiz/[^/]+/([^/]+)',
			'additional_rules'   => array(
				// Results archetype rule.
				'quiz/([^/]+)/results/([a-zA-Z0-9-]+)' => 'quiz=$matches[2]&quizArchetype=$matches[3]&quizShowResults=true',
				// Group rules.
				'quiz/([^/]+)/group/([a-zA-Z0-9-]+)'   => 'quiz=$matches[2]&quizGroup=$matches[3]',
				'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/results' => 'quiz=$matches[2]&quizGroup=$matches[3]&quizShowResults=true',
				'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/results/([a-zA-Z0-9-]+)' => 'quiz=$matches[2]&quizGroup=$matches[3]&quizArchetype=$matches[4]&quizShowResults=true',
				'quiz/([^/]+)/group/([a-zA-Z0-9-]+)/([a-zA-Z0-9-]+)/results' => 'quiz=$matches[2]&quizGroup=$matches[3]&quizGroupDomain=$matches[4]&quizShowResults=true',
			),
		);
		return $config;
	}

	/**
	 * Register the shared quiz React components.
	 *
	 * @since 3.5.0
	 */
	public function register_quiz_components() {
		$asset_file = include PRC_QUIZ_DIR . '/includes/shared-components/build/index.asset.php';
		$script_src = plugin_dir_url( PRC_QUIZ_FILE ) . '/includes/shared-components/build/index.js';

		$script = wp_register_script(
			'prc-quiz-shared-components',
			$script_src,
			$asset_file['dependencies'],
			$asset_file['version'],
			true
		);

		if ( ! $script ) {
			return new WP_Error( 'prc-quiz-shared-components', __( 'Error registering script.' ) );
		}
	}

	/**
	 * Register the quiz post type.
	 *
	 * @since 3.5.0
	 */
	public function register_quiz_post_type() {
		$labels = array(
			'name'               => 'Quizzes',
			'singular_name'      => 'Quiz',
			'add_new'            => 'Add New',
			'add_new_item'       => 'Add New Quiz',
			'edit_item'          => 'Edit Quiz',
			'new_item'           => 'New Quiz',
			'all_items'          => 'All Quizzes',
			'view_item'          => 'View Quiz',
			'search_items'       => 'Search Quizzes',
			'not_found'          => 'No quizzes found',
			'not_found_in_trash' => 'No quizzes found in Trash',
			'parent_item_colon'  => '',
			'menu_name'          => 'Quizzes',
		);

		$rewrite = array(
			'slug'       => 'quiz',
			'with_front' => true,
			'pages'      => true,
			'feeds'      => true,
		);

		$args = array(
			'labels'             => $labels,
			'public'             => true,
			'publicly_queryable' => true,
			'show_ui'            => true,
			'show_in_menu'       => true,
			'query_var'          => true,
			'rewrite'            => $rewrite,
			'capability_type'    => 'page',
			'has_archive'        => true,
			'hierarchical'       => false,
			'menu_position'      => 15,
			'menu_icon'          => 'dashicons-forms',
			'show_in_rest'       => true,
			'supports'           => array(
				'title',
				'editor',
				'thumbnail',
				'excerpt',
				'shortlinks',
				'custom-fields',
				'revisions',
				'prc-revisions',
				'prc-schema-seo',
				'prc-social',
				'prc-bylines',
				'prc-art-direction',
				'prc-datasets',
				'prc-collections',
				'prc-publication-listing',
				'prc-publish-workflows',
			),
			'taxonomies'         => array( 'category', 'research-teams', 'bylines', 'datasets', 'collection', 'level_of_effort', 'primary_audience', 'information_type' ),
		);

		register_post_type( self::$post_type, $args );

		// Opt the quiz CPT into the Presence API so the synced-quiz block can
		// detect when someone else has the quiz open and gate polling on it.
		if ( function_exists( 'wp_presence_post_room' ) ) {
			add_post_type_support( self::$post_type, 'presence' );
		}
	}

	/**
	 * Cap the number of revisions stored for a quiz.
	 *
	 * Only lowers the limit: an unlimited setting (-1) or a higher one becomes
	 * REVISIONS_TO_KEEP, and 0 (revisions disabled) is left alone. Existing
	 * revisions beyond the cap are trimmed by core on the next save of each quiz.
	 *
	 * @hook wp_quiz_revisions_to_keep
	 *
	 * @param int $num Number of revisions to keep.
	 * @return int
	 */
	public function limit_revisions_to_keep( $num ) {
		$num = (int) $num;
		if ( 0 === $num ) {
			return $num;
		}
		return ( $num < 0 || $num > self::REVISIONS_TO_KEEP ) ? self::REVISIONS_TO_KEEP : $num;
	}

	/**
	 * Default quiz revision REST collections to a bounded page size.
	 *
	 * Core returns every revision when `per_page` is omitted. Requests that
	 * send `per_page` (the block editor does) are untouched.
	 *
	 * @hook rest_revision_query
	 *
	 * @param array           $args    WP_Query arguments.
	 * @param WP_REST_Request $request The REST request.
	 * @return array
	 */
	public function default_revisions_per_page( $args, $request ) {
		if ( $request->has_param( 'per_page' ) ) {
			return $args;
		}
		$parent_post_type = get_post_type( (int) $request->get_param( 'parent' ) );
		if ( self::$post_type === $parent_post_type ) {
			$args['posts_per_page'] = self::REVISIONS_TO_KEEP;
		}
		return $args;
	}

	/**
	 * Get the tutorial.
	 *
	 * @since 3.5.0
	 */
	public static function get_tutorial() {
		return array(
			array(
				'prc-quiz/controller',
				array(),
				array(
					array(
						'prc-quiz/pages',
						array(),
						array(
							array(
								'prc-quiz/page',
								array(),
								array(
									array(
										'prc-quiz/question',
										array(),
										array(
											array(
												'prc-quiz/answer',
												array(),
											),
										),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Initialize the quiz block on a new post.
	 *
	 * @since 3.5.0
	 */
	public function init_quiz_block_on_new_post() {
		$quiz_post_type_object = get_post_type_object( 'quiz' );
		if ( ! $quiz_post_type_object ) {
			return;
		}
		// @TODO: Initialize a full "tutorial" example for users that do not have user_meta of "did_quiz_tutorial" set, and then set it so it doesnt show up again.
		$shown_user_tutorial             = get_user_meta( get_current_user_id(), 'prc_quiz_tutorial_displayed', true );
		$quiz_post_type_object->template = $shown_user_tutorial ? array(
			array( 'prc-quiz/controller', array(), array() ),
		) : self::get_tutorial();

		if ( ! $shown_user_tutorial ) {
			update_user_meta( get_current_user_id(), 'prc_quiz_tutorial_displayed', true );
		}
	}

	/**
	 * Initialize the quiz database entry on a new post.
	 *
	 * @hook prc_platform_on_post_init
	 *
	 * @param WP_Post $ref_post The post object.
	 */
	public function init_quiz_db_entry_on_new_post( $ref_post ) {
		if ( 'quiz' !== $ref_post->post_type ) {
			return;
		}
		$api = new Archetypes(
			array(
				'quiz_id' => $ref_post->ID,
			)
		);
		$api->setup_quiz_entry();
	}

	/**
	 * Filter the iframe content.
	 *
	 * @TODO: Look into revamping the iframe plugin and this function to be more flexible.
	 *
	 * @param mixed $content The content.
	 * @return mixed The content.
	 */
	public function filter_iframe_content( $content ) {
		$style = '<style>
			.wp-block-prc-quiz-answer {
				flex-grow: 1;
				justify-content: center;
				width: 100%;
			}
			.wp-block-prc-quiz-question {
				display: flex;
				flex-direction: column;
			}
			.wp-block-prc-quiz-page {
				flex-direction: column;
				align-items: stretch;
			}
		</style>';

		if ( ! is_singular( 'quiz' ) ) {
			return $content;
		}

		$is_quiz_embed = get_query_var( 'quizEmbed' )
			|| ( isset( $_GET['quizEmbed'] ) && filter_var( wp_unslash( $_GET['quizEmbed'] ), FILTER_VALIDATE_BOOLEAN ) );

		if ( $is_quiz_embed ) {
			return $content . $style;
		}

		// Theme template parts own branded chrome; keep quiz layout constraint only.
		return '<div style="max-width: 640px;">' . $content . $style . '</div>';
	}

	/**
	 * Register quiz cookies with WP Consent API.
	 *
	 * 1. A standard cookie for storing quiz progress data.
	 * 2. A cookie for specifically storing typology group data.
	 *
	 * @hook init
	 * @since 3.5.0
	 */
	public function register_quiz_cookie_info() {
		// Check if WP Consent API functions are available.
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}

		// Register the quiz progress cookie (JSON format).
		wp_add_cookie_info(
			'prc-quiz-builder',                              // Cookie name.
			'PRC Quiz Builder',                              // Plugin or service name.
			'functional',                                    // Category: functional since it's needed for quiz functionality.
			'30 days',                                       // Expiration time.
			'Store quiz data in JSON format including user answers, scores, hash, and completion timestamp to maintain quiz progress and allow users to view their results.', // Function description.
			'Quiz responses, scores, and progress data',     // Type of personal data collected.
			false,                                          // Not restricted to members only.
			false,                                          // Not restricted to administrators only.
			'HTTP',                                         // Cookie type.
			''                                              // Use current site domain.
		);
		wp_add_cookie_info(
			'prc-quiz-builder__typology',
			'PRC Quiz Builder',
			'functional',
			'30 days',
			'Store quiz typology data including user answers and the users typology group for use in user personalization.',
			'Quiz responses and typology group',
			false,
			false,
			'HTTP',
			''
		);
	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    1.0.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     1.0.0
	 * @return    string    The name of the plugin.
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     1.0.0
	 * @return    PRC_Quiz_Loader    Orchestrates the hooks of the plugin.
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Retrieve the post type for quizzes.
	 *
	 * @since     1.0.0
	 * @return    string    The post type for quizzes.
	 */
	public function get_post_type() {
		return self::$post_type;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     1.0.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}
}
