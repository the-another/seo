<?php
/**
 * Sitemap Storage
 *
 * @package TheAnotherSEO
 * @since 0.3.0
 */

declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Sitemap;

/**
 * Class SitemapStorage
 *
 * The single owner of every filesystem touch in the sitemap module. Paths
 * are resolved through wp_upload_dir() on every call — never cached across
 * requests — so an offload plugin that filters upload_dir to a stream
 * wrapper (s3://…) transparently relocates every write, read, exists-check,
 * and delete to object storage. PHP's fopen-family functions (which
 * WP_Filesystem_Direct, file_exists() and readfile() use) all support
 * registered stream wrappers.
 *
 * Mirror-style offloaders that only sync attachments do not filter
 * upload_dir; there the files simply stay local and behave exactly as
 * before — correct in both worlds, no special-casing.
 *
 * @since 0.3.0
 */
class SitemapStorage {

	/**
	 * Directory under uploads/ holding all chunk files.
	 *
	 * @var string
	 */
	public const DIRECTORY = 'taseo-sitemaps';

	/**
	 * Regex pattern for chunk file names: {subtype}-sitemap-{n}.xml
	 *
	 * Declared without PCRE delimiters so both preg_match() (which needs them)
	 * and Apache RewriteRule directives (which use bare patterns) can reference
	 * the single owner of the {subtype}-sitemap-{n}.xml naming convention that
	 * get_file_name() produces. SitemapServer::PATTERN_CHUNK aliases this
	 * constant for the WP rewrite API, and the .htaccess Apache block uses it
	 * directly via self::PATTERN_CHUNK.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	public const CHUNK_NAME_PATTERN = '^([a-z0-9_-]+)-sitemap-([0-9]+)\.xml$';

	/**
	 * Absolute path of the sitemap directory.
	 *
	 * @since 0.3.0
	 * @return string Path without trailing slash.
	 */
	public function get_directory_path(): string {
		$uploads = wp_upload_dir();

		return trailingslashit( (string) $uploads['basedir'] ) . self::DIRECTORY;
	}

	/**
	 * Public names of renamed subtypes, from the `taseo_sitemap_slugs` filter.
	 *
	 * A subtype's chunk files are named after the subtype key by default
	 * (`vendor_store-sitemap-1.xml`). An integration can give a family a
	 * public name without renaming the key its rows, settings and filters
	 * use: the key stays internal, only file names and URLs change. Entries
	 * are dropped one by one when invalid: a slug outside `[a-z0-9_-]`, one
	 * already given to another subtype, one that is another mapped subtype's
	 * own key, or a registered post type or taxonomy name (the names would
	 * collide). Family and custom-page keys of other plugins are not known
	 * here: a provider must not map onto one of those.
	 *
	 * @since 1.9.0
	 * @return array<string, string> Subtype key => public slug, only those that differ.
	 */
	public function get_slugs(): array {
		/**
		 * Filters the public file-name slug of sitemap subtypes.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string, string> $slugs Subtype key => slug, e.g.
		 *                                     array( 'vendor_store' => 'auctioneer' ).
		 */
		$raw   = apply_filters( 'taseo_sitemap_slugs', array() );
		$slugs = array();

		if ( ! is_array( $raw ) || array() === $raw ) {
			return $slugs;
		}

		// A slug that is a registered post type or taxonomy would share that
		// subtype's file names and hide its chunks.
		$taken = array_merge( array_keys( get_post_types() ), array_keys( get_taxonomies() ) );

		foreach ( $raw as $subtype => $slug ) {
			$subtype = (string) $subtype;
			$slug    = is_string( $slug ) ? $slug : '';

			if ( '' === $subtype || $slug === $subtype || 1 !== preg_match( '/^[a-z0-9_-]+$/', $slug ) || in_array( $slug, $taken, true ) ) {
				continue;
			}

			if ( in_array( $slug, $slugs, true ) || array_key_exists( $slug, $raw ) ) {
				continue;
			}

			$slugs[ $subtype ] = $slug;
		}

		return $slugs;
	}

	/**
	 * Public slug of a subtype: its mapped name, or the key itself.
	 *
	 * @since 1.9.0
	 * @param string $subtype Subtype key.
	 * @return string Slug.
	 */
	public function get_slug( string $subtype ): string {
		return $this->get_slugs()[ $subtype ] ?? $subtype;
	}

	/**
	 * Subtype a public slug stands for: the one mapped to it, or the slug
	 * itself when nothing is.
	 *
	 * @since 1.9.0
	 * @param string $slug Public slug from a URL or file name.
	 * @return string Subtype key.
	 */
	public function get_subtype_for_slug( string $slug ): string {
		$subtype = array_search( $slug, $this->get_slugs(), true );

		return false === $subtype ? $slug : (string) $subtype;
	}

	/**
	 * Whether a name is a renamed subtype's old public name: its key, which
	 * now answers with a redirect to the mapped slug.
	 *
	 * @since 1.9.0
	 * @param string $name Name from a URL.
	 * @return bool
	 */
	public function is_retired_name( string $name ): bool {
		return array_key_exists( $name, $this->get_slugs() );
	}

	/**
	 * File name for a chunk: {slug}-sitemap-{n}.xml, the slug being the
	 * subtype's public name (get_slug()).
	 *
	 * @since 0.3.0
	 * @param array<string, mixed> $chunk Registry row (object_subtype, chunk_number).
	 * @return string File name.
	 */
	public function get_file_name( array $chunk ): string {
		return self::file_name_for( $this->get_slug( (string) $chunk['object_subtype'] ), (int) $chunk['chunk_number'] );
	}

	/**
	 * File name for a slug and chunk number, whatever the slug map says: for
	 * a file under a name no longer current (a renamed family's old files).
	 *
	 * @since 1.9.0
	 * @param string $slug   Public slug.
	 * @param int    $number Chunk number.
	 * @return string File name.
	 */
	public static function file_name_for( string $slug, int $number ): string {
		return sprintf( '%s-sitemap-%d.xml', $slug, $number );
	}

	/**
	 * Split a chunk file name back into the subtype and number that built it.
	 *
	 * Since 1.9.0 the name carries the subtype's public slug, mapped back here.
	 *
	 * The inverse of get_file_name(), and deliberately next to it: this class
	 * is the only place that knows the {subtype}-sitemap-{n}.xml convention,
	 * and a second copy of the pattern elsewhere would be free to drift from
	 * the one that writes the files.
	 *
	 * The subtype group is greedy so that a key which itself contains
	 * "-sitemap-{n}" round-trips to the same chunk rather than to a shorter
	 * prefix. The pattern is shared with SitemapServer::PATTERN_CHUNK and the
	 * Apache .htaccess block via CHUNK_NAME_PATTERN, ensuring all three
	 * consumers stay synchronized.
	 *
	 * @since 1.1.0
	 * @param string $file_name Bare file name.
	 * @return array{object_subtype: string, chunk_number: int}|null Chunk
	 *               identity in the shape delete()/exists() accept, or null
	 *               when the name is not a chunk file.
	 */
	public function parse_file_name( string $file_name ): ?array {
		if ( 1 !== preg_match( '/' . self::CHUNK_NAME_PATTERN . '/', $file_name, $matches ) ) {
			return null;
		}

		$number = (int) $matches[2];

		if ( $number < 1 ) {
			// Chunk numbers start at 1; a zero can only come from a hand-made
			// file name, never from get_file_name().
			return null;
		}

		// The name carries the public slug; map it back to the subtype key.
		// A retired name (a renamed subtype's old key) parses to that key,
		// so get_file_name() of the result differs from the name: the
		// caller can tell a stale file from a current one.
		return array(
			'object_subtype' => $this->get_subtype_for_slug( $matches[1] ),
			'chunk_number'   => $number,
		);
	}

	/**
	 * Every file name present in the sitemap directory.
	 *
	 * Goes through WP_Filesystem rather than glob()/scandir() for the same
	 * reason write() does: the directory may be a stream wrapper, and an
	 * unlistable directory has to be indistinguishable from a failure here,
	 * not a fatal.
	 *
	 * @since 1.1.0
	 * @return array<int, string> Bare file names, unsorted; empty when the
	 *               directory is absent or cannot be listed.
	 */
	public function list_files(): array {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return array();
		}

		$listing = $wp_filesystem->dirlist( $this->get_directory_path() );

		if ( ! is_array( $listing ) ) {
			return array();
		}

		$names = array();

		foreach ( $listing as $name => $entry ) {
			if ( is_array( $entry ) && isset( $entry['type'] ) && 'f' !== $entry['type'] ) {
				continue;
			}

			$names[] = (string) $name;
		}

		return $names;
	}

	/**
	 * Absolute path of a chunk's file.
	 *
	 * @since 0.3.0
	 * @param array<string, mixed> $chunk Registry row.
	 * @return string Path.
	 */
	public function get_file_path( array $chunk ): string {
		return trailingslashit( $this->get_directory_path() ) . $this->get_file_name( $chunk );
	}

	/**
	 * Whether sitemap files can be written at all.
	 *
	 * @since 0.3.0
	 * @return bool Uploads dir resolved and writable.
	 */
	public function is_writable(): bool {
		$uploads = wp_upload_dir();

		return empty( $uploads['error'] ) && wp_is_writable( (string) $uploads['basedir'] );
	}

	/**
	 * Whether uploads resolve to a PHP stream wrapper (offloaded storage).
	 *
	 * The Apache static-serve rules are suppressed in this mode: a rewrite
	 * target that cannot exist on the local disk is dead configuration.
	 *
	 * @since 0.3.0
	 * @return bool Stream-wrapped.
	 */
	public function is_stream_wrapped(): bool {
		$uploads = wp_upload_dir();

		return str_contains( (string) $uploads['basedir'], '://' );
	}

	/**
	 * Write one chunk's file (creates the directory as needed).
	 *
	 * @since 0.3.0
	 * @param array<string, mixed> $chunk    Registry row.
	 * @param string               $contents File contents.
	 * @return bool Success.
	 */
	public function write( array $chunk, string $contents ): bool {
		if ( ! wp_mkdir_p( $this->get_directory_path() ) ) {
			return false;
		}

		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return false;
		}

		return (bool) $wp_filesystem->put_contents(
			$this->get_file_path( $chunk ),
			$contents,
			defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644
		);
	}

	/**
	 * Remove a chunk's file if present.
	 *
	 * @since 0.3.0
	 * @param array<string, mixed> $chunk Registry row.
	 * @return void
	 */
	public function delete( array $chunk ): void {
		$this->delete_by_name( $this->get_file_name( $chunk ) );
	}

	/**
	 * Delete a file of the sitemap directory by its bare name.
	 *
	 * For a file whose name no longer matches its chunk (a renamed family's
	 * old file), which delete() would miss.
	 *
	 * @since 1.9.0
	 * @param string $file_name Bare file name, as list_files() returns it.
	 * @return void
	 */
	public function delete_by_name( string $file_name ): void {
		$path = trailingslashit( $this->get_directory_path() ) . basename( $file_name );

		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Whether a chunk's file exists.
	 *
	 * @since 0.3.0
	 * @param array<string, mixed> $chunk Registry row.
	 * @return bool Exists.
	 */
	public function exists( array $chunk ): bool {
		return file_exists( $this->get_file_path( $chunk ) );
	}

	/**
	 * Modification time of a chunk's file.
	 *
	 * @since 1.1.0
	 * @param array<string, mixed> $chunk Registry row.
	 * @return int|null Unix timestamp, or null when the file is absent or unreadable.
	 */
	public function modified_time( array $chunk ): ?int {
		return $this->modified_time_by_name( $this->get_file_name( $chunk ) );
	}

	/**
	 * Modification time of a file of the sitemap directory, by bare name.
	 *
	 * @since 1.9.0
	 * @param string $file_name Bare file name.
	 * @return int|null Unix time, or null when absent or unreadable.
	 */
	public function modified_time_by_name( string $file_name ): ?int {
		$path = trailingslashit( $this->get_directory_path() ) . basename( $file_name );

		if ( ! file_exists( $path ) ) {
			return null;
		}

		$modified = filemtime( $path );

		return false === $modified ? null : $modified;
	}

	/**
	 * Read a chunk's file into a string.
	 *
	 * The in-memory sibling of stream(), for serve paths that must transform
	 * the XML before echoing (the taseo_sitemap_xml egress filter). Bounded by
	 * the chunk cap — at most ~1000 <url> entries — so the copy is small.
	 *
	 * @since 1.2.0
	 * @param array<string, mixed> $chunk Registry row.
	 * @return string|null Contents, or null when the file is absent or unreadable.
	 */
	public function read( array $chunk ): ?string {
		$path = $this->get_file_path( $chunk );

		if ( ! file_exists( $path ) ) {
			return null;
		}

		// Never generated here — only reads what the sweep already built.
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- reading a plugin-generated file (local or stream-wrapped) for the filtered serve path.

		return false === $contents ? null : $contents;
	}

	/**
	 * Stream a chunk's file to the output buffer.
	 *
	 * @since 0.3.0
	 * @param array<string, mixed> $chunk Registry row.
	 * @return bool True when the file existed and was streamed.
	 */
	public function stream( array $chunk ): bool {
		$path = $this->get_file_path( $chunk );

		if ( ! file_exists( $path ) ) {
			return false;
		}

		// Never generated here — only reads what the sweep already built.
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- streaming a plugin-generated file (local or stream-wrapped) is the designed fallback path.

		return true;
	}

	/**
	 * Remove the sitemap directory and everything in it.
	 *
	 * The inverse of write()'s wp_mkdir_p(), and the reason uninstall does not
	 * reach for rmdir()/unlink() itself: this class stays the single owner of
	 * every filesystem touch, so a stream-wrapped uploads dir (s3://…) is torn
	 * down through the same abstraction that built it. Chunk files are the one
	 * artifact that keeps *serving* after the plugin is deleted — the rewrite
	 * rule is gone, but the webserver still hands out the physical XML — so
	 * this runs first during uninstall, before anything that can fail.
	 *
	 * @since 1.4.0
	 * @return bool True when the directory is gone (including when it never
	 *              existed); false when the filesystem was unavailable or the
	 *              removal failed.
	 */
	public function delete_directory(): bool {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return false;
		}

		$path = $this->get_directory_path();

		if ( ! $wp_filesystem->exists( $path ) ) {
			return true;
		}

		return (bool) $wp_filesystem->rmdir( $path, true );
	}
}
