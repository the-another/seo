<?php
/**
 * Sitemap Server
 *
 * @package TheAnotherSEO
 * @since 1.0.0
 */

namespace TheAnother\Plugin\SEO\Sitemap;

use TheAnother\Plugin\SEO\Domains\DomainRegistry;
use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Settings\Settings;

/**
 * Class SitemapServer
 *
 * Serves /sitemap.xml (root index, generated live — a query over a few
 * thousand small registry rows) and the root-level chunk URLs. Chunk URLs
 * are root-level because the sitemaps.org protocol scopes a sitemap to URLs
 * at or below its own directory — a urlset served from uploads/ could not
 * legitimately list site URLs (Bing enforces this even though Google
 * relaxes it for robots.txt-submitted sitemaps).
 *
 * Chunk serving is two-tier: an Apache .htaccess block (via the
 * mod_rewrite_rules filter) serves the physical file without loading
 * WordPress; the WP rewrite fallback streams the pre-built file via
 * readfile(). Neither path ever generates content on the fly.
 *
 * Nginx equivalent of the Apache block (manual, server config):
 *
 *     location ~ ^/([a-z0-9_-]+)-sitemap-([0-9]+)\.xml$ {
 *         try_files /wp-content/uploads/taseo-sitemaps/$1-sitemap-$2.xml /index.php?taseo_sitemap=chunk&taseo_sitemap_subtype=$1&taseo_sitemap_chunk=$2;
 *     }
 */
class SitemapServer {

	/**
	 * Main query var carrying the request kind ('index' or 'chunk').
	 *
	 * @var string
	 */
	public const QUERY_VAR = 'taseo_sitemap';

	/**
	 * Rewrite pattern for the root index.
	 *
	 * @var string
	 */
	public const PATTERN_INDEX = '^sitemap\.xml$';

	/**
	 * Rewrite pattern for root-level chunk URLs.
	 *
	 * @var string
	 */
	public const PATTERN_CHUNK = SitemapStorage::CHUNK_NAME_PATTERN;

	/**
	 * Query arg an admin adds to a chunk URL to see the stored file instead
	 * of the live render (`?taseo_source=file`).
	 *
	 * @since 1.7.0
	 *
	 * @var string
	 */
	public const PREVIEW_SOURCE_ARG = 'taseo_source';

	/**
	 * Longest Cache-Control max-age of the root index, in seconds. The index
	 * is how a crawler learns of new chunk files, so it is never held for a
	 * day however long the chunks are.
	 *
	 * @since 1.10.1
	 */
	public const INDEX_CACHE_TTL_MAX = 3600;

	/**
	 * Cache lifetime, in seconds, of a chunk rendered live because its file
	 * is missing.
	 *
	 * @since 1.9.0
	 * @var int
	 */
	public const LIVE_FALLBACK_TTL = 300;

	/**
	 * Whether the request being served is an admin preview.
	 *
	 * Set once per request by maybe_serve(). An admin preview is never cached
	 * anywhere and, for chunks, renders live from the database by default.
	 *
	 * @var bool
	 */
	private bool $preview = false;

	/**
	 * Constructor.
	 *
	 * @param SitemapFileRepository  $files    Registry repository.
	 * @param SitemapStorage         $storage  Storage seam (path/name helpers, existence, streaming).
	 * @param Settings               $settings Settings.
	 * @param SitemapFileWriter|null $writer  Writer, for the admin preview's
	 *                                        live render. Without it the
	 *                                        preview serves the stored file.
	 */
	public function __construct(
		private readonly SitemapFileRepository $files,
		private readonly SitemapStorage $storage,
		private readonly Settings $settings,
		private readonly ?SitemapFileWriter $writer = null
	) {
	}

	/**
	 * Register hooks.
	 *
	 * The maybe_serve method is registered with 0 accepted args on purpose: WP's
	 * do_action() passes a legacy '' argument to 1-arg callbacks on no-arg
	 * hooks, which would silently falsify the $do_exit default.
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		$hook_manager->register_action( 'init', array( $this, 'register_rewrites' ) );
		$hook_manager->register_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		$hook_manager->register_action( 'template_redirect', array( $this, 'maybe_serve' ), 0, 0 );
		$hook_manager->register_filter( 'robots_txt', array( $this, 'append_sitemap_line' ), 10, 2 );
		$hook_manager->register_filter( 'mod_rewrite_rules', array( $this, 'prepend_apache_static_rules' ) );
		$hook_manager->register_filter( 'wp_sitemaps_enabled', array( $this, 'filter_core_sitemaps' ) );
	}

	/**
	 * Add the rewrite rules (flushed once via Installer's flag, Task 9).
	 *
	 * @return void
	 */
	public function register_rewrites(): void {
		add_rewrite_rule( self::PATTERN_INDEX, 'index.php?' . self::QUERY_VAR . '=index', 'top' );
		add_rewrite_rule(
			self::PATTERN_CHUNK,
			'index.php?' . self::QUERY_VAR . '=chunk&taseo_sitemap_subtype=$matches[1]&taseo_sitemap_chunk=$matches[2]',
			'top'
		);
	}

	/**
	 * Whitelist the query vars.
	 *
	 * @param array<int, string> $vars Public query vars.
	 * @return array<int, string> Vars.
	 */
	public function register_query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		$vars[] = 'taseo_sitemap_subtype';
		$vars[] = 'taseo_sitemap_chunk';

		return $vars;
	}

	/**
	 * Serve sitemap requests on template_redirect.
	 *
	 * @param bool $do_exit Exit after serving (false in tests).
	 * @return void
	 */
	public function maybe_serve( bool $do_exit = true ): void {
		$kind = (string) get_query_var( self::QUERY_VAR );

		if ( '' === $kind ) {
			return;
		}

		if ( ! $this->settings->is_sitemap_enabled() ) {
			// The rewrite still matched, so WP would otherwise fall through
			// to its normal template (e.g. the homepage) with a 200 — wrong
			// for a URL crawlers expect to be a sitemap. Report 404 and let
			// WP continue rendering whatever template it resolves to; only
			// the status code matters here.
			status_header( 404 );

			return;
		}

		$this->preview = $this->is_admin_preview();

		if ( 'index' === $kind ) {
			// The index is the one response with no subtype of its own, so
			// it takes the global value rather than a per-type override.
			$ttl = min( $this->settings->get_sitemap_cache_ttl(), self::INDEX_CACHE_TTL_MAX );

			if ( $this->preview ) {
				// The index itself is always live; what an admin cannot see
				// from it is how many chunk files still wait for the sweep.
				$this->send_header( 'X-TASEO-Sitemap-Dirty-Chunks: ' . $this->files->count_dirty() );
			}

			$this->send_document( $this->render_root_index(), null, $ttl );
		} elseif ( 'chunk' === $kind ) {
			$this->serve_chunk();
		} else {
			return;
		}

		if ( $do_exit ) {
			exit;
		}
	}

	/**
	 * Render the <sitemapindex> from current registry state.
	 *
	 * Deliberately live (no dirty-tracking, no caching lag on our side):
	 * the registry stays small at any catalog size.
	 *
	 * @return string XML document.
	 */
	public function render_root_index(): string {
		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

		foreach ( $this->files->get_all_chunks() as $chunk ) {
			if ( $this->is_excluded_for_host( (string) ( $chunk['object_subtype'] ?? '' ) ) ) {
				continue;
			}

			if ( ! $this->files->is_listable( $chunk ) ) {
				// A chunk can be claimed (link_count > 0) before the sweep has
				// ever written its file — listing it here would 404 during
				// the initial backfill window.
				continue;
			}

			$xml .= "\t<sitemap>\n";
			$xml .= "\t\t<loc>" . esc_url( home_url( '/' . $this->storage->get_file_name( $chunk ) ) ) . "</loc>\n";

			$lastmod = SitemapFileWriter::format_lastmod(
				isset( $chunk['last_modified'] ) ? (string) $chunk['last_modified'] : null
			);

			if ( null !== $lastmod ) {
				$xml .= "\t\t<lastmod>" . $lastmod . "</lastmod>\n";
			}

			$xml .= "\t</sitemap>\n";
		}

		return $xml . '</sitemapindex>' . "\n";
	}

	/**
	 * WP fallback for chunk URLs: stream the pre-built physical file, or
	 * report the file's absence with the status that matches why.
	 *
	 * Response matrix (the subtype/number guard aside):
	 * - Live row, and the request's If-Modified-Since covers the time the
	 *   file was written: 304, no storage touch at all.
	 * - Physical file exists: 200, XML headers, Last-Modified, streamed body.
	 * - No file, registry row exists with link_count = 0: 410 — the chunk
	 *   existed and was emptied (tombstoned).
	 * - No file, registry row exists with link_count > 0, or no row at all:
	 *   404 — either temporarily gone (disabled family, or claimed before
	 *   the first sweep writes it) or this URL never existed.
	 *
	 * @return void
	 */
	private function serve_chunk(): void {
		// The URL carries the public slug (SitemapStorage::get_slug()); the
		// registry, settings and filters all speak the subtype key.
		$name   = sanitize_key( (string) get_query_var( 'taseo_sitemap_subtype' ) );
		$number = (int) get_query_var( 'taseo_sitemap_chunk' );

		if ( '' === $name || $number < 1 ) {
			status_header( 404 );

			return;
		}

		if ( $this->storage->is_retired_name( $name ) ) {
			// A renamed family's old file name: send crawlers to the new one
			// for good, so they swap the URL instead of losing the chunk.
			//
			// Relative on purpose: the same install answers on several brand
			// domains, and an absolute home_url() would send a brand's
			// crawler to the main domain's file. The path keeps the site's
			// home path, so a subdirectory install still lands right.
			$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
			$this->send_cache_control( $this->settings->get_sitemap_cache_ttl() );
			status_header( 301 );
			$this->send_header(
				'Location: ' . trailingslashit( '' === $home_path ? '/' : $home_path ) . $this->storage->get_file_name(
					array(
						'object_subtype' => $name,
						'chunk_number'   => $number,
					)
				)
			);

			return;
		}

		$subtype = $this->storage->get_subtype_for_slug( $name );

		if ( $this->is_excluded_for_host( $subtype ) ) {
			// Another domain's pages. The file holds main-domain URLs that a
			// brand host would rewrite to itself, so it is not served here.
			status_header( 404 );

			return;
		}

		$chunk = array(
			'object_subtype' => $subtype,
			'chunk_number'   => $number,
		);

		// The registry row is read up front, before any storage touch. Where
		// uploads are offloaded to a stream wrapper (s3://…) every exists(),
		// read() and stream() call is a network round trip to the bucket,
		// while this is one indexed lookup on a table that stays in the low
		// thousands of rows at any catalog size. It answers both of the
		// questions that do not need the file — "unchanged since the crawler
		// last saw it" and "gone" — and the row was already being read on the
		// miss path anyway, so the hit path is the only one paying for it.
		$row          = $this->files->get_by_subtype_and_number( $subtype, $number );
		$generated_at = $this->files->is_listable( $row ) ? (string) $row['generated_at'] : null;
		$ttl          = $this->settings->get_sitemap_cache_ttl_for( $subtype );

		if ( $this->preview ) {
			$this->send_preview_state_headers( $subtype, $row );

			if ( $this->is_live_render( $subtype, $row ) ) {
				$this->serve_live_chunk( $row );

				return;
			}
		}

		// With a taseo_sitemap_xml subscriber the answer depends on what this
		// request's document looks like, so it is decided in send_document().
		$has_egress_filter = has_filter( 'taseo_sitemap_xml' );

		// If-None-Match outranks the date (RFC 9110), so a request carrying one
		// goes on to where the document's tag is compared.
		if ( ! $this->preview && ! $has_egress_filter && ! isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && null !== $generated_at && $this->is_unmodified_since( $generated_at ) ) {
			// The crawler already holds exactly this file. Answering from the
			// row alone is the whole point: no bucket round trip, and none of
			// the up-to-a-megabyte body. Chunk files settle under append-only
			// packing, so this is the common case for everything but the tail.
			status_header( 304 );
			$this->send_last_modified( $generated_at );
			// RFC 9110 asks a 304 to carry the headers the 200 would have.
			// Without the freshness, a cache that revalidated once would
			// revalidate again on the very next request.
			$this->send_cache_control( $ttl );

			return;
		}

		if ( $has_egress_filter ) {
			// A subscriber may need to transform the XML per request (a
			// multi-domain plugin rewriting hosts), so the file is read into
			// memory instead of streamed. read() doubling as the existence
			// check keeps this path's miss handling identical to stream()'s.
			$xml = $this->storage->read( $chunk );

			if ( null !== $xml ) {
				$this->send_document( $xml, $generated_at, $ttl );

				return;
			}
		} elseif ( $this->storage->exists( $chunk ) ) {
			status_header( 200 );
			$this->send_xml_headers();
			$this->send_last_modified( $generated_at );
			$this->send_cache_control( $ttl );
			$this->storage->stream( $chunk );

			return;
		}

		if ( null !== $row && 0 === (int) $row['link_count'] ) {
			// A tombstoned chunk: existed, was emptied, is not a document.
			status_header( 410 );

			return;
		}

		if ( null !== $generated_at
			&& null !== $this->writer
			&& ! ( $this->preview && $this->is_file_source_requested() )
			&& $this->settings->is_sitemap_family_enabled( $subtype ) ) {
			// Listed in the index but its file is not there, most often
			// because the family was renamed and the sweep has not rewritten
			// it under the new name yet. Render it from the database rather
			// than answer 404 for a URL the index itself advertises.
			$xml = $this->writer->render_live( $row );

			if ( null !== $xml ) {
				// A short lifetime: this stands in for a file the sweep will
				// write within minutes, and each render is a database query.
				$this->send_document( $xml, $generated_at, min( $ttl, self::LIVE_FALLBACK_TTL ) );

				return;
			}
		}

		status_header( 404 );
	}

	/**
	 * Send a document built in PHP: filtered for this request first, then
	 * compared with what the client says it holds.
	 *
	 * The ETag is taken from the filtered bytes, so two domains served from
	 * one stored file never share a validator. An admin preview gets no
	 * validator and is never answered 304.
	 *
	 * The file date is only trusted on its own when the filter left the
	 * document untouched: it says when the shared file was written, not what
	 * a rewritten copy of it looked like.
	 *
	 * @since 1.10.1
	 *
	 * @param string      $xml          Document before the egress filter.
	 * @param string|null $generated_at When the file was written, GMT, or null.
	 * @param int         $ttl          Freshness lifetime in seconds.
	 * @return void
	 */
	private function send_document( string $xml, ?string $generated_at, int $ttl ): void {
		$body = $this->filter_xml( $xml );
		$etag = $this->preview ? null : '"' . md5( $body ) . '"';

		$unchanged = null !== $etag && (
			isset( $_SERVER['HTTP_IF_NONE_MATCH'] )
				? $this->matches_etag( $etag )
				: $body === $xml && null !== $generated_at && $this->is_unmodified_since( $generated_at )
		);

		status_header( $unchanged ? 304 : 200 );

		// On the 304 too, or PHP's default text/html goes out with it.
		$this->send_xml_headers();

		if ( null !== $etag ) {
			$this->send_header( 'ETag: ' . $etag );
		}

		$this->send_last_modified( $generated_at );
		$this->send_cache_control( $ttl );

		if ( ! $unchanged ) {
			echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML document; every value escaped during rendering.
		}
	}

	/**
	 * Whether If-None-Match names this document.
	 *
	 * Weak comparison, as RFC 9110 asks here: a server that compresses the
	 * response marks the tag `W/`.
	 *
	 * @since 1.10.1
	 *
	 * @param string $etag Quoted entity tag.
	 * @return bool True when the client holds this document.
	 */
	private function matches_etag( string $etag ): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- sanitized and unslashed here; only compared.
		$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) );

		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );

			if ( str_starts_with( $candidate, 'W/' ) ) {
				$candidate = substr( $candidate, 2 );
			}

			// Apache marks a compressed copy inside the quotes.
			$candidate = (string) preg_replace( '/-(gzip|br)"$/', '"', $candidate );

			if ( $candidate === $etag ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Serve a chunk rendered live from the database to an admin.
	 *
	 * Shows what the chunk's file will contain after its next sweep, so a
	 * rescan or an edit can be checked without waiting for the sweep. Status
	 * codes match the file path: 410 for a tombstoned chunk, 404 for a chunk
	 * with no renderable members.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $row Registry row.
	 * @return void
	 */
	private function serve_live_chunk( array $row ): void {
		$xml = null === $this->writer ? null : $this->writer->render_live( $row );

		if ( null === $xml ) {
			status_header( 0 === (int) ( $row['link_count'] ?? 0 ) ? 410 : 404 );

			return;
		}

		status_header( 200 );
		$this->send_xml_headers();
		$this->send_cache_control( 0 );
		echo $this->filter_xml( $xml ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML document; every value escaped during rendering.
	}

	/**
	 * Headers that tell an admin where a chunk stands.
	 *
	 * - X-TASEO-Sitemap-Source: `live` (rendered from the database now) or
	 *   `file` (the stored file, what crawlers get).
	 * - X-TASEO-Sitemap-Generated-At: when the sweep last wrote the file, GMT,
	 *   or `none` when it has never been written.
	 * - X-TASEO-Sitemap-Dirty: 1 when the file is waiting for the sweep, so
	 *   the live render and the file may differ.
	 *
	 * @since 1.7.0
	 *
	 * @param string                    $subtype Chunk subtype.
	 * @param array<string, mixed>|null $row     Registry row, or null when the chunk is unknown.
	 * @return void
	 */
	private function send_preview_state_headers( string $subtype, ?array $row ): void {
		$live = $this->is_live_render( $subtype, $row );

		$this->send_header( 'X-TASEO-Sitemap-Source: ' . ( $live ? 'live' : 'file' ) );

		if ( null === $row ) {
			return;
		}

		$generated_at = empty( $row['generated_at'] ) ? 'none' : (string) $row['generated_at'];

		$this->send_header( 'X-TASEO-Sitemap-Generated-At: ' . $generated_at );
		$this->send_header( 'X-TASEO-Sitemap-Dirty: ' . ( empty( $row['is_dirty'] ) ? '0' : '1' ) );
	}

	/**
	 * Whether an admin preview of this chunk renders live from the database.
	 *
	 * Not for an unknown chunk, not without a writer, not when the admin
	 * asked for the stored file, and not for a disabled family: a disabled
	 * family is not served to anyone, so the preview must not pretend it is.
	 *
	 * @since 1.7.0
	 *
	 * @param string                    $subtype Chunk subtype.
	 * @param array<string, mixed>|null $row     Registry row.
	 * @return bool True to render live.
	 */
	private function is_live_render( string $subtype, ?array $row ): bool {
		return null !== $row
			&& null !== $this->writer
			&& ! $this->is_file_source_requested()
			&& $this->settings->is_sitemap_family_enabled( $subtype );
	}

	/**
	 * Whether the current request is an admin checking the sitemap.
	 *
	 * A logged-in user who can manage options. Filterable so a site can widen
	 * or narrow who sees the uncached, live view.
	 *
	 * @since 1.7.0
	 *
	 * @return bool True for an admin preview.
	 */
	private function is_admin_preview(): bool {
		$is_preview = is_user_logged_in() && current_user_can( 'manage_options' );

		/**
		 * Filters whether a sitemap request is an admin preview.
		 *
		 * An admin preview is never cached (no-store, LiteSpeed no-cache, no
		 * 304) and renders chunks live from the database unless
		 * `?taseo_source=file` asks for the stored file.
		 *
		 * @since 1.7.0
		 *
		 * @param bool $is_preview Whether the request is an admin preview.
		 */
		return (bool) apply_filters( 'taseo_sitemap_admin_preview', $is_preview );
	}

	/**
	 * Whether an admin asked for the stored file instead of the live render.
	 *
	 * @since 1.7.0
	 *
	 * @return bool True for `?taseo_source=file`.
	 */
	private function is_file_source_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch on a public document.
		if ( ! isset( $_GET[ self::PREVIEW_SOURCE_ARG ] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view switch on a public document.
		return 'file' === sanitize_key( wp_unslash( (string) $_GET[ self::PREVIEW_SOURCE_ARG ] ) );
	}

	/**
	 * Whether the request already holds the version of a chunk written at
	 * this timestamp.
	 *
	 * Compared against generated_at — when the sweep last wrote the file —
	 * rather than the chunk's last_modified, which is the newest member's
	 * modification time and says nothing about when the bytes were produced.
	 *
	 * @since 1.3.0
	 * @param string $generated_at Chunk generated_at, GMT 'Y-m-d H:i:s'.
	 * @return bool True when a 304 is the correct answer.
	 */
	private function is_unmodified_since( string $generated_at ): bool {
		if ( ! isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a conditional GET of a public document carries no nonce.
		$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) );
		$since  = '' === $header ? false : strtotime( $header );

		if ( false === $since ) {
			return false;
		}

		$generated = strtotime( $generated_at . ' UTC' );

		return false !== $generated && $since >= $generated;
	}

	/**
	 * Send the Cache-Control header for a sitemap response.
	 *
	 * `public` is stated explicitly: a sitemap is a public document by
	 * definition, and without it a shared cache in front of WordPress is free
	 * to treat the response as private and store nothing. That matters most
	 * where the Apache static-serve block cannot apply — offloaded uploads —
	 * because there every miss is a WordPress boot plus a bucket round trip.
	 *
	 * A TTL of zero renders as `max-age=0`, i.e. revalidate every time, which
	 * the conditional-request path above answers cheaply.
	 *
	 * @since 1.3.0
	 * @param int $ttl Freshness lifetime in seconds.
	 * @return void
	 */
	private function send_cache_control( int $ttl ): void {
		if ( $this->preview ) {
			// An admin preview must show the state right now: nothing may
			// store it, and LiteSpeed's page cache is told to skip it too.
			$this->send_header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			$this->send_header( 'Pragma: no-cache' );

			/**
			 * Tells LiteSpeed Cache not to cache this response. A no-op
			 * without the LiteSpeed Cache plugin.
			 */
			do_action( 'litespeed_control_set_nocache', 'taseo admin sitemap preview' );

			return;
		}

		$this->send_header( 'Cache-Control: public, max-age=' . max( 0, $ttl ) );
	}

	/**
	 * Send the Last-Modified header a conditional request can come back with.
	 *
	 * Sent on the 304 as well as the 200: RFC 9110 asks a 304 to carry the
	 * validators the 200 would have.
	 *
	 * @since 1.3.0
	 * @param string|null $generated_at Chunk generated_at, or null when the
	 *                                  chunk has no written-file timestamp.
	 * @return void
	 */
	private function send_last_modified( ?string $generated_at ): void {
		if ( null === $generated_at ) {
			return;
		}

		$timestamp = strtotime( $generated_at . ' UTC' );

		if ( false === $timestamp ) {
			return;
		}

		$this->send_header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $timestamp ) . ' GMT' );
	}

	/**
	 * Pass a served XML document through the taseo_sitemap_xml filter.
	 *
	 * Both egresses (the live root index and the chunk fallback) route through
	 * here, so a subscriber sees every sitemap byte this plugin serves via
	 * PHP. Fails open: a subscriber returning a non-string is ignored rather
	 * than corrupting the document.
	 *
	 * @since 1.2.0
	 * @param string $xml XML document about to be served.
	 * @return string XML document, possibly transformed.
	 */
	private function filter_xml( string $xml ): string {
		/**
		 * Filters a sitemap XML document as it is served.
		 *
		 * Runs on the root index and on every chunk served through the WP
		 * fallback. This plugin itself always renders canonical-host URLs;
		 * a multi-domain plugin can subscribe to rewrite them to the host
		 * actually being browsed. The Apache/LiteSpeed static-serve rules are
		 * host-scoped to the canonical host so any other host reaches this
		 * filter instead of the raw file.
		 *
		 * @since 1.2.0
		 *
		 * @param string $xml XML document about to be served.
		 */
		$filtered = apply_filters( 'taseo_sitemap_xml', $xml );

		return is_string( $filtered ) ? $filtered : $xml;
	}

	/**
	 * Disable core's /wp-sitemap.xml while this module serves its own tree —
	 * two competing sitemap indexes confuse crawlers. Core's stays available
	 * when the feature is toggled off.
	 *
	 * @param bool $enabled Core default.
	 * @return bool Enabled.
	 */
	public function filter_core_sitemaps( $enabled ) {
		return $this->settings->is_sitemap_enabled() ? false : (bool) $enabled;
	}

	/**
	 * Whether a subtype's chunks belong to another domain than this request's.
	 *
	 * One install can answer on several domains that each point their copy of
	 * a page at one home domain; each domain's sitemap then lists only the
	 * subtypes it is home to. Asked only on a request with a Host header: the
	 * sweep and CLI have no domain and see every subtype.
	 *
	 * @since 1.10.0
	 *
	 * @param string $subtype Chunk subtype.
	 * @return bool True when the chunk is left out for this host.
	 */
	private function is_excluded_for_host( string $subtype ): bool {
		if ( '' === $subtype || ! isset( $_SERVER['HTTP_HOST'] ) ) {
			return false;
		}

		$host = DomainRegistry::normalize_host( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) ) );

		if ( '' === $host ) {
			return false;
		}

		/**
		 * Filters whether a subtype's sitemap chunks are listed and served on a host.
		 *
		 * @since 1.10.0
		 *
		 * @param bool   $include Default true.
		 * @param string $subtype Post subtype, taxonomy or URL family key.
		 * @param string $host    Request host, lower-case, without port or a leading `www.`.
		 */
		return false === apply_filters( 'taseo_sitemap_include_subtype', true, $subtype, $host );
	}

	/**
	 * Content headers shared by both serving paths.
	 *
	 * @return void
	 */
	private function send_xml_headers(): void {
		$this->send_header( 'Content-Type: application/xml; charset=UTF-8' );
		$this->send_header( 'X-Robots-Tag: noindex' );
	}

	/**
	 * Send one response header.
	 *
	 * The single place this class calls header(), so tests can record what
	 * a response would carry.
	 *
	 * @since 1.7.0
	 *
	 * @param string $header Header line.
	 * @return void
	 */
	protected function send_header( string $header ): void {
		header( $header );
	}

	/**
	 * Add the standard Sitemap: line to robots.txt.
	 *
	 * @param string $output    Robots.txt body.
	 * @param mixed  $is_public 'blog_public' option value (string '0'/'1').
	 * @return string Body.
	 */
	public function append_sitemap_line( string $output, $is_public ): string {
		if ( ! $is_public || ! $this->settings->is_sitemap_enabled() ) {
			return $output;
		}

		return rtrim( $output, "\n" ) . "\n\nSitemap: " . esc_url( home_url( '/sitemap.xml' ) ) . "\n";
	}

	/**
	 * Prepend static-serving rules to the .htaccess block WP writes.
	 *
	 * The -f condition serves the physical file directly (WordPress never
	 * loads); a missing file falls through to WP's rules and lands in the
	 * serve_chunk() fallback. Non-Apache hosts simply never apply this
	 * filter's output and always use the fallback.
	 *
	 * Stream-wrapped uploads (e.g. s3://…) suppress this block entirely: the
	 * target path cannot exist on local disk, so an -f condition against it
	 * is dead configuration. Every chunk request then falls through to the
	 * WP fallback, which streams through the wrapper via SitemapStorage —
	 * chunks always serve from the site origin regardless (the sitemaps.org
	 * host-scoping rule; Bing enforces it even though Google is lenient).
	 *
	 * @param string $rules mod_rewrite block WP is about to write.
	 * @return string Rules.
	 */
	public function prepend_apache_static_rules( string $rules ): string {
		if ( ! $this->settings->is_sitemap_enabled() || $this->storage->is_stream_wrapped() ) {
			return $rules;
		}

		$uploads = wp_upload_dir();
		$base    = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );

		if ( '' === $base ) {
			return $rules;
		}

		$directory = $base . '/' . SitemapStorage::DIRECTORY;

		$snippet  = "# BEGIN The Another SEO sitemap files\n";
		$snippet .= "<IfModule mod_rewrite.c>\n";
		$snippet .= "RewriteEngine On\n";

		$host = strtolower( (string) wp_parse_url( (string) home_url(), PHP_URL_HOST ) );
		$host = (string) preg_replace( '/^www\./', '', $host );

		if ( '' !== $host ) {
			// Static serving is host-scoped to the canonical home host (www
			// and apex forms): the raw file always carries canonical-host
			// URLs, so a request on any other domain this install answers on
			// (a multi-domain/Brand host) must fall through to the WP
			// fallback, where the taseo_sitemap_xml filter can rewrite them.
			$snippet .= 'RewriteCond %{HTTP_HOST} ^(?:www\.)?' . preg_quote( $host, '#' ) . '(?::\d+)?$ [NC]' . "\n";
		}

		// A logged-in request always reaches WordPress, so an admin preview
		// (uncached, live render) is never answered by the raw file instead.
		$snippet .= 'RewriteCond %{HTTP_COOKIE} !wordpress_logged_in_ [NC]' . "\n";
		$snippet .= 'RewriteCond %{DOCUMENT_ROOT}' . $directory . '/$1-sitemap-$2.xml -f' . "\n";
		$snippet .= 'RewriteRule ' . self::PATTERN_CHUNK . ' ' . $directory . '/$1-sitemap-$2.xml [L]' . "\n";
		$snippet .= "</IfModule>\n";
		$snippet .= "# END The Another SEO sitemap files\n\n";

		return $snippet . $rules;
	}
}
