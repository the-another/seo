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
	 * Seconds a URL waits before it may be sent, so that everything one save
	 * writes (SEO fields come after the post, and from the block editor in a
	 * second request) is in place when it is looked at.
	 *
	 * @var int
	 */
	private const SETTLE = 60;

	/**
	 * Take the right to submit; only one submission runs at a time. The
	 * database frees the lock if the process dies.
	 *
	 * @return bool Taken.
	 */
	public function lock(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock_name() ) );
	}

	/**
	 * Give the right to submit back.
	 *
	 * @return void
	 */
	public function unlock(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock_name() ) );
	}

	/**
	 * Lock name, one per site.
	 *
	 * @return string Name.
	 */
	private function lock_name(): string {
		return 'taseo_indexnow_' . md5( DB_NAME . IndexNowQueueTable::get_table_name() );
	}

	/**
	 * Add URLs. One already waiting is left waiting, and one sent within the
	 * last day is skipped, unless it is now removed or was removed then.
	 * Adding a URL takes it out of a batch that is being posted.
	 *
	 * @param array<string, array{host: string, removal: bool, type: string, subtype: string, id: int}> $urls Entries keyed by URL.
	 * @return array{dropped: int, failed: int} URLs dropped because the queue is full (removals never are), and URLs the database refused.
	 */
	public function add( array $urls ): array {
		global $wpdb;

		$result = array(
			'dropped' => 0,
			'failed'  => 0,
		);

		if ( array() === $urls ) {
			return $result;
		}

		if ( $this->count() >= self::CAP ) {
			$removals          = array_filter( $urls, static fn( array $entry ): bool => $entry['removal'] );
			$result['dropped'] = count( $urls ) - count( $removals );
			$urls              = $removals;
		}

		$table  = IndexNowQueueTable::get_table_name();
		$now    = time();
		$cutoff = $now - self::REMEMBER;

		foreach ( array_chunk( $urls, self::INSERT_BATCH, true ) as $chunk ) {
			$args = array();

			foreach ( $chunk as $url => $entry ) {
				array_push( $args, md5( (string) $url ), $entry['host'], (string) $url, $entry['removal'] ? 1 : 0, $entry['type'], $entry['subtype'], $entry['id'], $now );
			}

			$rows   = implode( ',', array_fill( 0, count( $chunk ), '(%s, %s, %s, %d, %s, %s, %d, %d)' ) );
			$args[] = $cutoff;

			// Order matters: queued_at and sent_at have to see the row as it was.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, placeholders built above.
			$written = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (url_hash, host, url, removal, object_type, object_subtype, object_id, queued_at) VALUES {$rows} ON DUPLICATE KEY UPDATE queued_at = IF(sent_at > 0, VALUES(queued_at), queued_at), claimed = 0, sent_at = IF(VALUES(removal) = 1 OR removal = 1 OR sent_at < %d, 0, sent_at), removal = VALUES(removal), object_type = VALUES(object_type), object_subtype = VALUES(object_subtype), object_id = VALUES(object_id)", ...$args ) );

			if ( false === $written ) {
				$result['failed'] += count( $chunk );
			}
		}

		return $result;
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
	 * Claim the settled, waiting URLs of one host (a submission covers one
	 * host), removals first.
	 *
	 * @param int                $limit    Most to return.
	 * @param array<int, string> $excluded Hosts to leave waiting.
	 * @return array{host: string, rows: array<int, array{url: string, removal: bool, type: string, subtype: string, id: int}>} Rows keyed by row ID; empty host when nothing is due.
	 */
	public function next_batch( int $limit, array $excluded = array() ): array {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();
		$where = $wpdb->prepare( 'sent_at = 0 AND queued_at <= %d', time() - self::SETTLE );

		if ( array() !== $excluded ) {
			$marks = implode( ',', array_fill( 0, count( $excluded ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
			$where .= $wpdb->prepare( " AND host NOT IN ({$marks})", ...$excluded );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- own table; the conditions are prepared above.
		$host = (string) $wpdb->get_var( "SELECT host FROM {$table} WHERE {$where} ORDER BY removal DESC, id ASC LIMIT 1" );

		$found = '' === $host ? array() : $wpdb->get_results(
			$wpdb->prepare( "SELECT id, url, removal, object_type, object_subtype, object_id FROM {$table} WHERE {$where} AND host = %s ORDER BY removal DESC, id ASC LIMIT %d", $host, $limit ),
			ARRAY_A
		);
		// phpcs:enable

		$rows = array();

		foreach ( (array) $found as $row ) {
			$rows[ (int) $row['id'] ] = array(
				'url'     => (string) $row['url'],
				'removal' => (bool) (int) $row['removal'],
				'type'    => (string) $row['object_type'],
				'subtype' => (string) $row['object_subtype'],
				'id'      => (int) $row['object_id'],
			);
		}

		$this->update_ids( "UPDATE {$table} SET claimed = 1", array_keys( $rows ), '' );

		return array(
			'host' => $host,
			'rows' => $rows,
		);
	}

	/**
	 * Remember claimed rows as sent, and forget those sent more than a day
	 * ago. A row added again since it was claimed stays waiting.
	 *
	 * @param array<int, int> $ids Row IDs.
	 * @return void
	 */
	public function mark_sent( array $ids ): void {
		global $wpdb;

		$table = IndexNowQueueTable::get_table_name();
		$now   = time();

		$this->update_ids( "UPDATE {$table} SET sent_at = {$now}", $ids, ' AND claimed = 1' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE sent_at > 0 AND sent_at < %d", $now - self::REMEMBER ) );
	}

	/**
	 * Remove claimed rows that will not be sent.
	 *
	 * @param array<int, int> $ids Row IDs.
	 * @return void
	 */
	public function delete( array $ids ): void {
		$table = IndexNowQueueTable::get_table_name();

		$this->update_ids( "DELETE FROM {$table}", $ids, ' AND claimed = 1' );
	}

	/**
	 * Run a statement over a list of row IDs, in slices.
	 *
	 * @param string          $statement Statement up to its WHERE.
	 * @param array<int, int> $ids       Row IDs.
	 * @param string          $condition Extra condition.
	 * @return void
	 */
	private function update_ids( string $statement, array $ids, string $condition ): void {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $ids ), 1000 ) as $chunk ) {
			$list = implode( ',', $chunk );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- literals and integers only.
			$wpdb->query( "{$statement} WHERE id IN ({$list}){$condition}" );
		}
	}
}
