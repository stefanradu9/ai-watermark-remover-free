<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Prepared persistence for scan runs, findings, and operations.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-aiwmr-repository-schema.php';
require_once __DIR__ . '/class-aiwmr-run-lease.php';
require_once __DIR__ . '/class-aiwmr-repository-retention.php';

/**
 * Persistence for scan runs, findings, and operations.
 */
final class Repository {
	use RunLeaseSupport;
	use RepositoryRetentionSupport;

	/**
	 * Install the plugin-owned tables.
	 *
	 * @return void
	 */
	public static function install() {
		RepositorySchema::install();
	}

	/**
	 * Create a batch run.
	 *
	 * @param string $kind Run kind.
	 * @param int    $actor_id User ID.
	 * @return int|WP_Error
	 */
	public function create_run( $kind, $actor_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_runs';
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table, intentionally uncached inserts.
		$inserted = $wpdb->insert(
			$table,
			array(
				'kind'       => sanitize_key( $kind ),
				'created_by' => absint( $actor_id ),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s' )
		);
		$run_id   = absint( $wpdb->insert_id );
		if ( false === $inserted || 0 === $run_id ) {
			return new \WP_Error( 'aiwmr_run_create_failed', __( 'The batch run could not be recorded.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return $run_id;
	}
	/**
	 * Claim a runnable run so concurrent workers cannot double-process.
	 *
	 * @param int      $run_id   Run ID.
	 * @param int|null $actor_id Optional owner. Zero/null is reserved for trusted internal callers.
	 * @return bool
	 */
	public function claim_run( $run_id, $actor_id = null ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'aiwmr_runs';
		$actor  = null === $actor_id ? 0 : absint( $actor_id );
		$expiry = gmdate( 'Y-m-d H:i:s', time() + 5 * MINUTE_IN_SECONDS );
		$now    = current_time( 'mysql', true );
		if ( 0 < $actor ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned queue state is intentionally read fresh.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET locked_until = %s, status = 'running' WHERE id = %d AND status IN ('queued','running') AND ( locked_until IS NULL OR locked_until < %s ) AND created_by = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the validated WordPress prefix; values are parameterized.
					$expiry,
					absint( $run_id ),
					$now,
					$actor
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned queue state is intentionally read fresh.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET locked_until = %s, status = 'running' WHERE id = %d AND status IN ('queued','running') AND ( locked_until IS NULL OR locked_until < %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name uses the validated WordPress prefix; values are parameterized.
					$expiry,
					absint( $run_id ),
					$now
				)
			);
		}
		if ( absint( $claimed ) <= 0 ) {
			return false;
		}
		$run = $this->get_run( $run_id, $actor > 0 ? $actor : null );
		return is_array( $run ) && 'running' === $run['status'];
	}
	/**
	 * Fetch a run.
	 *
	 * @param int      $run_id   Run ID.
	 * @param int|null $actor_id Optional owner filter. Zero/null keeps the trusted internal lookup.
	 * @return array|null
	 */
	public function get_run( $run_id, $actor_id = null ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_runs';
		$actor = null === $actor_id ? 0 : absint( $actor_id );
		if ( $actor > 0 ) {
			$sql = $wpdb->prepare(
				"SELECT id, kind, cursor_id, status, processed, findings, errors, created_by, locked_until, created_at, updated_at FROM {$table} WHERE id = %d AND created_by = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and owner is parameterized.
				absint( $run_id ),
				$actor
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT id, kind, cursor_id, status, processed, findings, errors, created_by, locked_until, created_at, updated_at FROM {$table} WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix.
				absint( $run_id )
			);
		}

		return $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}

	/**
	 * Advance a run.
	 *
	 * @param int   $run_id Run ID.
	 * @param array $data Safe column values.
	 * @return bool
	 */
	public function update_run( $run_id, $data ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'aiwmr_runs';
		$allowed = array( 'cursor_id', 'processed', 'findings', 'errors', 'status', 'locked_until' );
		$data    = array_intersect_key( (array) $data, array_flip( $allowed ) );
		if ( empty( $data ) ) {
			return false;
		}
		$data['updated_at'] = current_time( 'mysql', true );
		$formats            = array();

		foreach ( $data as $key => $value ) {
			$formats[] = in_array( $key, array( 'cursor_id', 'processed', 'findings', 'errors' ), true ) ? '%d' : '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, intentionally uncached writes.
		if ( false === $wpdb->update( $table, $data, array( 'id' => absint( $run_id ) ), $formats, array( '%d' ) ) ) {
			return false;
		}
		$run = $this->get_run( $run_id );
		if ( ! is_array( $run ) ) {
			return false;
		}
		foreach ( $data as $key => $expected ) {
			if ( 'updated_at' === $key ) {
				continue;
			}
			if ( ! array_key_exists( $key, $run ) || ( null === $expected && null !== $run[ $key ] && '' !== $run[ $key ] ) || ( null !== $expected && (string) $run[ $key ] !== (string) $expected ) ) {
				return false;
			}
		}
		return true;
	}
	/**
	 * Store a finding report.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $type Object type.
	 * @param int    $object_id Object ID.
	 * @param string $hash Content hash.
	 * @param array  $report Report data.
	 * @param string $status Result status.
	 * @return int|WP_Error
	 */
	public function save_result( $run_id, $type, $object_id, $hash, $report, $status ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'aiwmr_results';
		$encoded = wp_json_encode( is_array( $report ) ? $report : array() );
		if ( false === $encoded ) {
			return new \WP_Error( 'aiwmr_result_encode_failed', __( 'The scan result could not be encoded safely.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table, intentionally uncached inserts.
		$inserted = $wpdb->insert(
			$table,
			array(
				'run_id'       => absint( $run_id ),
				'object_type'  => sanitize_key( $type ),
				'object_id'    => absint( $object_id ),
				'content_hash' => preg_match( '/^[a-f0-9]{64}$/', (string) $hash ) ? $hash : str_repeat( '0', 64 ),
				'status'       => sanitize_key( $status ),
				'findings'     => $encoded,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		$result_id = absint( $wpdb->insert_id );
		if ( false === $inserted || 0 === $result_id ) {
			return new \WP_Error( 'aiwmr_result_save_failed', __( 'The scan result could not be recorded.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return $result_id;
	}
	/**
	 * Create an operation row.
	 *
	 * @param array $data Operation data.
	 * @return int|WP_Error
	 */
	public function create_operation( $data ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table, intentionally uncached inserts.
		$inserted = $wpdb->insert(
			$table,
			array(
				'object_type'     => sanitize_key( $data['object_type'] ),
				'object_id'       => absint( $data['object_id'] ),
				'mode'            => sanitize_key( $data['mode'] ),
				'before_hash'     => preg_match( '/^[a-f0-9]{64}$/', (string) ( $data['before_hash'] ?? '' ) ) ? $data['before_hash'] : str_repeat( '0', 64 ),
				'after_hash'      => ! empty( $data['after_hash'] ) && preg_match( '/^[a-f0-9]{64}$/', (string) $data['after_hash'] ) ? $data['after_hash'] : null,
				'actor_id'        => absint( $data['actor_id'] ),
				'revision_id'     => absint( $data['revision_id'] ?? 0 ),
				'backup_manifest' => isset( $data['backup_manifest'] ) ? wp_json_encode( $data['backup_manifest'] ) : null,
				'expires_at'      => $data['expires_at'] ?? gmdate( 'Y-m-d H:i:s', time() + ( 30 * DAY_IN_SECONDS ) ),
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		$operation_id = absint( $wpdb->insert_id );
		if ( false === $inserted || 0 === $operation_id ) {
			return new \WP_Error( 'aiwmr_operation_create_failed', __( 'The clean operation could not be recorded, so no content was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}

		return $operation_id;
	}
	/**
	 * Update an operation.
	 *
	 * @param int   $operation_id Operation ID.
	 * @param array $data Update data.
	 * @return bool
	 */
	public function update_operation( $operation_id, $data ) {
		global $wpdb;
		$table              = $wpdb->prefix . 'aiwmr_operations';
		$data['updated_at'] = current_time( 'mysql', true );

		if ( isset( $data['backup_manifest'] ) && is_array( $data['backup_manifest'] ) ) {
			$data['backup_manifest'] = wp_json_encode( $data['backup_manifest'] );
		}

		$formats = array_fill( 0, count( $data ), '%s' );
		foreach ( array( 'after_hash', 'status', 'error_code' ) as $text_key ) {
			if ( array_key_exists( $text_key, $data ) ) {
				$data[ $text_key ] = sanitize_text_field( $data[ $text_key ] );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table, intentionally uncached writes.
		$updated = $wpdb->update( $table, $data, array( 'id' => absint( $operation_id ) ), $formats, array( '%d' ) );
		if ( false === $updated ) {
			return false;
		}

		$operation = $this->get_operation( $operation_id );
		if ( ! $operation ) {
			return false;
		}

		foreach ( $data as $key => $expected ) {
			if ( 'updated_at' === $key ) {
				continue;
			}
			if ( 'backup_manifest' === $key && is_array( $expected ) ) {
				$expected = wp_json_encode( $expected );
			}
			if ( ! array_key_exists( $key, $operation ) || (string) $operation[ $key ] !== (string) $expected ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Fetch an operation.
	 *
	 * @param int $operation_id Operation ID.
	 * @return array|null
	 */
	public function get_operation( $operation_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare(
			"SELECT id, object_type, object_id, mode, status, before_hash, after_hash, revision_id, backup_manifest, actor_id, expires_at, error_code, created_at, updated_at FROM {$table} WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix.
			absint( $operation_id )
		);

		return $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; plugin-owned table is intentionally uncached.
	}
}
