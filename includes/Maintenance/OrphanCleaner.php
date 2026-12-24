<?php
/**
 * Orphan Cleaner
 *
 * @package TheAnotherSEO
 * @since 1.1.0
 */

declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Maintenance;

use RuntimeException;
use TheAnother\Plugin\SEO\Database\IndexablesTable;
use TheAnother\Plugin\SEO\Indexable\IndexableRepository;
use TheAnother\Plugin\SEO\Indexable\PostSubtypes;
use TheAnother\Plugin\SEO\Settings\Settings;
use TheAnother\Plugin\SEO\Sitemap\SitemapFamilies;
use TheAnother\Plugin\SEO\Sitemap\SitemapFileRepository;
use TheAnother\Plugin\SEO\Sitemap\SitemapStorage;

/**
 * Class OrphanCleaner
 *
 * Finds indexable rows and sitemap files that no longer correspond to
 * anything and removes them. Finding is the only new logic here: every
 * removal goes through the same path the runtime uses, because the
 * "delete one row at a time so the chunk slot is released" invariant is
 * the one whose violation leaves permanently over-counted chunks.
 *
 * Scans are batched by ascending ID cursor, never OFFSET — these tables
 * are written to while the scan runs.
 *
 * @since 1.1.0
 */
class OrphanCleaner {

	/**
	 * Rows examined per batch.
	 *
	 * @var int
	 */
	public const BATCH_SIZE = 500;

	/**
	 * Rows examined between two progress reports.
	 *
	 * @var int
	 */
	public const PROGRESS_EVERY = 100000;

	/**
	 * Category keys accepted by clean()'s $only argument.
	 *
	 * @var string
	 */
	public const ONLY_ROWS       = 'rows';
	public const ONLY_DUPLICATES = 'duplicates';
	public const ONLY_FILES      = 'files';

	/**
	 * A file younger than this is never removed.
	 *
	 * SitemapFileWriter writes a chunk's file before stamping generated_at on
	 * its row, so a chunk mid-rebuild briefly looks exactly like a suspended
	 * family's leftover. Deleting one then would strand the URL at 404 with a
	 * row that reads clean, so nothing would ever rebuild it. Skipping anything
	 * recently written costs one extra sweep and removes the whole class of race.
	 *
	 * @var int
	 */
	public const MIN_FILE_AGE = 900;

	/**
	 * Constructor.
	 *
	 * @param IndexableRepository   $repository Indexable repository.
	 * @param PostSubtypes          $subtypes   Post subtype registry.
	 * @param SitemapFamilies       $families   Family registry.
	 * @param SitemapFileRepository $files      Chunk registry repository.
	 * @param SitemapStorage        $storage    Storage seam.
	 * @param Settings              $settings   Settings.
	 */
	public function __construct(
		private readonly IndexableRepository $repository,
		private readonly PostSubtypes $subtypes,
		private readonly SitemapFamilies $families,
		private readonly SitemapFileRepository $files,
		private readonly SitemapStorage $storage,
		private readonly Settings $settings
	) {
	}

	/**
	 * Remove orphans, or report what would be removed.
	 *
	 * @param bool          $dry_run  Count without deleting.
	 * @param string|null   $only     One category key, or null for all.
	 * @param callable|null $progress Called as ( int $examined, int $orphans ) during the row scan.
	 * @return array{rows: int, duplicates: int, files: int, skipped: array<int, string>} Counts.
	 * @throws RuntimeException When a provider owning existing rows looks inactive, or a scan query fails.
	 */
	public function clean( bool $dry_run = false, ?string $only = null, ?callable $progress = null ): array {
		/** This action is documented in includes/Indexable/IndexableBackfill.php */
		do_action( 'taseo_maintenance_started' );

		try {
			return $this->run( $dry_run, $only, $progress );
		} finally {
			/** This action is documented in includes/Indexable/IndexableBackfill.php */
			do_action( 'taseo_maintenance_finished' );
		}
	}

	/**
	 * The cleaning itself.
	 *
	 * @param bool          $dry_run  Count without deleting.
	 * @param string|null   $only     One category key, or null for all.
	 * @param callable|null $progress Row scan progress callback.
	 * @return array{rows: int, duplicates: int, files: int, skipped: array<int, string>} Counts.
	 * @throws RuntimeException When a provider owning existing rows looks inactive, or a scan query fails.
	 */
	private function run( bool $dry_run, ?string $only, ?callable $progress ): array {
		$result = array(
			'rows'       => 0,
			'duplicates' => 0,
			'files'      => 0,
			'skipped'    => array(),
		);

		if ( null === $only || self::ONLY_ROWS === $only ) {
			$this->assert_families_available();
			$this->assert_subtypes_available();

			$result['rows'] = $this->clean_rows( $dry_run, $progress );
		}

		if ( null === $only || self::ONLY_DUPLICATES === $only ) {
			$result['duplicates'] = $this->clean_duplicates( $dry_run );
		}

		if ( null === $only || self::ONLY_FILES === $only ) {
			$result['files'] = $this->clean_files( $dry_run, $result['skipped'] );
		}

		return $result;
	}

	/**
	 * Refuse to run while a provider that owns pushed rows looks inactive.
	 *
	 * An empty family registry means nothing registered a family on this
	 * request. On a site holding pushed URLs that almost always means a
	 * provider plugin is deactivated, not that thousands of rows became
	 * garbage — and those rows can only be rebuilt by that provider's own
	 * backfill, which may only be reachable through its activation hook.
	 *
	 * Deliberately narrow: a registry holding *some* families still drops
	 * rows for the families missing from it, which is the case the category
	 * exists to handle.
	 *
	 * @return void
	 * @throws RuntimeException When the registry is empty and pushed rows exist.
	 */
	private function assert_families_available(): void {
		if ( array() !== $this->families->all() ) {
			return;
		}

		global $wpdb;

		$table = IndexablesTable::get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pushed = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$table} WHERE object_type = 'custom_page' AND object_id > 0"
		);
		// phpcs:enable

		// A failed count reads as "no rows at risk" and would open the guard.
		$this->assert_query_succeeded();

		if ( 0 === $pushed ) {
			return;
		}

		throw new RuntimeException(
			esc_html(
				sprintf(
					'No sitemap families are registered, but %d pushed URL rows exist. A provider plugin is probably inactive; refusing to delete rows only that plugin can rebuild.',
					$pushed
				)
			)
		);
	}

	/**
	 * Refuse to run while the plugin declaring post subtypes looks inactive.
	 *
	 * The same failure as assert_families_available(), one table over, and
	 * easier to hit: PostSubtypes::all() drops any bucket whose owning post
	 * type is not registered on this request, so deactivating the declaring
	 * plugin (or WooCommerce underneath it) empties the registry. Then
	 * post_type_for( 'aucteeno_item' ) returns 'aucteeno_item' unchanged,
	 * which is not an enabled post type, and every one of those rows reads
	 * as an orphan — deleted in one pass, releasing every chunk slot on the
	 * way, with only that plugin's own backfill able to rebuild them.
	 *
	 * The count is deliberately narrow: a subtype that is a registered post
	 * type or taxonomy is explainable without a missing declaration, so only
	 * rows carrying neither are evidence of one.
	 *
	 * @return void
	 * @throws RuntimeException When the registry is empty and undeclarable subtype rows exist.
	 */
	private function assert_subtypes_available(): void {
		if ( array() !== $this->subtypes->all() ) {
			return;
		}

		$known = array_values(
			array_unique(
				array_merge(
					array_keys( get_post_types() ),
					array_keys( get_taxonomies() )
				)
			)
		);

		if ( array() === $known ) {
			return;
		}

		global $wpdb;

		$table        = IndexablesTable::get_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $known ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$undeclared = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE object_type = 'post' AND object_subtype NOT IN ({$placeholders})",
				$known
			)
		);
		// phpcs:enable

		// A failed count reads as "no rows at risk" and would open the guard.
		$this->assert_query_succeeded();

		if ( 0 === $undeclared ) {
			return;
		}

		throw new RuntimeException(
			esc_html(
				sprintf(
					'No post subtypes are registered, but %d indexable rows carry a subtype that is neither a registered post type nor a taxonomy. A provider plugin is probably inactive; refusing to delete rows only that plugin can rebuild.',
					$undeclared
				)
			)
		);
	}

	/**
	 * Delete rows whose object no longer exists or no longer belongs.
	 *
	 * Existence is checked once per batch, not once per row: get_post() per
	 * row is one query and one object per row, which does not finish on a
	 * table with millions of them.
	 *
	 * @param bool          $dry_run  Count without deleting.
	 * @param callable|null $progress Progress callback.
	 * @return int Rows removed.
	 * @throws RuntimeException When a scan query fails.
	 */
	private function clean_rows( bool $dry_run, ?callable $progress ): int {
		global $wpdb;

		$table      = IndexablesTable::get_table_name();
		$post_types = $this->settings->get_enabled_post_types();
		$taxonomies = $this->settings->get_enabled_taxonomies();
		$last_id    = 0;
		$removed    = 0;
		$examined   = 0;
		$reported   = 0;
		$batch_size = 0;

		// Subtype => owning post type. post_type_for() walks all(), which
		// re-runs the taseo_post_subtypes filter and both registry reads on
		// every call; the answer cannot change mid-scan, so it is resolved
		// once per distinct subtype rather than once per row.
		$owning_post_type = array();

		$suspended = $this->suspend_cache_addition_if_unflushable();

		try {
			do {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, object_type, object_subtype, object_id FROM {$table}
						WHERE id > %d
						ORDER BY id ASC
						LIMIT %d",
						$last_id,
						self::BATCH_SIZE
					),
					ARRAY_A
				);
				// phpcs:enable

				$this->assert_query_succeeded();

				$rows       = is_array( $rows ) ? $rows : array();
				$batch_size = count( $rows );

				// Read after the rows: a row's object exists before its row does.
				$posts = $this->existing_posts( $rows );
				$terms = $this->existing_terms( $rows );

				foreach ( $rows as $row ) {
					$last_id = (int) $row['id'];

					if ( ! $this->is_orphan_row( $row, $post_types, $taxonomies, $owning_post_type, $posts, $terms ) ) {
						continue;
					}

					++$removed;

					if ( ! $dry_run ) {
						// Through the repository, never a bulk DELETE: the
						// taseo_indexable_deleting listener releases the chunk
						// slot while the row's pointer is still readable.
						$this->repository->delete(
							(string) $row['object_type'],
							(string) $row['object_subtype'],
							(int) $row['object_id']
						);
					}
				}

				$examined += $batch_size;
				$this->release_memory();

				if ( null !== $progress && $examined - $reported >= self::PROGRESS_EVERY ) {
					$reported = $examined;
					$progress( $examined, $removed );
				}
			} while ( self::BATCH_SIZE === $batch_size );
		} finally {
			// finally, not a trailing call: an exception mid-scan would
			// otherwise leave cache addition suspended for the rest of the
			// process, silently disabling caching for every later command.
			if ( $suspended ) {
				wp_suspend_cache_addition( false );
			}
		}

		return $removed;
	}

	/**
	 * Which of a batch's posts exist.
	 *
	 * @param array<int, array<string, mixed>> $rows Batch of indexable rows.
	 * @return array<int, true> Keyed by post ID.
	 * @throws RuntimeException When the query fails.
	 */
	private function existing_posts( array $rows ): array {
		global $wpdb;

		$ids = $this->object_ids( $rows, 'post' );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$found = $wpdb->get_col(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$placeholders})", $ids )
		);
		// phpcs:enable

		$this->assert_query_succeeded();

		return array_fill_keys( array_map( 'intval', (array) $found ), true );
	}

	/**
	 * Which of a batch's terms exist, per taxonomy.
	 *
	 * @param array<int, array<string, mixed>> $rows Batch of indexable rows.
	 * @return array<string, true> Keyed by "taxonomy:term_id".
	 * @throws RuntimeException When the query fails.
	 */
	private function existing_terms( array $rows ): array {
		global $wpdb;

		$ids = $this->object_ids( $rows, 'term' );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id, tt.taxonomy FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tt.term_id IN ({$placeholders})",
				$ids
			),
			ARRAY_A
		);
		// phpcs:enable

		$this->assert_query_succeeded();

		$terms = array();

		foreach ( (array) $found as $term ) {
			$terms[ $term['taxonomy'] . ':' . (int) $term['term_id'] ] = true;
		}

		return $terms;
	}

	/**
	 * Distinct object IDs of one type within a batch.
	 *
	 * @param array<int, array<string, mixed>> $rows Batch of indexable rows.
	 * @param string                           $type Object type.
	 * @return array<int, int> IDs.
	 */
	private function object_ids( array $rows, string $type ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( $type === $row['object_type'] ) {
				$ids[ (int) $row['object_id'] ] = (int) $row['object_id'];
			}
		}

		return array_values( $ids );
	}

	/**
	 * Stop when the last query failed.
	 *
	 * A failed existence lookup returns nothing, which reads exactly like
	 * "none of these objects exist" and would delete the whole batch.
	 *
	 * @return void
	 * @throws RuntimeException When wpdb recorded an error.
	 */
	private function assert_query_succeeded(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( esc_html( 'Cleanup stopped, a database query failed: ' . $wpdb->last_error ) );
		}
	}

	/**
	 * Drop what a long CLI scan accumulates between batches.
	 *
	 * @return void
	 */
	private function release_memory(): void {
		global $wpdb;

		// Filled on every query when SAVEQUERIES is on.
		$wpdb->queries = array();

		if ( $this->can_flush_runtime_cache() ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Whether the object cache can drop its in-process copy.
	 *
	 * @return bool True when it can.
	 */
	private function can_flush_runtime_cache(): bool {
		return function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' );
	}

	/**
	 * Stop a scan from growing a cache that cannot be flushed between batches.
	 *
	 * Where it can be flushed, adding stays on: a suspended cache cannot take
	 * the autoloaded options back after a flush, and every get_option() for
	 * the rest of the scan would query them again.
	 *
	 * @return bool True when addition was suspended and must be resumed.
	 */
	private function suspend_cache_addition_if_unflushable(): bool {
		if ( $this->can_flush_runtime_cache() ) {
			return false;
		}

		wp_suspend_cache_addition( true );

		return true;
	}

	/**
	 * Whether one row's object is gone or out of scope.
	 *
	 * @param array<string, mixed>  $row              Row (object_type, object_subtype, object_id).
	 * @param array<int, string>    $post_types       Enabled post types.
	 * @param array<int, string>    $taxonomies       Enabled taxonomies.
	 * @param array<string, string> $owning_post_type Subtype => post type, memoised across the scan.
	 * @param array<int, true>      $posts            Existing post IDs in this batch.
	 * @param array<string, true>   $terms            Existing "taxonomy:term_id" keys in this batch.
	 * @return bool True when the row should go.
	 */
	private function is_orphan_row( array $row, array $post_types, array $taxonomies, array &$owning_post_type, array $posts, array $terms ): bool {
		$type    = (string) $row['object_type'];
		$subtype = (string) $row['object_subtype'];
		$id      = (int) $row['object_id'];

		if ( 'post' === $type ) {
			// The subtype is not the post type: a row can read
			// 'aucteeno_item' while its post is a 'product'. Testing the
			// subtype directly against the enabled types would delete every
			// subtype row on the site. post_type_for() returns its argument
			// unchanged for an undeclared key, which is right for the
			// unsplit case.
			if ( ! isset( $owning_post_type[ $subtype ] ) ) {
				$owning_post_type[ $subtype ] = $this->subtypes->post_type_for( $subtype );
			}

			if ( ! in_array( $owning_post_type[ $subtype ], $post_types, true ) ) {
				return true;
			}

			return ! isset( $posts[ $id ] );
		}

		if ( 'term' === $type ) {
			// An enabled taxonomy whose plugin is gone is out of scope too, even
			// though its terms are still in the database.
			if ( ! in_array( $subtype, $taxonomies, true ) || ! taxonomy_exists( $subtype ) ) {
				return true;
			}

			return ! isset( $terms[ $subtype . ':' . $id ] );
		}

		if ( 'custom_page' === $type && $id > 0 ) {
			return ! $this->families->has( $subtype );
		}

		// object_id 0 rows are the single per-subtype template rows the
		// meta-override path reads, and system_page rows are excluded from
		// sitemap membership entirely. Neither is an orphan.
		return false;
	}

	/**
	 * Collapse objects holding rows under more than one subtype.
	 *
	 * Posts only. A term cannot change taxonomy, and custom_page IDs collide
	 * across families by design — vendor_store:42 and vendor_items:42 are one
	 * vendor's two URLs, so grouping by object_id there would delete one of
	 * every pair. IndexableRepository::purge_stale_subtypes() documents the
	 * same scoping.
	 *
	 * A post that no longer exists is skipped: clean_rows() owns that case,
	 * which is why the categories run in that order.
	 *
	 * Counted per object collapsed, not per row deleted, so the number
	 * matches the number of URLs that stopped being published twice.
	 *
	 * @param bool $dry_run Count without purging.
	 * @return int Objects collapsed.
	 */
	private function clean_duplicates( bool $dry_run ): int {
		global $wpdb;

		$table      = IndexablesTable::get_table_name();
		$last_id    = 0;
		$collapsed  = 0;
		$batch_size = 0;

		$suspended = $this->suspend_cache_addition_if_unflushable();

		try {
			do {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT object_id FROM {$table}
						WHERE object_type = 'post' AND object_id > %d
						GROUP BY object_id
						HAVING COUNT(DISTINCT object_subtype) > 1
						ORDER BY object_id ASC
						LIMIT %d",
						$last_id,
						self::BATCH_SIZE
					)
				);
				// phpcs:enable

				$this->assert_query_succeeded();

				$ids        = is_array( $ids ) ? $ids : array();
				$batch_size = count( $ids );

				foreach ( $ids as $object_id ) {
					$object_id = (int) $object_id;
					$last_id   = $object_id;
					$post      = get_post( $object_id );

					if ( ! $post ) {
						continue;
					}

					++$collapsed;

					if ( ! $dry_run ) {
						$this->repository->purge_stale_subtypes( 'post', $this->subtypes->resolve( $post ), $object_id );
					}
				}

				$this->release_memory();
			} while ( self::BATCH_SIZE === $batch_size );
		} finally {
			if ( $suspended ) {
				wp_suspend_cache_addition( false );
			}
		}

		return $collapsed;
	}

	/**
	 * Delete XML files with no live chunk behind them.
	 *
	 * Three cases, all of which serve a stale 200 to crawlers: no registry
	 * row at all; a tombstoned row (link_count 0) whose unlink failed, e.g.
	 * storage was unwritable at the time; and a suspended family's leftover,
	 * where suspend_subtype_chunks() nulled generated_at to hide the chunk
	 * from the root index and expected the file gone.
	 *
	 * Names that do not parse are left alone. The directory belongs to this
	 * plugin, but deleting a file it did not write is not this command's
	 * business. Files written within MIN_FILE_AGE are left alone too — see
	 * that constant for the rebuild race they would otherwise lose.
	 *
	 * @param bool               $dry_run Count without deleting.
	 * @param array<int, string> $skipped Skip reasons, appended to by reference.
	 * @return int Files removed.
	 */
	private function clean_files( bool $dry_run, array &$skipped ): int {
		$names = $this->storage->list_files();

		if ( array() === $names ) {
			if ( $this->storage->is_stream_wrapped() ) {
				// An object store that cannot be listed is indistinguishable
				// from an empty directory, so say so rather than reporting a
				// clean scan that never happened.
				$skipped[] = 'Filesystem scan skipped: uploads are stream-wrapped and the sitemap directory returned no listing.';
			}

			return 0;
		}

		$removed = 0;

		foreach ( $names as $name ) {
			$chunk = $this->storage->parse_file_name( $name );

			if ( null === $chunk ) {
				continue;
			}

			$row = $this->files->get_by_subtype_and_number( $chunk['object_subtype'], $chunk['chunk_number'] );

			// A file under a family's old name (its slug changed since it was
			// written) is stale even when its chunk is listed: the chunk now
			// lives under the new name.
			$current_name = $this->storage->get_file_name( $chunk ) === $name;

			if ( $current_name && $this->files->is_listable( $row ) ) {
				// The repository owns this rule because the root index reads
				// the same two columns to decide what to list; a file behind
				// a listed chunk must never be removed, so both sides have to
				// ask the same question.
				continue;
			}

			$modified = $this->storage->modified_time_by_name( $name );

			if ( null === $modified || ( time() - $modified ) < self::MIN_FILE_AGE ) {
				// Too fresh to distinguish from a rebuild in flight, or an
				// mtime we could not read at all. Either way the next sweep
				// gets another chance; deleting on a guess does not.
				continue;
			}

			++$removed;

			if ( ! $dry_run ) {
				$this->storage->delete_by_name( $name );
			}
		}

		return $removed;
	}
}
