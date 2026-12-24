<?php
/**
 * Sitemap File Repository
 *
 * @package TheAnotherSEO
 * @since 1.0.0
 */

namespace TheAnother\Plugin\SEO\Sitemap;

use TheAnother\Plugin\SEO\Database\SitemapFilesTable;

/**
 * Class SitemapFileRepository
 *
 * All reads/writes against wp_taseo_sitemap_files. Slot claims and releases
 * are single conditional UPDATEs so concurrent saves can never overshoot the
 * cap or underflow the counter — a claim that affects zero rows means
 * another process took the last slot and the caller re-runs its search.
 */
class SitemapFileRepository {

	/**
	 * Fetch one registry row.
	 *
	 * @param int $chunk_id Chunk row ID.
	 * @return array<string, mixed>|null Row or null.
	 */
	public function get( int $chunk_id ): ?array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $chunk_id ),
			ARRAY_A
		);
		// phpcs:enable

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch one registry row by its natural key, for the paths that only
	 * know a subtype and chunk number (SitemapServer's chunk URL routing).
	 *
	 * @param string $object_subtype Post type or taxonomy slug.
	 * @param int    $chunk_number   Chunk number.
	 * @return array<string, mixed>|null Row or null.
	 */
	public function get_by_subtype_and_number( string $object_subtype, int $chunk_number ): ?array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE object_subtype = %s AND chunk_number = %d", $object_subtype, $chunk_number ),
			ARRAY_A
		);
		// phpcs:enable

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The subtype's newest chunk, when it still has room.
	 *
	 * Packing is append-only: only the last chunk of a subtype ever gains
	 * members. Slots freed further down the range (a URL expired, was
	 * unpublished, or was deleted) are deliberately left as holes rather
	 * than reused, which is what makes a chunk file settle. An earlier
	 * chunk can then only shrink, and once it reaches zero it is
	 * tombstoned and its file removed — so a sub-sitemap retires whole
	 * instead of being permanently recycled.
	 *
	 * Refilling holes would mean the opposite on both counts: the oldest
	 * files would be rewritten every time anything new arrived (moving
	 * their <lastmod> and forcing crawlers to re-fetch a file whose other
	 * entries did not change), and no chunk would ever drain.
	 *
	 * Hence the deliberately unfiltered query: the cap is applied to the
	 * tail row in PHP, never as a `link_count < %d` WHERE clause, because
	 * such a clause would skip past a full tail and hand back an earlier,
	 * partly drained chunk. A full tail returns null, which is the
	 * caller's signal to append a new chunk.
	 *
	 * @param string $object_subtype Post type or taxonomy slug.
	 * @param int    $cap            Configured links-per-file cap.
	 * @return array<string, mixed>|null Tail row with room, or null when the
	 *                                   tail is full or the subtype has no
	 *                                   chunks yet.
	 */
	public function find_open_tail_chunk( string $object_subtype, int $cap ): ?array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE object_subtype = %s ORDER BY chunk_number DESC LIMIT 1",
				$object_subtype
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $row ) || (int) $row['link_count'] >= $cap ) {
			return null;
		}

		return $row;
	}

	/**
	 * Atomically claim one slot in a chunk.
	 *
	 * The conditional WHERE makes the read-then-write race impossible: if a
	 * concurrent save took the last slot after our search, zero rows are
	 * affected and the caller re-runs the search instead of overshooting.
	 *
	 * @param int $chunk_id Chunk row ID.
	 * @param int $cap      Configured links-per-file cap.
	 * @return bool True when the slot was claimed.
	 */
	public function claim_slot( int $chunk_id, int $cap ): bool {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET link_count = link_count + 1, is_dirty = 1 WHERE id = %d AND link_count < %d",
				$chunk_id,
				$cap
			)
		);
		// phpcs:enable

		return (int) $affected > 0;
	}

	/**
	 * Create the next chunk for a subtype with its first slot pre-claimed.
	 *
	 * Two processes can race to create the same chunk_number; the unique key
	 * on (object_subtype, chunk_number) rejects the loser, who gets null and
	 * re-runs the search (the winner's chunk now has room).
	 *
	 * @param string $object_subtype Post type or taxonomy slug.
	 * @return array<string, mixed>|null New row, or null on a lost creation race.
	 */
	public function create_chunk( string $object_subtype ): ?array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$next = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(MAX(chunk_number), 0) + 1 FROM {$table} WHERE object_subtype = %s",
				$object_subtype
			)
		);

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (object_subtype, chunk_number, link_count, is_dirty) VALUES (%s, %d, 1, 1)",
				$object_subtype,
				$next
			)
		);
		// phpcs:enable

		if ( false === $inserted || 0 === (int) $inserted ) {
			return null;
		}

		return $this->get( (int) $wpdb->insert_id );
	}

	/**
	 * Give one slot back and report how many links remain.
	 *
	 * @param int $chunk_id Chunk row ID.
	 * @return int Remaining link_count (0 means the chunk should be deleted).
	 */
	public function release_slot( int $chunk_id ): int {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET link_count = link_count - 1, is_dirty = 1 WHERE id = %d AND link_count > 0",
				$chunk_id
			)
		);

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT link_count FROM {$table} WHERE id = %d", $chunk_id )
		);
		// phpcs:enable
	}

	/**
	 * Give several slots of one chunk back at once.
	 *
	 * @since 1.13.0
	 * @param int $chunk_id Chunk row ID.
	 * @param int $slots    Slots to give back.
	 * @return int Remaining link_count.
	 */
	public function release_slots( int $chunk_id, int $slots ): int {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// The column is unsigned: subtracting past zero would be an error.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET link_count = IF( link_count > %d, link_count - %d, 0 ), is_dirty = 1 WHERE id = %d",
				$slots,
				$slots,
				$chunk_id
			)
		);

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT link_count FROM {$table} WHERE id = %d", $chunk_id )
		);
		// phpcs:enable
	}

	/**
	 * Tombstone a registry row (the physical file is the caller's problem).
	 *
	 * Setting generated_at = NULL delists the chunk from the root index (the
	 * same guard render_root_index() already uses for never-swept chunks);
	 * is_dirty = 0 because a tombstoned chunk has nothing left to render —
	 * the sweep would otherwise pick it up forever. The zero-link row itself
	 * is kept, not deleted: it is the durable memory that this chunk existed,
	 * which is what lets SitemapServer answer 410 instead of 404 for its URL.
	 *
	 * Conditioned on link_count = 0: a concurrent assign() can reclaim this
	 * chunk (bump it back to 1 link) between the caller's zero-link read and
	 * this tombstone. Without the guard we would blank out a live chunk's
	 * generated_at, hiding it from the index. With the guard, that race just
	 * makes the update affect zero rows — the claimer's chunk survives, and
	 * the caller is expected to treat a false return as "leave it alone",
	 * not as an error.
	 *
	 * @param int $chunk_id Chunk row ID.
	 * @return bool True when the row was tombstoned, false when a concurrent
	 *              claim reclaimed the chunk first.
	 */
	public function tombstone_chunk( int $chunk_id ): bool {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$affected = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET generated_at = NULL, is_dirty = 0 WHERE id = %d AND link_count = 0", $chunk_id )
		);
		// phpcs:enable

		return (int) $affected > 0;
	}

	/**
	 * Flag one chunk for rebuild.
	 *
	 * @param int $chunk_id Chunk row ID.
	 * @return void
	 */
	public function mark_dirty( int $chunk_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( SitemapFilesTable::get_table_name(), array( 'is_dirty' => 1 ), array( 'id' => $chunk_id ) );
	}

	/**
	 * Flag every chunk of one subtype for rebuild (its public slug changed).
	 *
	 * @since 1.9.0
	 * @param string $object_subtype Subtype key.
	 * @return void
	 */
	public function mark_subtype_dirty( string $object_subtype ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( SitemapFilesTable::get_table_name(), array( 'is_dirty' => 1 ), array( 'object_subtype' => $object_subtype ) );
	}

	/**
	 * Flag every chunk for rebuild (permalink structure changed).
	 *
	 * @return void
	 */
	public function mark_all_dirty(): void {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "UPDATE {$table} SET is_dirty = 1" );
	}

	/**
	 * A bounded batch of chunks awaiting rebuild.
	 *
	 * @param int                $limit             Batch size.
	 * @param array<int, string> $excluded_subtypes Subtypes to skip (disabled families).
	 * @return array<int, array<string, mixed>> Rows.
	 */
	public function get_dirty_chunks( int $limit, array $excluded_subtypes = array() ): array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();
		$sql   = "SELECT * FROM {$table} WHERE is_dirty = 1";
		$args  = array();

		if ( array() !== $excluded_subtypes ) {
			$placeholders = implode( ',', array_fill( 0, count( $excluded_subtypes ), '%s' ) );
			$sql         .= " AND object_subtype NOT IN ({$placeholders})";
			$args         = array_values( $excluded_subtypes );
		}

		$sql   .= ' ORDER BY id ASC LIMIT %d';
		$args[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Families plus every file subtype that reads one of their settings (a
	 * split post subtype, a `taseo_sitemap_group` group), so a family's
	 * switch reaches all of its files.
	 *
	 * @param array<int, string>       $families Family keys.
	 * @param callable(string): string $map      Subtype => subtype whose settings it uses.
	 * @return array<int, string> Families and their file subtypes.
	 */
	public function with_split_subtypes( array $families, callable $map ): array {
		global $wpdb;

		if ( array() === $families ) {
			return $families;
		}

		$table = SitemapFilesTable::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT object_subtype FROM {$table}" ) as $subtype ) {
			if ( in_array( $map( (string) $subtype ), $families, true ) ) {
				$families[] = (string) $subtype;
			}
		}

		return array_values( array_unique( $families ) );
	}

	/**
	 * How many chunks still await rebuild.
	 *
	 * @param array<int, string> $excluded_subtypes Subtypes to skip (disabled families).
	 * @return int Dirty count.
	 */
	public function count_dirty( array $excluded_subtypes = array() ): int {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		if ( array() === $excluded_subtypes ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_dirty = 1" );
		}

		$placeholders = implode( ',', array_fill( 0, count( $excluded_subtypes ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE is_dirty = 1 AND object_subtype NOT IN ({$placeholders})",
				array_values( $excluded_subtypes )
			)
		);
		// phpcs:enable
	}

	/**
	 * Every registry row — the whole table is small by design (~4,000 rows
	 * at 4M objects), so reading it in full is the intended access pattern.
	 *
	 * @return array<int, array<string, mixed>> Rows.
	 */
	public function get_all_chunks(): array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY object_subtype ASC, chunk_number ASC", ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether a chunk row is live: it has members and its file has been written.
	 *
	 * The single owner of this rule. The root index lists exactly the chunks
	 * this returns true for, and orphan cleanup keeps exactly their files —
	 * two readings of the same two columns, so they must not drift apart.
	 *
	 * @since 1.1.0
	 * @param array<string, mixed>|null $chunk Registry row, or null when absent.
	 * @return bool True when the chunk is live.
	 */
	public function is_listable( ?array $chunk ): bool {
		return null !== $chunk
			&& 0 < (int) ( $chunk['link_count'] ?? 0 )
			&& ! empty( $chunk['generated_at'] );
	}

	/**
	 * Clear the dirty flag after a successful file write.
	 *
	 * @param int         $chunk_id      Chunk row ID.
	 * @param string|null $last_modified MAX(last_modified) across members, or null when empty.
	 * @return void
	 */
	public function update_after_rebuild( int $chunk_id, ?string $last_modified ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			SitemapFilesTable::get_table_name(),
			array(
				'is_dirty'      => 0,
				'generated_at'  => gmdate( 'Y-m-d H:i:s' ),
				'last_modified' => $last_modified,
			),
			array( 'id' => $chunk_id )
		);
	}

	/**
	 * Operational summary for the settings status panel.
	 *
	 * @param array<int, string> $excluded_subtypes Subtypes to skip in the
	 *                            dirty count (disabled families) — their
	 *                            chunks are suspended, permanently dirty,
	 *                            and would otherwise show as a count that
	 *                            never drains.
	 * @return array{subtypes: array<string, array{chunks: int, links: int}>, dirty: int, last_generated: ?string} Summary.
	 */
	public function get_status_summary( array $excluded_subtypes = array() ): array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// Tombstones (link_count = 0) are excluded: they are inert registry
		// rows kept only so their URL can answer 410, not files to report as
		// part of a subtype's live chunk/link counts.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			"SELECT object_subtype, COUNT(*) AS chunks, COALESCE(SUM(link_count), 0) AS links
			FROM {$table} WHERE link_count > 0 GROUP BY object_subtype ORDER BY object_subtype ASC",
			ARRAY_A
		);

		$last_generated = $wpdb->get_var( "SELECT MAX(generated_at) FROM {$table}" );
		// phpcs:enable

		$subtypes = array();

		foreach ( ( is_array( $rows ) ? $rows : array() ) as $row ) {
			$subtypes[ (string) $row['object_subtype'] ] = array(
				'chunks' => (int) $row['chunks'],
				'links'  => (int) $row['links'],
			);
		}

		return array(
			'subtypes'       => $subtypes,
			'dirty'          => $this->count_dirty( $excluded_subtypes ),
			'last_generated' => is_string( $last_generated ) && '' !== $last_generated ? $last_generated : null,
		);
	}

	/**
	 * Every chunk of one subtype.
	 *
	 * @param string $object_subtype Subtype / family key.
	 * @return array<int, array<string, mixed>> Rows.
	 */
	public function get_chunks_for_subtype( string $object_subtype ): array {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE object_subtype = %s ORDER BY chunk_number ASC", $object_subtype ),
			ARRAY_A
		);
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Hide a family's chunks from the root index and queue their rebuild.
	 *
	 * Setting generated_at = NULL reuses the backfill-window guard in
	 * SitemapServer::render_root_index(); is_dirty = 1 makes re-enabling
	 * rebuild the files on the next sweep.
	 *
	 * @param string $object_subtype Family key.
	 * @return void
	 */
	public function suspend_subtype_chunks( string $object_subtype ): void {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET generated_at = NULL, is_dirty = 1 WHERE object_subtype = %s", $object_subtype )
		);
		// phpcs:enable
	}

	/**
	 * Tombstone every registry row of one subtype (bulk family removal — the
	 * physical files are the caller's problem, via SitemapStorage).
	 *
	 * Unconditional, unlike tombstone_chunk(): a whole-family removal is not
	 * racing an individual assign() the way a single release is — pointers
	 * are cleared first by the caller (ExternalUrls::delete_family()), so
	 * link_count is force-set to 0 here rather than merely checked.
	 *
	 * @param string $object_subtype Family key.
	 * @return void
	 */
	public function tombstone_subtype_chunks( string $object_subtype ): void {
		global $wpdb;

		$table = SitemapFilesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET link_count = 0, generated_at = NULL, is_dirty = 0 WHERE object_subtype = %s", $object_subtype )
		);
		// phpcs:enable
	}
}
