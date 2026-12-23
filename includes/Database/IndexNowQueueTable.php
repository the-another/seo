<?php
/**
 * IndexNow Queue Table Schema
 *
 * @package TheAnotherSEO
 * @since 1.11.0
 */

namespace TheAnother\Plugin\SEO\Database;

/**
 * Class IndexNowQueueTable
 *
 * Owns wp_taseo_indexnow_queue: the URLs waiting to be submitted. A table and
 * not an option, because importers write from several processes at once and
 * the unique hash makes a URL wait only once however often it changes. A sent
 * row stays for a day (sent_at set), so the same URL is not sent again. It is
 * created only once IndexNow is switched on.
 */
class IndexNowQueueTable {

	/**
	 * Database schema version. Bump on any schema change.
	 *
	 * @var string
	 */
	public const DB_VERSION = '1.1.0';

	/**
	 * Version option name.
	 *
	 * @var string
	 */
	private const DB_VERSION_OPTION = 'taseo_indexnow_db_version';

	/**
	 * Get the fully prefixed table name.
	 *
	 * @return string Table name.
	 */
	public static function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'taseo_indexnow_queue';
	}

	/**
	 * Get the dbDelta-compatible CREATE TABLE statement.
	 *
	 * @return string SQL schema.
	 */
	public static function get_schema(): string {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url_hash CHAR(32) NOT NULL,
			host VARCHAR(191) NOT NULL,
			url TEXT NOT NULL,
			removal TINYINT(1) NOT NULL DEFAULT 0,
			object_type VARCHAR(16) NOT NULL DEFAULT '',
			object_subtype VARCHAR(64) NOT NULL DEFAULT '',
			object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			queued_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			claimed TINYINT(1) NOT NULL DEFAULT 0,
			sent_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY pending (sent_at, removal, host)
		) {$charset_collate};";
	}

	/**
	 * Run the schema migration when the stored version is outdated.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( version_compare( get_option( self::DB_VERSION_OPTION, '0' ), self::DB_VERSION, '<' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			dbDelta( self::get_schema() );

			// Only a table that is really there counts: a failed CREATE is
			// tried again on the next request.
			global $wpdb;

			$table_name = self::get_table_name();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) ) === $table_name ) {
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
			}
		}
	}

	/**
	 * Drop the table and forget the recorded schema version.
	 *
	 * @return void
	 */
	public static function drop_table(): void {
		global $wpdb;

		$table_name = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dropping the plugin's own table on uninstall is the point.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );

		delete_option( self::DB_VERSION_OPTION );
	}
}
