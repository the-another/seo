<?php
/**
 * IndexNow Queue
 *
 * @package TheAnotherSEO
 * @since 1.11.0
 */

namespace TheAnother\Plugin\SEO\IndexNow;

use TheAnother\Plugin\SEO\Database\IndexNowQueueTable;

/**
 * Class IndexNowQueue
 *
 * Reads and writes the waiting URLs.
 */
class IndexNowQueue {

	/**
	 * Most URLs allowed to wait. A permalink change on a large catalogue
	 * touches every URL; past this the rest are dropped and left to the
	 * sitemaps.
	 *
	 * @var int
	 */
	public const CAP = 100000;

	/**
	 * Rows per INSERT.
	 *
	 * @var int
	 */
	private const INSERT_BATCH = 100;

	/**
	 * Add URLs; one already waiting is left as it is.
	 *
	 * @param array<string, string> $urls Host keyed by URL.
	 * @return int How many were dropped because the queue is full.
	 */
	public function add( array $urls ): int {
		global $wpdb;

		if ( array() === $urls ) {
			return 0;
		}

		if ( $this->count() >= self::CAP ) {
			return count( $urls );
		}

		$table = IndexNowQueueTable::get_table_name();

		foreach ( array_chunk( $urls, self::INSERT_BATCH, true ) as $chunk ) {
			$args = array();

			foreach ( $chunk as $url => $host ) {
				array_push( $args, md5( (string) $url ), $host, (string) $url );
			}

			$rows = implode( ',', array_fill( 0, count( $chunk ), '(%s, %s, %s)' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table, placeholders built above.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (url_hash, host, url) VALUES {$rows}", ...$args ) );
		}

		return 0;
	}

	/**
	 * How many URLs are waiting.
	 *
	 * @return int Count.
	 */
	public function count(): int {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, no input.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * The oldest waiting URLs of one host (a submission covers one host).
	 *
	 * @param int $limit Most to return.
	 * @return array{host: string, urls: array<int, string>} URLs keyed by row ID; empty host when nothing waits.
	 */
	public function next_batch( int $limit ): array {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$host = (string) $wpdb->get_var( "SELECT host FROM {$table} ORDER BY id ASC LIMIT 1" );

		$rows = '' === $host ? array() : $wpdb->get_results(
			$wpdb->prepare( "SELECT id, url FROM {$table} WHERE host = %s ORDER BY id ASC LIMIT %d", $host, $limit ),
			ARRAY_A
		);
		// phpcs:enable

		$urls = array();

		foreach ( (array) $rows as $row ) {
			$urls[ (int) $row['id'] ] = (string) $row['url'];
		}

		return array(
			'host' => $host,
			'urls' => $urls,
		);
	}

	/**
	 * Remove submitted rows.
	 *
	 * @param array<int, int> $ids Row IDs.
	 * @return void
	 */
	public function delete( array $ids ): void {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();

		foreach ( array_chunk( array_map( 'intval', $ids ), 1000 ) as $chunk ) {
			$list = implode( ',', $chunk );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
			$wpdb->query( "DELETE FROM {$table} WHERE id IN ({$list})" );
		}
	}
}
