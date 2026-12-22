<?php
/**
 * Settings Service
 *
 * @package TheAnotherSEO
 * @since 1.0.0
 */

namespace TheAnother\Plugin\SEO\Settings;

use TheAnother\Plugin\SEO\Domains\DomainRegistry;

/**
 * Class Settings
 *
 * Typed access over the single taseo_settings option array. All getters
 * carry their defaults so an empty option is fully functional.
 */
class Settings {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	public const OPTION_NAME = 'taseo_settings';

	/**
	 * Per-domain records, keyed by normalized host.
	 *
	 * The default domain is deliberately absent: it keeps the flat keys that
	 * predate this map, which is what lets the feature ship without a
	 * migration.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const DOMAINS_KEY = 'verification_domains';

	/**
	 * Verification by meta tag.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const METHOD_META = 'meta';

	/**
	 * Verification by served file.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const METHOD_FILE = 'file';

	/**
	 * Default schema.org type per object subtype.
	 *
	 * @var array<string, string>
	 */
	private const SCHEMA_TYPE_DEFAULTS = array(
		'post'    => 'Article',
		'page'    => 'WebPage',
		'product' => 'Product',
	);

	/**
	 * Engine slug => settings key for verification meta-tag codes.
	 *
	 * @var array<string, string>
	 */
	private const VERIFICATION_KEYS = array(
		'google'   => 'verify_google',
		'bing'     => 'verify_bing',
		'yandex'   => 'verify_yandex',
		'yahoo'    => 'verify_yahoo',
		'facebook' => 'verify_facebook',
	);

	/**
	 * Engine slug => settings key for the chosen verification method. Only the
	 * three services that offer both a tag and a file appear here; Yahoo and
	 * Meta publish no file method, so they have nothing to choose.
	 *
	 * @since 1.0.0
	 *
	 * @var array<string, string>
	 */
	private const VERIFICATION_METHOD_KEYS = array(
		'google' => 'verify_google_method',
		'bing'   => 'verify_bing_method',
		'yandex' => 'verify_yandex_method',
	);

	/**
	 * Get one settings key.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Default when unset.
	 * @return mixed Value.
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		$all = get_option( self::OPTION_NAME, array() );

		return is_array( $all ) && array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Merge values into the stored option.
	 *
	 * @param array<string, mixed> $values Values to merge.
	 * @return void
	 */
	public function update( array $values ): void {
		$all = get_option( self::OPTION_NAME, array() );
		$all = is_array( $all ) ? $all : array();

		update_option( self::OPTION_NAME, array_merge( $all, $values ) );
	}

	/**
	 * Post types the plugin manages.
	 *
	 * @return array<int, string> Post type names.
	 */
	public function get_enabled_post_types(): array {
		$stored = $this->get( 'enabled_post_types' );

		if ( is_array( $stored ) ) {
			return array_values( $stored );
		}

		$public = get_post_types( array( 'public' => true ), 'names' );
		unset( $public['attachment'] );

		return array_values( $public );
	}

	/**
	 * Taxonomies the plugin manages.
	 *
	 * @return array<int, string> Taxonomy names.
	 */
	public function get_enabled_taxonomies(): array {
		$stored = $this->get( 'enabled_taxonomies' );

		if ( is_array( $stored ) ) {
			return array_values( $stored );
		}

		$public = get_taxonomies( array( 'public' => true ), 'names' );
		unset( $public['post_format'] );

		return array_values( $public );
	}

	/**
	 * The subtype whose settings a subtype uses.
	 *
	 * A provider that splits a subtype only to route its rows (one subtype per
	 * canonical home, so each home's sitemap can list its own) maps the split
	 * subtypes back to the one the admin configures, through
	 * `taseo_settings_subtype`. Templates, schema type and the sitemap cache
	 * TTL then come from that subtype; indexable rows and sitemap chunks keep
	 * the real one. One hop only: the answer is not filtered again.
	 *
	 * @since 1.10.0
	 *
	 * @param string $object_type    Object type ('post', 'term', 'custom_page', 'system_page'; '' when unknown).
	 * @param string $object_subtype Object subtype.
	 * @return string Subtype to read settings for.
	 */
	public function settings_subtype( string $object_type, string $object_subtype ): string {
		/**
		 * Filters the subtype whose settings an object subtype uses.
		 *
		 * @since 1.10.0
		 *
		 * @param string $object_subtype Object subtype.
		 * @param string $object_type    Object type, '' when unknown (sitemap chunks).
		 */
		$mapped = apply_filters( 'taseo_settings_subtype', $object_subtype, $object_type );

		return is_string( $mapped ) && '' !== $mapped ? $mapped : $object_subtype;
	}

	/**
	 * Title template for a subtype.
	 *
	 * @param string $object_type    Object type.
	 * @param string $object_subtype Object subtype.
	 * @return string Template.
	 */
	public function get_title_template( string $object_type, string $object_subtype ): string {
		$templates = $this->get( 'title_templates', array() );
		$key       = $object_type . ':' . $this->settings_subtype( $object_type, $object_subtype );

		return is_array( $templates ) && ! empty( $templates[ $key ] )
			? (string) $templates[ $key ]
			: '%%title%% %%sep%% %%sitename%%';
	}

	/**
	 * Description template for a subtype.
	 *
	 * @param string $object_type    Object type.
	 * @param string $object_subtype Object subtype.
	 * @return string Template.
	 */
	public function get_description_template( string $object_type, string $object_subtype ): string {
		$templates = $this->get( 'description_templates', array() );
		$key       = $object_type . ':' . $this->settings_subtype( $object_type, $object_subtype );

		if ( is_array( $templates ) && ! empty( $templates[ $key ] ) ) {
			return (string) $templates[ $key ];
		}

		// %%excerpt%% is only ever guaranteed resolvable for post and term
		// rows (TemplateVariables::get_for() adds it there and nowhere
		// else). A custom_page has no built-in source of an excerpt-like
		// field — the registering plugin decides what, if anything, its
		// page's description is — so handing back that token as a default
		// would be a guess the type can't back up, and the validator would
		// reject it on every save until the plugin author overrides it. An
		// empty template means "no meta description", which MetaOutput
		// already handles.
		return 'custom_page' === $object_type ? '' : '%%excerpt%%';
	}

	/**
	 * Title separator.
	 *
	 * @return string Separator.
	 */
	public function get_separator(): string {
		return (string) $this->get( 'separator', '–' );
	}

	/**
	 * Whether Open Graph output is enabled.
	 *
	 * @return bool Enabled.
	 */
	public function is_open_graph_enabled(): bool {
		return (bool) $this->get( 'open_graph_enabled', true );
	}

	/**
	 * Whether Twitter Card output is enabled.
	 *
	 * @return bool Enabled.
	 */
	public function is_twitter_enabled(): bool {
		return (bool) $this->get( 'twitter_enabled', true );
	}

	/**
	 * Sitewide fallback social image attachment ID.
	 *
	 * @return int Attachment ID, 0 for none.
	 */
	public function get_default_social_image_id(): int {
		return (int) $this->get( 'default_social_image_id', 0 );
	}

	/**
	 * Sitewide fallback social image URL, overriding the attachment.
	 *
	 * @return string URL, or '' when unset.
	 */
	public function get_default_social_image_url(): string {
		return (string) $this->get( 'default_social_image_url', '' );
	}

	/**
	 * Facebook App ID.
	 *
	 * @return string App ID or ''.
	 */
	public function get_facebook_app_id(): string {
		return (string) $this->get( 'facebook_app_id', '' );
	}

	/**
	 * X/Twitter site handle (e.g. "@theanother").
	 *
	 * @return string Handle or ''.
	 */
	public function get_twitter_site(): string {
		return (string) $this->get( 'twitter_site', '' );
	}

	/**
	 * Schema.org type for a subtype.
	 *
	 * @param string $object_subtype Post type, taxonomy, or post subtype name.
	 * @param string $inherits_from  Owning post type, whose default applies
	 *                               when the subtype has none of its own.
	 * @return string Schema type.
	 */
	public function get_schema_type( string $object_subtype, string $inherits_from = '' ): string {
		$object_subtype = $this->settings_subtype( 'post', $object_subtype );
		$stored         = $this->get( 'schema_types', array() );

		if ( is_array( $stored ) && ! empty( $stored[ $object_subtype ] ) ) {
			return (string) $stored[ $object_subtype ];
		}

		if ( isset( self::SCHEMA_TYPE_DEFAULTS[ $object_subtype ] ) ) {
			return self::SCHEMA_TYPE_DEFAULTS[ $object_subtype ];
		}

		// A subtype is not in the defaults table — only post types are — so it
		// inherits its owner's. Auctions and items split out of `product` are
		// still products, and defaulting them to WebPage would quietly drop
		// the Product markup the post type had before it was split.
		return self::SCHEMA_TYPE_DEFAULTS[ $inherits_from ] ?? 'WebPage';
	}

	/**
	 * What the site represents in schema output.
	 *
	 * @return string 'organization' or 'person'.
	 */
	public function get_site_represents(): string {
		return (string) $this->get( 'site_represents', 'organization' );
	}

	/**
	 * Name of the represented entity.
	 *
	 * @return string Name.
	 */
	public function get_site_represents_name(): string {
		$stored = (string) $this->get( 'site_represents_name', '' );

		return '' !== $stored ? $stored : (string) get_bloginfo( 'name' );
	}

	/**
	 * Logo attachment ID for the Organization node.
	 *
	 * @return int Attachment ID, 0 for none.
	 */
	public function get_site_logo_id(): int {
		return (int) $this->get( 'site_logo_id', 0 );
	}

	/**
	 * Logo URL for the Organization node, overriding the attachment.
	 *
	 * @return string URL, or '' when unset.
	 */
	public function get_site_logo_url(): string {
		return (string) $this->get( 'site_logo_url', '' );
	}

	/**
	 * SameAs profile URLs.
	 *
	 * @return array<int, string> URLs.
	 */
	public function get_same_as_urls(): array {
		$stored = $this->get( 'same_as_urls', array() );

		return is_array( $stored ) ? array_values( array_filter( array_map( 'strval', $stored ) ) ) : array();
	}

	/**
	 * Breadcrumb separator.
	 *
	 * @return string Separator.
	 */
	public function get_breadcrumb_separator(): string {
		return (string) $this->get( 'breadcrumb_separator', '›' );
	}

	/**
	 * Breadcrumb home label.
	 *
	 * @return string Label.
	 */
	public function get_breadcrumb_home_label(): string {
		return (string) $this->get( 'breadcrumb_home_label', 'Home' );
	}

	/**
	 * Whether the final breadcrumb item is a link.
	 *
	 * @return bool Link the current item.
	 */
	public function breadcrumb_link_current(): bool {
		return (bool) $this->get( 'breadcrumb_link_current', false );
	}

	/**
	 * Whether trails include taxonomy term ancestors.
	 *
	 * @return bool Include ancestors.
	 */
	public function breadcrumb_include_taxonomy_ancestors(): bool {
		return (bool) $this->get( 'breadcrumb_include_taxonomy_ancestors', true );
	}

	/**
	 * Whether the XML sitemap feature is enabled.
	 *
	 * @return bool Enabled.
	 */
	public function is_sitemap_enabled(): bool {
		return (bool) $this->get( 'sitemap_enabled', true );
	}

	/**
	 * Whether URL changes are announced through IndexNow. Off by default.
	 *
	 * @return bool Enabled.
	 */
	public function is_indexnow_enabled(): bool {
		return (bool) $this->get( 'indexnow_enabled', false );
	}

	/**
	 * The IndexNow key, '' until one has been generated.
	 *
	 * @return string Key.
	 */
	public function get_indexnow_key(): string {
		$key = $this->get( 'indexnow_key', '' );

		// It names a served file, so only the generated shape is accepted.
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '';
	}

	/**
	 * Links per sitemap chunk file.
	 *
	 * 1000 is both the default and the hard ceiling (sitemaps.org allows
	 * 50k, but 1000 is this plugin's performance envelope per spec).
	 *
	 * @return int Cap, clamped to 1–1000.
	 */
	public function get_sitemap_max_links(): int {
		$stored = (int) $this->get( 'sitemap_max_links', 1000 );

		return max( 1, min( 1000, $stored ) );
	}

	/**
	 * Default Cache-Control max-age for sitemap responses, in seconds.
	 *
	 * A day. Sitemap chunk files settle under append-only packing — an
	 * earlier chunk changes only when one of its own URLs does — so the
	 * interesting case for a crawler is revalidation, not a cold fetch, and
	 * a long freshness window costs little. The conditional-request path
	 * (Last-Modified / 304) keeps a shorter window cheap for anyone who
	 * wants one.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	public const SITEMAP_CACHE_TTL_DEFAULT = 86400;

	/**
	 * Ceiling for any sitemap Cache-Control max-age, in seconds (one year —
	 * the largest value RFC 9111 suggests anyone means).
	 *
	 * @since 1.3.0
	 * @var int
	 */
	public const SITEMAP_CACHE_TTL_MAX = 31536000;

	/**
	 * Cache-Control max-age for sitemap responses that have no subtype of
	 * their own — the root index — and the fallback for every subtype
	 * without an override.
	 *
	 * @since 1.3.0
	 *
	 * @return int Seconds, clamped to 0–SITEMAP_CACHE_TTL_MAX.
	 */
	public function get_sitemap_cache_ttl(): int {
		return $this->clamp_cache_ttl( $this->get( 'sitemap_cache_ttl', self::SITEMAP_CACHE_TTL_DEFAULT ) );
	}

	/**
	 * Per-subtype Cache-Control overrides.
	 *
	 * One map covers post types, taxonomies and external URL families alike:
	 * all three share the subtype namespace (both registries reject keys that
	 * would collide), and the chunk registry and its files are keyed by
	 * subtype alone — so a subtype is exactly the granularity at which a
	 * sitemap file exists, and a second map keyed the same way would only be
	 * a second place for the same answer to drift.
	 *
	 * An absent key means "use the global value", so a newly registered
	 * subtype needs no migration and no save.
	 *
	 * @since 1.3.0
	 *
	 * @return array<string, int> Subtype key => seconds, clamped.
	 */
	public function get_sitemap_cache_ttl_overrides(): array {
		$stored = $this->get( 'sitemap_cache_ttl_overrides', array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$clean = array();

		foreach ( $stored as $subtype => $ttl ) {
			if ( ! is_scalar( $ttl ) ) {
				continue;
			}

			$clean[ (string) $subtype ] = $this->clamp_cache_ttl( $ttl );
		}

		return $clean;
	}

	/**
	 * Cache-Control max-age for one subtype's chunk files.
	 *
	 * @since 1.3.0
	 *
	 * @param string $subtype Post type, taxonomy, or family key.
	 * @return int Seconds.
	 */
	public function get_sitemap_cache_ttl_for( string $subtype ): int {
		$overrides = $this->get_sitemap_cache_ttl_overrides();

		return $overrides[ $this->settings_subtype( '', $subtype ) ] ?? $this->get_sitemap_cache_ttl();
	}

	/**
	 * Reduce a stored value to a usable max-age.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $ttl Stored value.
	 * @return int Seconds, clamped to 0–SITEMAP_CACHE_TTL_MAX.
	 */
	private function clamp_cache_ttl( $ttl ): int {
		return max( 0, min( self::SITEMAP_CACHE_TTL_MAX, (int) $ttl ) );
	}

	/**
	 * Family keys excluded from sitemap output.
	 *
	 * Stored as a disabled-list so absence means included — a newly
	 * registered family is on without a migration or a save.
	 *
	 * @since 0.3.0
	 *
	 * @return array<int, string> Disabled family keys.
	 */
	public function get_disabled_sitemap_families(): array {
		$stored = $this->get( 'sitemap_disabled_families', array() );

		return is_array( $stored ) ? array_values( array_map( 'strval', $stored ) ) : array();
	}

	/**
	 * Whether one external URL family is included in sitemap output.
	 *
	 * @since 0.3.0
	 *
	 * @param string $family Family key.
	 * @return bool Included.
	 */
	public function is_sitemap_family_enabled( string $family ): bool {
		return ! in_array( $this->settings_subtype( '', $family ), $this->get_disabled_sitemap_families(), true );
	}

	/**
	 * Verification meta-tag code for one service on one domain.
	 *
	 * @since 1.0.0 Added the $host parameter.
	 *
	 * @param string $engine Engine slug.
	 * @param string $host   Normalized host, '' for the default domain.
	 * @return string Code, '' when unset or unknown.
	 */
	public function get_verification_code( string $engine, string $host = '' ): string {
		$key = self::VERIFICATION_KEYS[ $engine ] ?? '';

		return '' === $key ? '' : $this->get_domain_value( $key, $host );
	}

	/**
	 * How one service verifies on one domain.
	 *
	 * Anything other than an explicit `file` resolves to `meta`: an engine with
	 * no file method, an unmigrated record, and a corrupted value all mean the
	 * same thing here, and printing a tag is the safe reading of "unknown" —
	 * serving an unexpected file at a guessable path is not.
	 *
	 * Does not inherit the default domain, matching codes and files: a domain's
	 * method is its own.
	 *
	 * @since 1.0.0
	 *
	 * @param string $engine Engine slug.
	 * @param string $host   Normalized host, '' for the default domain.
	 * @return string Settings::METHOD_META or Settings::METHOD_FILE.
	 */
	public function get_verification_method( string $engine, string $host = '' ): string {
		$key = self::VERIFICATION_METHOD_KEYS[ $engine ] ?? '';

		if ( '' === $key ) {
			return self::METHOD_META;
		}

		return self::METHOD_FILE === $this->get_domain_value( $key, $host )
			? self::METHOD_FILE
			: self::METHOD_META;
	}

	/**
	 * One domain's stored record.
	 *
	 * The argument is normalized first, like every other public host-taking
	 * method here: records are keyed on normalized hosts, so a caller passing
	 * `WWW.Example.com` must resolve the same record as `example.com`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $host Host, normalized or not.
	 * @return array<string, string> Record, empty when the domain has none.
	 */
	public function get_domain_record( string $host ): array {
		$host = DomainRegistry::normalize_host( $host );
		$all  = $this->get( self::DOMAINS_KEY, array() );

		if ( ! is_array( $all ) || ! isset( $all[ $host ] ) || ! is_array( $all[ $host ] ) ) {
			return array();
		}

		return array_map( 'strval', $all[ $host ] );
	}

	/**
	 * Read one key for one domain.
	 *
	 * Verification codes and files never inherit: a webmaster property is
	 * verified on its own, and handing a brand domain the default's code would
	 * quietly guarantee a failed verification rather than an obvious blank
	 * field. Tracking IDs do inherit, because brands commonly share one
	 * analytics property and re-typing it per domain is how they drift apart.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key     Settings key.
	 * @param string $host    Normalized host, '' for the default domain.
	 * @param bool   $inherit Fall back to the default domain when blank.
	 * @return string Value.
	 */
	private function get_domain_value( string $key, string $host, bool $inherit = false ): string {
		$host = DomainRegistry::normalize_host( $host );

		if ( '' === $host || DomainRegistry::default_host() === $host ) {
			return (string) $this->get( $key, '' );
		}

		$record = $this->get_domain_record( $host );
		$value  = isset( $record[ $key ] ) ? (string) $record[ $key ] : '';

		if ( '' !== $value || ! $inherit ) {
			return $value;
		}

		return (string) $this->get( $key, '' );
	}

	/**
	 * Stored tracking ID for one vendor on one domain.
	 *
	 * Vendor-agnostic by design: the tag registry declares which settings key
	 * belongs to which vendor, so a vendor added there needs no getter here.
	 * Inherits the default domain's value when this domain's own is blank.
	 *
	 * @since 1.5.0
	 *
	 * @param string $settings_key Settings key, e.g. 'analytics_ga4_id'.
	 * @param string $host         Normalized host, '' for the default domain.
	 * @return string ID or ''.
	 */
	public function get_tracking_id( string $settings_key, string $host = '' ): string {
		return $this->get_domain_value( $settings_key, $host, true );
	}

	/**
	 * GA4 measurement ID for one domain.
	 *
	 * @since 1.0.0 Added the $host parameter.
	 *
	 * @param string $host Normalized host, '' for the default domain.
	 * @return string ID or ''.
	 */
	public function get_ga4_id( string $host = '' ): string {
		return $this->get_tracking_id( 'analytics_ga4_id', $host );
	}

	/**
	 * Google Tag Manager container ID for one domain.
	 *
	 * @since 1.0.0 Added the $host parameter.
	 *
	 * @param string $host Normalized host, '' for the default domain.
	 * @return string ID or ''.
	 */
	public function get_gtm_id( string $host = '' ): string {
		return $this->get_tracking_id( 'analytics_gtm_id', $host );
	}

	/**
	 * Meta Pixel ID for one domain. Returned as a string, never cast to int: a
	 * leading zero is significant and casting would silently change the pixel.
	 *
	 * @since 1.0.0 Added the $host parameter.
	 *
	 * @param string $host Normalized host, '' for the default domain.
	 * @return string ID or ''.
	 */
	public function get_meta_pixel_id( string $host = '' ): string {
		return $this->get_tracking_id( 'meta_pixel_id', $host );
	}

	/**
	 * Reduce raw input to a clean list of bare hostnames.
	 *
	 * Accepts a newline/comma separated string or an array; strips scheme,
	 * credentials, port, path and a leading dot; lower-cases; drops anything
	 * that is not a dotted hostname; de-duplicates.
	 *
	 * @since 1.5.0
	 *
	 * @param mixed $raw String or array of hosts.
	 * @return array<int, string> Hostnames.
	 */
	public static function sanitize_hostnames( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\r\n,]+/', $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$hosts = array();

		foreach ( $raw as $entry ) {
			if ( ! is_scalar( $entry ) ) {
				continue;
			}

			$host = strtolower( trim( (string) $entry ) );
			$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host );
			$host = (string) preg_replace( '#[/?\#].*$#', '', $host );
			$host = (string) preg_replace( '/^.*@/', '', $host );
			$host = (string) preg_replace( '/:\d*$/', '', $host );
			$host = ltrim( $host, '.' );

			if ( 1 === preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host ) ) {
				$hosts[] = $host;
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * GA4 cross-domain linker hostnames stored in settings.
	 *
	 * @since 1.5.0
	 *
	 * @return array<int, string> Hostnames, empty by default.
	 */
	public function get_ga4_linker_domains(): array {
		return self::sanitize_hostnames( $this->get( 'analytics_ga4_linker_domains', array() ) );
	}
}
