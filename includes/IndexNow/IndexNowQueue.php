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
	 * Seconds a sent URL is remembered and not sent again.
	 *
	 * @var int
	 */
	private const REMEMBER = 86400;

	/**
	 * Add URLs. One already waiting is left as it is, and one sent within the
	 * last day is skipped, unless it is now removed or was removed then.
	 *
	 * @param array<string, array{host: string, removal: bool}> $urls Entries keyed by URL.
	 * @return int How many were dropped because the queue is full. Removals are never dropped.
	 */
	public function add( array $urls ): int {
		global $wpdb;

		if ( array() === $urls ) {
			return 0;
		}

		$dropped = 0;

		if ( $this->count() >= self::CAP ) {
			$removals = array_filter( $urls, static fn( array $entry ): bool => $entry['removal'] );
			$dropped  = count( $urls ) - count( $removals );
			$urls     = $removals;
		}

		$table  = IndexNowQueueTable::get_table_name();
		$cutoff = time() - self::REMEMBER;

		foreach ( array_chunk( $urls, self::INSERT_BATCH, true ) as $chunk ) {
			$args = array();

			foreach ( $chunk as $url => $entry ) {
				array_push( $args, md5( (string) $url ), $entry['host'], (string) $url, $entry['removal'] ? 1 : 0 );
			}

			$rows   = implode( ',', array_fill( 0, count( $chunk ), '(%s, %s, %s, %d)' ) );
			$args[] = $cutoff;

			// sent_at is assigned first: it has to see the removal flag as it was.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, placeholders built above.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (url_hash, host, url, removal) VALUES {$rows} ON DUPLICATE KEY UPDATE sent_at = IF(VALUES(removal) = 1 OR removal = 1 OR sent_at < %d, 0, sent_at), removal = VALUES(removal)", ...$args ) );
		}

		return $dropped;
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
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE sent_at = 0" );
	}

	/**
	 * Waiting URLs of one host (a submission covers one host), removals first.
	 *
	 * @param int                $limit    Most to return.
	 * @param array<int, string> $excluded Hosts to leave waiting.
	 * @return array{host: string, urls: array<int, string>} URLs keyed by row ID; empty host when nothing waits.
	 */
	public function next_batch( int $limit, array $excluded = array() ): array {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();
		$where = 'sent_at = 0';

		if ( array() !== $excluded ) {
			$marks = implode( ',', array_fill( 0, count( $excluded ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
			$where .= $wpdb->prepare( " AND host NOT IN ({$marks})", ...$excluded );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- own table; the exclusion is prepared above.
		$host = (string) $wpdb->get_var( "SELECT host FROM {$table} WHERE {$where} ORDER BY removal DESC, id ASC LIMIT 1" );

		$rows = '' === $host ? array() : $wpdb->get_results(
			$wpdb->prepare( "SELECT id, url FROM {$table} WHERE sent_at = 0 AND host = %s ORDER BY removal DESC, id ASC LIMIT %d", $host, $limit ),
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
	 * Remember rows as sent, and forget those sent more than a day ago.
	 *
	 * @param array<int, int> $ids Row IDs.
	 * @return void
	 */
	public function mark_sent( array $ids ): void {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();
		$now   = time();

		foreach ( array_chunk( array_map( 'intval', $ids ), 1000 ) as $chunk ) {
			$list = implode( ',', $chunk );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
			$wpdb->query( "UPDATE {$table} SET sent_at = {$now} WHERE id IN ({$list})" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE sent_at > 0 AND sent_at < %d", $now - self::REMEMBER ) );
	}

	/**
	 * Remove rows that will not be sent.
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
