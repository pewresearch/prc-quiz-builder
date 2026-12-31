<?php
/**
 * Edge cache headers for quiz pages.
 *
 * @package PRC\Platform\Quiz
 */

namespace PRC\Platform\Quiz;

use PRC\Primitives\Edge_Cache\Edge_Cache as Edge_Cache_Headers;

/**
 * Lets the VIP page cache keep anonymous quiz and results pages longer than its default.
 *
 * Without a Cache-Control header the VIP edge keeps a page for 30 minutes. A results URL
 * (`/quiz/{slug}/results/{archetype-hash}/`) renders the same HTML for every visitor who is
 * not logged in, and each one costs about a second of PHP, so a shared results link that
 * drops out of the edge sends a burst of expensive requests to origin.
 *
 * VIP purges the quiz URL when the quiz is saved, but not the results URLs under it, so the
 * TTL alone bounds how late an edit shows on a results page. No stale-while-revalidate or
 * stale-if-error directive is sent: VIP already serves stale pages for 12 hours while it
 * refreshes or when origin fails, and a shorter value would cut that window.
 *
 * Group pages, logged-in users, previews, and visitors in a VIP cache group keep the default
 * headers. A results link whose archetype is missing gets a short edge TTL
 * (`send_missing_results_headers()`), and one whose archetype read failed keeps the no-cache
 * headers from Results.
 *
 * The header mechanics (public request check, no-cache respect, TTL filter, sending) come from
 * `PRC\Primitives\Edge_Cache\Edge_Cache` in prc-shared. Only the quiz rules live here.
 */
class Edge_Cache {
	/**
	 * Seconds the VIP page cache keeps an anonymous quiz or results page.
	 *
	 * @var int
	 */
	public const EDGE_TTL = 2 * HOUR_IN_SECONDS;

	/**
	 * Seconds a browser keeps the page. The same as the VIP default, since a purge cannot reach browsers.
	 *
	 * @var int
	 */
	public const BROWSER_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds the VIP page cache keeps a results page whose archetype was not found.
	 *
	 * The results may still be saving, so the page must not outlive the save for long.
	 *
	 * @var int
	 */
	public const MISSING_RESULTS_EDGE_TTL = MINUTE_IN_SECONDS;

	/**
	 * Register the hooks.
	 *
	 * @param object|null $loader The loader.
	 */
	public function __construct( $loader ) {
		if ( null === $loader ) {
			return;
		}
		// After every other template_redirect handler has had its chance to redirect or 404.
		$loader->add_action( 'template_redirect', $this, 'send_cache_headers', 99 );
	}

	/**
	 * Seconds the VIP page cache keeps an anonymous quiz page. Zero sends no header.
	 *
	 * @return int
	 */
	public static function edge_ttl(): int {
		return Edge_Cache_Headers::ttl( 'prc_quiz_edge_ttl', self::EDGE_TTL );
	}

	/**
	 * Whether every visitor to this URL gets the same quiz page.
	 *
	 * @param array{method?: string, singular_quiz?: bool, is_404?: bool, logged_in?: bool, preview?: bool, admin?: bool, rest?: bool, group?: bool, segmented?: bool} $request Request facts.
	 * @return bool
	 */
	public static function is_cacheable( array $request ): bool {
		return Edge_Cache_Headers::is_public( $request )
			&& ! empty( $request['singular_quiz'] )
			&& empty( $request['is_404'] )
			&& empty( $request['group'] )
			&& empty( $request['segmented'] );
	}

	/**
	 * The Cache-Control value for a quiz page.
	 *
	 * @param bool     $cacheable    From is_cacheable().
	 * @param string[] $sent_headers Headers already queued, from headers_list().
	 * @return string|null The value, or null to keep the headers WordPress and other plugins set.
	 */
	public static function cache_control( bool $cacheable, array $sent_headers ): ?string {
		if ( ! $cacheable ) {
			return null;
		}
		return Edge_Cache_Headers::cache_control( self::BROWSER_TTL, self::edge_ttl(), $sent_headers );
	}

	/**
	 * The Cache-Control value for a results page whose archetype was not found.
	 *
	 * The kill switch (an edge TTL of 0) turns this header off too.
	 *
	 * @param bool     $cacheable    From is_cacheable().
	 * @param string[] $sent_headers Headers already queued, from headers_list().
	 * @return string|null
	 */
	public static function missing_results_cache_control( bool $cacheable, array $sent_headers ): ?string {
		if ( ! $cacheable || 0 === self::edge_ttl() ) {
			return null;
		}
		return Edge_Cache_Headers::cache_control( 0, self::MISSING_RESULTS_EDGE_TTL, $sent_headers );
	}

	/**
	 * Send the cache headers for a quiz page.
	 *
	 * @hook template_redirect
	 */
	public function send_cache_headers() {
		if ( ! self::is_available() ) {
			return;
		}
		Edge_Cache_Headers::send( self::cache_control( self::is_cacheable( self::current_request() ), headers_list() ) );
	}

	/**
	 * Shorten the edge TTL of a results page whose archetype was not found.
	 *
	 * Block templates render before any output, so the header can still change here.
	 */
	public static function send_missing_results_headers(): void {
		if ( ! self::is_available() ) {
			return;
		}
		Edge_Cache_Headers::send( self::missing_results_cache_control( self::is_cacheable( self::current_request() ), headers_list() ) );
	}

	/**
	 * Whether the prc/primitives edge cache helpers are loaded. Without them the VIP default applies.
	 *
	 * @return bool
	 */
	private static function is_available(): bool {
		return class_exists( Edge_Cache_Headers::class );
	}

	/**
	 * Facts about the current request for is_cacheable().
	 *
	 * @return array<string, mixed>
	 */
	private static function current_request(): array {
		return array_merge(
			Edge_Cache_Headers::current_request(),
			array(
				'singular_quiz' => is_singular( Plugin::$post_type ),
				'is_404'        => is_404(),
				'group'         => false !== get_query_var( 'quizGroup', false ) || false !== get_query_var( 'quizGroupDomain', false ),
				'segmented'     => Edge_Cache_Headers::is_segmented_visitor(),
			)
		);
	}
}
