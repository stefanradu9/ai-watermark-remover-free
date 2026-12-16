<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Bounded retention and read helpers for the repository.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait RepositoryRetentionSupport {

	/**
	 * Preserve any file mentioned by an operation, regardless of its status.
	 *
	 * Match the generated basename, not its escaped JSON path, so migrations
	 * and different JSON slash encodings cannot hide an existing reference.
	 *
	 * @param string $name Generated backup basename.
	 * @return bool|\WP_Error
	 */
	public function backup_is_referenced( $name ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare(
			"SELECT id FROM {$table} WHERE backup_manifest LIKE %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin table; basename is parameterized.
			'%' . $wpdb->esc_like( $name ) . '%'
		);
		$row   = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fresh reference check before deletion, prepared above.
		if ( ! empty( $wpdb->last_error ) || false === $row ) {
			return new \WP_Error( 'aiwmr_backup_reference_failed', __( 'Backup ownership could not be verified; the file was preserved.', 'wta-ai-watermark-remover' ) );
		}
		return null !== $row;
	}

	/**
	 * Remove expired completed operations and return manifests.
	 *
	 * @param int $limit Maximum rows.
	 * @return array
	 */
	public function expired_operations( $limit = 25 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$limit = max( 1, min( 100, absint( $limit ) ) );
		$sql   = $wpdb->prepare(
			"SELECT id, object_type, object_id, mode, status, before_hash, after_hash, revision_id, backup_manifest, actor_id, expires_at, error_code, created_at, updated_at FROM {$table} WHERE expires_at < %s AND status IN ('success','rolled_back','failed') ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and status values are fixed.
			current_time( 'mysql', true ),
			$limit
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Retention sweep reads fresh state only.
		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/**
	 * Whether at least one expired completed operation still needs deletion.
	 *
	 * @return bool
	 */
	public function has_expired_operations() {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare(
			"SELECT 1 FROM {$table} WHERE expires_at < %s AND status IN ('success','rolled_back','failed') LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and status values are fixed.
			current_time( 'mysql', true )
		);

		return null !== $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/**
	 * Whether at least one abandoned started operation needs reconciliation.
	 *
	 * @return bool
	 */
	public function has_abandoned_operations() {
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwmr_operations';
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 2 * 60 * 60 ) );
		$sql    = $wpdb->prepare(
			"SELECT 1 FROM {$table} WHERE status = 'started' AND updated_at < %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and status is fixed.
			$cutoff
		);

		return null !== $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/**
	 * Whether at least one completed run is old enough for history pruning.
	 *
	 * @param int $days Retention period in days.
	 * @return bool
	 */
	public function has_prunable_runs( $days = 90 ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwmr_runs';
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, absint( $days ) ) * DAY_IN_SECONDS ) );
		$sql    = $wpdb->prepare(
			"SELECT 1 FROM {$table} WHERE status IN ( 'complete', 'failed', 'queued', 'running' ) AND updated_at < %s AND ( locked_until IS NULL OR locked_until < %s ) LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and statuses are fixed.
			$cutoff,
			current_time( 'mysql', true )
		);

		return null !== $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/**
	 * Whether at least one manual result is old enough for pruning.
	 *
	 * @param int $days Retention period in days.
	 * @return bool
	 */
	public function has_prunable_manual_results( $days = 90 ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwmr_results';
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, absint( $days ) ) * DAY_IN_SECONDS ) );
		$sql    = $wpdb->prepare(
			"SELECT 1 FROM {$table} WHERE run_id = 0 AND created_at < %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the trusted WordPress prefix; values are parameterized.
			$cutoff
		);

		return null !== $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/**
	 * Fetch operations left in started state beyond the reconciliation window.
	 *
	 * @param int $limit Maximum rows.
	 * @param int $age_seconds Minimum age in seconds.
	 * @return array
	 */
	public function abandoned_operations( $limit = 25, $age_seconds = 2 * 60 * 60 ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwmr_operations';
		$limit  = max( 1, min( 100, absint( $limit ) ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 60 * 60, absint( $age_seconds ) ) );
		$sql    = $wpdb->prepare(
			"SELECT id, object_type, object_id, mode, status, before_hash, after_hash, revision_id, backup_manifest, actor_id, expires_at, error_code, created_at, updated_at FROM {$table} WHERE status = 'started' AND updated_at < %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and status is fixed.
			$cutoff,
			$limit
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Reconciliation reads fresh operation state.
		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/** Fetch newest persisted scan result for an object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id Object ID.
	 * @return array|null|WP_Error
	 */
	public function latest_result( $object_type, $object_id ) {
		global $wpdb;
		$type = sanitize_key( $object_type );
		$id   = absint( $object_id );
		if ( ! $type || ! $id ) {
			return new \WP_Error( 'aiwmr_invalid_object', __( 'The requested object is invalid.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		$table = $wpdb->prefix . 'aiwmr_results';
		$sql   = $wpdb->prepare( "SELECT id, run_id, object_type, object_id, content_hash, status, findings, created_at FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT 1", $type, $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted WordPress prefix.
		$row   = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared above and reads plugin-owned state.
		if ( false === $row || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
			return new \WP_Error( 'aiwmr_result_query_failed', __( 'The persisted scan result could not be read.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return $row ? $row : null;
	}
	/** Fetch recent operations without returning rollback payloads.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id Object ID.
	 * @param int    $limit Maximum rows.
	 * @return array|WP_Error
	 */
	public function operations_for_object( $object_type, $object_id, $limit = 10 ) {
		global $wpdb;
		$type  = sanitize_key( $object_type );
		$id    = absint( $object_id );
		$limit = max( 1, min( 50, absint( $limit ) ) );
		if ( ! $type || ! $id ) {
			return new \WP_Error( 'aiwmr_invalid_object', __( 'The requested object is invalid.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare( "SELECT id, object_type, object_id, mode, status, before_hash, after_hash, revision_id, actor_id, error_code, expires_at, created_at, updated_at FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT %d", $type, $id, $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted WordPress prefix.
		$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared above and reads plugin-owned state.
		if ( false === $rows || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
			return new \WP_Error( 'aiwmr_operation_query_failed', __( 'The persisted operations could not be read.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return array_values( (array) $rows );
	}
	/** Fetch the newest operations that can still be rolled back, without rollback payloads.
	 *
	 * @param int $limit Maximum rows.
	 * @return array|WP_Error
	 */
	public function recent_operations( $limit = 50 ) {
		global $wpdb;
		$limit = max( 1, min( 100, absint( $limit ) ) );
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare( "SELECT id, object_type, object_id, mode, status, actor_id, created_at, expires_at FROM {$table} WHERE status = 'success' AND expires_at > %s ORDER BY id DESC LIMIT %d", current_time( 'mysql', true ), $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted WordPress prefix and the status value is fixed.
		$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared above and reads plugin-owned state.
		if ( false === $rows || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
			return new \WP_Error( 'aiwmr_operation_query_failed', __( 'The persisted operations could not be read.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return array_values( (array) $rows );
	}
	/** Fetch the objects of one run that hold something a clean can remove.
	 *
	 * @param int $run_id Run ID.
	 * @param int $limit  Maximum rows.
	 * @return array|WP_Error
	 */
	public function run_findings( $run_id, $limit = 200 ) {
		global $wpdb;
		$limit = max( 1, min( 500, absint( $limit ) ) );
		$table = $wpdb->prefix . 'aiwmr_results';
		$like  = static function ( $confidence ) use ( $wpdb ) {
			return '%' . $wpdb->esc_like( '"confidence":"' . $confidence . '"' ) . '%';
		};
		// Ambiguous characters (emoji, some languages) and unreadable files give a clean nothing to remove, so they are not listed.
		$sql  = $wpdb->prepare( "SELECT object_type, object_id, status, created_at FROM {$table} WHERE run_id = %d AND status <> 'clean' AND (findings LIKE %s OR findings LIKE %s) ORDER BY id ASC LIMIT %d", absint( $run_id ), $like( 'confirmed' ), $like( 'probable' ), $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted WordPress prefix and the status value is fixed.
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared above and reads plugin-owned state.
		if ( false === $rows || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
			return new \WP_Error( 'aiwmr_result_query_failed', __( 'The batch results could not be read.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return array_values( (array) $rows );
	}
	/** Fetch recent runs owned by an actor.
	 *
	 * @param int $actor_id User ID.
	 * @param int $limit Maximum rows.
	 * @return array|WP_Error
	 */
	public function recent_runs_for_actor( $actor_id, $limit = 10 ) {
		global $wpdb;
		$actor = absint( $actor_id );
		$limit = max( 1, min( 50, absint( $limit ) ) );
		if ( ! $actor ) {
			return new \WP_Error( 'aiwmr_invalid_actor', __( 'The requested actor is invalid.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		$table = $wpdb->prefix . 'aiwmr_runs';
		$sql   = $wpdb->prepare( "SELECT id, kind, cursor_id, status, processed, findings, errors, created_by, locked_until, created_at, updated_at FROM {$table} WHERE created_by = %d AND kind IN ('posts','images') ORDER BY id DESC LIMIT %d", $actor, $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted WordPress prefix and Free kinds are fixed.
		$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared above and reads plugin-owned state.
		if ( false === $rows || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
			return new \WP_Error( 'aiwmr_run_query_failed', __( 'The persisted batch runs could not be read.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return array_values( (array) $rows );
	}
	/** Delete one run's stored reports before deleting the run itself.
	 *
	 * @param int $run_id     Run ID.
	 * @param int $max_chunks Maximum 500-row delete chunks for this pass.
	 * @return bool
	 */
	public function delete_results_for_run( $run_id, $max_chunks = 20 ) {
		global $wpdb;
		$table      = $wpdb->prefix . 'aiwmr_results';
		$run_id     = absint( $run_id );
		$max_chunks = max( 1, min( 100, absint( $max_chunks ) ) );
		for ( $chunk = 0; $chunk < $max_chunks; ++$chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned history is pruned in bounded chunks after the retention policy selects the run; the table name uses the trusted WordPress prefix.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE run_id = %d LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted WordPress prefix; the run ID is parameterized.
					$run_id
				)
			);
			if ( false === $deleted || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
				return false;
			}
			if ( 0 === absint( $deleted ) ) {
				return true;
			}
		}

		// Leave the run row in place when more result chunks remain. A later
		// bounded retention pass resumes it instead of monopolizing cron.
		return false;
	}
	/** Prune old manual reports that do not belong to a batch run.
	 *
	 * @param int $days  Retention period in days.
	 * @param int $limit Maximum rows to examine.
	 * @return int|WP_Error
	 */
	public function prune_manual_results( $days = 90, $limit = 100 ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwmr_results';
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, absint( $days ) ) * DAY_IN_SECONDS ) );
		$limit  = max( 1, min( 100, absint( $limit ) ) );
		$sql    = $wpdb->prepare(
			"SELECT id FROM {$table} WHERE run_id = 0 AND created_at < %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the trusted WordPress prefix; values are parameterized.
			$cutoff,
			$limit
		);
		$ids    = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared above and reads plugin-owned history fresh.
		if ( false === $ids || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ) {
			return new \WP_Error( 'aiwmr_manual_result_query_failed', __( 'Manual result retention could not read the stored reports.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		$count = 0;
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Delete only the bounded manual-result IDs selected by the prepared query above.
			if ( false !== $wpdb->delete(
				$table,
				array(
					'id'     => $id,
					'run_id' => 0,
				),
				array( '%d', '%d' )
			) ) {
				++$count;
			}
		}

		return $count;
	}
	/** Remove bounded batches of completed run history older than the policy window.
	 *
	 * @param int $days Retention period for scan history.
	 * @param int $limit Maximum runs.
	 * @return int
	 */
	public function prune_completed_runs( $days = 90, $limit = 100 ) {
		global $wpdb;
		// Runs stuck in queued/running past the window (abandoned workers) are prunable once their lease has expired.
		$table      = $wpdb->prefix . 'aiwmr_runs';
		$limit      = max( 1, min( 100, absint( $limit ) ) );
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, absint( $days ) ) * DAY_IN_SECONDS ) );
		$cursor     = absint( get_option( 'aiwmr_retention_run_cursor', 0 ) );
		$sql        = $wpdb->prepare(
			"SELECT id, kind, status FROM {$table} WHERE status IN ( 'complete', 'failed', 'queued', 'running' ) AND updated_at < %s AND id > %d AND ( locked_until IS NULL OR locked_until < %s ) ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name, values are parameterized.
			$cutoff,
			$cursor,
			current_time( 'mysql', true ),
			$limit
		);
		$legacy_ids = array();
		if ( ! method_exists( $wpdb, 'get_results' ) && method_exists( $wpdb, 'get_col' ) ) {
			$legacy_ids = (array) $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; history is intentionally read fresh.
		}
		$run_rows = method_exists( $wpdb, 'get_results' )
			? $wpdb->get_results( $sql, ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; history is intentionally read fresh.
			: array_map(
				static function ( $id ) {
					return array(
						'id'     => absint( $id ),
						'status' => 'complete',
					);
				},
				$legacy_ids
			);
		if ( ! is_array( $run_rows ) || ! empty( $wpdb->last_error ) ) {
			return 0;
		}
		if ( empty( $run_rows ) ) {
			update_option( 'aiwmr_retention_run_cursor', 0, false );
			return 0;
		}
		$count = 0;
		foreach ( (array) $run_rows as $run_row ) {
			$run_id = is_array( $run_row ) ? absint( $run_row['id'] ?? 0 ) : absint( $run_row );
			$status = is_array( $run_row ) ? sanitize_key( $run_row['status'] ?? '' ) : 'complete';
			if ( ! $run_id || ! in_array( $status, array( 'complete', 'failed', 'queued', 'running' ), true ) ) {
				continue;
			}
			$kind = sanitize_key( $run_row['kind'] ?? '' );
			// Extensions own their children. An absent owner must never imply
			// that its data has been cleaned; preserve unknown run kinds.
			$ready = in_array( $kind, array( 'posts', 'images' ), true );
			$ready = apply_filters( 'aiwmr_prune_run_children_' . $kind, $ready, $run_row );
			if ( true !== $ready ) {
				// A deliberate policy skip is not a failure: move the sweep past it.
				update_option( 'aiwmr_retention_run_cursor', $run_id, false );
				continue;
			}
			// Only a completed delete moves the cursor. On a failure or a partial
			// chunked delete, stop here so the next bounded pass resumes this run.
			if ( ! $this->delete_results_for_run( $run_id ) ) {
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Delete only the run selected by the prepared query above.
			if ( false === $wpdb->delete(
				$table,
				array(
					'id'     => absint( $run_id ),
					'status' => $status,
				),
				array( '%d', '%s' )
			) ) {
				break;
			}
			update_option( 'aiwmr_retention_run_cursor', $run_id, false );
			++$count;
		}
		return $count;
	}
	/**
	 * Delete a bounded batch of expired object-lock options.
	 *
	 * Lock values are "expires|token"; only rows whose expiry has passed are removed.
	 *
	 * @param int $limit Maximum rows per pass.
	 * @return int Rows deleted.
	 */
	public function prune_expired_locks( $limit = 100 ) {
		global $wpdb;
		$limit   = max( 1, min( 500, absint( $limit ) ) );
		$pattern = $wpdb->esc_like( 'aiwmr_clean_lock_' ) . '%';
		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Expired-lock sweep reads and deletes fresh option rows.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( SUBSTRING_INDEX( option_value, '|', 1 ) AS UNSIGNED ) < %d LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core options table; all values are parameterized.
				$pattern,
				time(),
				$limit
			)
		);
		return false === $deleted ? 0 : absint( $deleted );
	}

	/** Delete an operation after its backups are gone.
	 *
	 * @param int $operation_id Operation ID.
	 * @return bool
	 */
	public function delete_operation( $operation_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table, intentionally uncached deletes.
		return false !== $wpdb->delete( $wpdb->prefix . 'aiwmr_operations', array( 'id' => absint( $operation_id ) ), array( '%d' ) );
	}
}
