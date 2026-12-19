<?php
/**
 * Meta Output
 *
 * @package TheAnotherSEO
 * @since 1.0.0
 */

namespace TheAnother\Plugin\SEO\Meta;

use TheAnother\Plugin\SEO\HookManager;

/**
 * Class MetaOutput
 *
 * Emits <title>, meta description, canonical, and robots for the current
 * request from its resolved context. Canonical always uses the live
 * permalink (or the admin's canonical_url override) — never the cached
 * permalink column, which exists for bulk consumers only.
 */
class MetaOutput {

	/**
	 * Robots directives `taseo_robots` may add.
	 *
	 * @since 1.10.0
	 * @var string
	 */
	private const ROBOTS_DIRECTIVE = '/^(?:index|noindex|follow|nofollow|none|noarchive|nosnippet|noimageindex|notranslate|max-snippet:-?\d+|max-image-preview:(?:none|standard|large)|max-video-preview:-?\d+)$/';

	/**
	 * Canonical URLs resolved in this request, per context.
	 *
	 * @var array<string, string>
	 */
	private array $canonical = array();

	/**
	 * Constructor.
	 *
	 * @param CurrentContext   $context  Current request context.
	 * @param TemplateResolver $resolver Template resolver.
	 */
	public function __construct(
		private readonly CurrentContext $context,
		private readonly TemplateResolver $resolver
	) {
	}

	/**
	 * Register hooks and unhook core's canonical output.
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		$hook_manager->register_filter( 'pre_get_document_title', array( $this, 'filter_document_title' ) );
		$hook_manager->register_action( 'wp_head', array( $this, 'print_head_tags' ), 1 );

		remove_action( 'wp_head', 'rel_canonical' );
	}

	/**
	 * Resolve the document title.
	 *
	 * @param string $title Incoming title.
	 * @return string Resolved title.
	 */
	public function filter_document_title( string $title ): string {
		$ctx = $this->context->resolve();

		if ( null === $ctx ) {
			return $title;
		}

		return esc_html( $this->resolve_title( $ctx ) );
	}

	/**
	 * Print description, canonical, and robots tags.
	 *
	 * @return void
	 */
	public function print_head_tags(): void {
		$ctx = $this->context->resolve();

		if ( null === $ctx ) {
			return;
		}

		$description = $this->resolve_description( $ctx );

		if ( '' !== $description ) {
			echo '<meta name="description" content="' . esc_attr( $description ) . '" />' . "\n";
		}

		$canonical = $this->resolve_canonical( $ctx );

		if ( '' !== $canonical ) {
			echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
		}

		$robots = $this->resolve_robots( $ctx );

		if ( array() !== $robots ) {
			echo '<meta name="robots" content="' . esc_attr( implode( ', ', $robots ) ) . '" />' . "\n";
		}
	}

	/**
	 * Canonical URL: admin override → permalink → `taseo_canonical_url`.
	 *
	 * The one source for the canonical link, the schema WebPage `url` and
	 * `og:url`, so they always agree. Resolved once per request.
	 *
	 * @since 1.10.0
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return string Canonical URL, '' for none.
	 */
	public function resolve_canonical( array $ctx ): string {
		// Keyed by the object, so a caller with another context never gets
		// this page's answer.
		$memo_key = ( $ctx['object_type'] ?? '' ) . ':' . ( $ctx['object_subtype'] ?? '' ) . ':' . ( $ctx['object_id'] ?? '' ) . ':' . ( $ctx['permalink'] ?? '' );

		if ( isset( $this->canonical[ $memo_key ] ) ) {
			return $this->canonical[ $memo_key ];
		}

		$base = ! empty( $ctx['row']['canonical_url'] ) ? (string) $ctx['row']['canonical_url'] : $this->paged_url( $ctx );

		/**
		 * Filters the canonical URL of the current page.
		 *
		 * Applied to `<link rel="canonical">`, the schema WebPage `url` and
		 * `og:url` alike. An absolute URL on another host is allowed: a site
		 * that publishes the same page on several domains points every copy
		 * at its one home. A non-string or empty value keeps the unfiltered
		 * URL.
		 *
		 * @since 1.10.0
		 *
		 * @param string               $url Canonical URL (admin override, else the permalink); '' when the page has none.
		 * @param array<string, mixed> $ctx Resolved context: object_type, object_subtype, object_id, post_type, permalink, row, vars.
		 */
		$filtered = apply_filters( 'taseo_canonical_url', $base, $ctx );

		$this->canonical[ $memo_key ] = is_string( $filtered ) && '' !== $filtered ? $filtered : $base;

		return $this->canonical[ $memo_key ];
	}

	/**
	 * The permalink, or the current page of it: page 2 of a listing shows
	 * other entries than page 1, so it names itself.
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return string URL, '' for none.
	 */
	private function paged_url( array $ctx ): string {
		$url = (string) $ctx['permalink'];

		// Only listings whose pages hang off this URL: a custom page may
		// declare another listing's address as its own.
		$type    = $ctx['object_type'] ?? '';
		$listing = 'term' === $type || ( 'system_page' === $type && 'home' === ( $ctx['object_subtype'] ?? '' ) );

		if ( '' === $url || ! $listing ) {
			return $url;
		}

		$page = (int) get_query_var( 'paged' );

		if ( $page < 2 ) {
			return $url;
		}

		global $wp_rewrite;

		if ( ! $wp_rewrite->using_permalinks() || str_contains( $url, '?' ) ) {
			return add_query_arg( 'paged', $page, $url );
		}

		return user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $page, 'paged' );
	}

	/**
	 * Robots directives: the row's checkboxes, search results' default, then
	 * `taseo_robots`.
	 *
	 * @since 1.10.0
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return array<int, string> Directives, de-duplicated, in order.
	 */
	public function resolve_robots( array $ctx ): array {
		$robots = array();

		if ( ! empty( $ctx['row']['robots_noindex'] ) ) {
			$robots[] = 'noindex';
		}
		if ( ! empty( $ctx['row']['robots_nofollow'] ) ) {
			$robots[] = 'nofollow';
		}
		if ( ! empty( $ctx['row']['robots_noarchive'] ) ) {
			$robots[] = 'noarchive';
		}

		// Site search results are one page per query: never worth an index
		// entry on any domain, but their links are.
		if ( 'system_page' === ( $ctx['object_type'] ?? '' ) && 'search' === ( $ctx['object_subtype'] ?? '' ) ) {
			$robots[] = 'noindex';

			// An admin's nofollow on the search page wins; never print both.
			if ( ! in_array( 'nofollow', $robots, true ) ) {
				$robots[] = 'follow';
			}
		}

		/**
		 * Filters the robots directives of the current page.
		 *
		 * Unknown directives are dropped; the rest are de-duplicated and
		 * printed only when at least one remains.
		 *
		 * @since 1.10.0
		 *
		 * @param array<int, string>   $robots Directives, e.g. array( 'noindex', 'follow' ).
		 * @param array<string, mixed> $ctx    Resolved context.
		 */
		$filtered = apply_filters( 'taseo_robots', $robots, $ctx );

		if ( ! is_array( $filtered ) ) {
			return array_values( array_unique( $robots ) );
		}

		$clean = array();

		foreach ( $filtered as $directive ) {
			if ( ! is_string( $directive ) ) {
				continue;
			}

			$directive = strtolower( trim( $directive ) );

			if ( 1 === preg_match( self::ROBOTS_DIRECTIVE, $directive ) && ! in_array( $directive, $clean, true ) ) {
				$clean[] = $directive;
			}
		}

		return $clean;
	}

	/**
	 * Title: override → template.
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return string Title.
	 */
	public function resolve_title( array $ctx ): string {
		if ( ! empty( $ctx['row']['title'] ) ) {
			return (string) $ctx['row']['title'];
		}

		return $this->resolver->resolve( (string) $ctx['title_template'], $ctx['vars'] );
	}

	/**
	 * Description: override → template.
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return string Description.
	 */
	public function resolve_description( array $ctx ): string {
		if ( ! empty( $ctx['row']['description'] ) ) {
			return (string) $ctx['row']['description'];
		}

		return $this->resolver->resolve( (string) $ctx['description_template'], $ctx['vars'] );
	}
}
