<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Compare-and-swap helpers for batch run leases.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds optimistic concurrency controls to the Free repository.
 */
trait RunLeaseSupport {
	/**
	 * Update a run only while its persisted state still matches the caller.
	 *
	 * @param int   $run_id   Run ID.
	 * @param array $data     Safe column values.
	 * @param array $expected Expected current column values.
	 * @return bool
	 */
	public function update_run_if( $run_id, $data, $expected ) {
		global $wpdb;
		$table    = $wpdb->prefix . 'aiwmr_runs';
		$allowed  = array( 'cursor_id', 'processed', 'findings', 'errors', 'status', 'locked_until' );
		$data     = array_intersect_key( (array) $data, array_flip( $allowed ) );
		$expected = array_intersect_key( (array) $expected, array_flip( array_merge( $allowed, array( 'id' ) ) ) );
		if ( empty( $data ) || empty( $expected ) ) {
			return false;
		}

		$data['updated_at'] = current_time( 'mysql', true );
		$assignments        = array();
		$values             = array();
		foreach ( $data as $key => $value ) {
			if ( 'updated_at' === $key ) {
				$assignments[] = 'updated_at = %s';
				$values[]      = $value;
				continue;
			}
			if ( null === $value ) {
				$assignments[] = $key . ' = NULL';
				continue;
			}
			$assignments[] = $key . ' = ' . ( in_array( $key, array( 'cursor_id', 'processed', 'findings', 'errors' ), true ) ? '%d' : '%s' );
			$values[]      = $value;
		}

		$where    = array( 'id = %d' );
		$values[] = absint( $run_id );
		foreach ( $expected as $key => $value ) {
			if ( 'id' === $key ) {
				continue;
			}
			if ( null === $value ) {
				$where[] = $key . ' IS NULL';
				continue;
			}
			$where[]  = $key . ' = ' . ( in_array( $key, array( 'cursor_id', 'processed', 'findings', 'errors' ), true ) ? '%d' : '%s' );
			$values[] = $value;
		}

		$sql = 'UPDATE ' . $table . ' SET ' . implode( ', ', $assignments ) . ' WHERE ' . implode( ' AND ', $where ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Assembled from a fixed allow-list and prepared immediately below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned queue state is updated with an optimistic concurrency check; $sql is prepared below.
		$updated = $wpdb->query( $wpdb->prepare( $sql, $values ) );
		if ( false === $updated ) {
			return false;
		}

		$run = $this->get_run( $run_id );
		if ( ! is_array( $run ) ) {
			return false;
		}
		foreach ( $expected as $key => $expected_value ) {
			if ( 'id' === $key ) {
				continue;
			}
			// A field written by this update must be checked against its new
			// value below, not against the stale value used by the CAS WHERE.
			if ( array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( ! array_key_exists( $key, $run ) || ( null === $expected_value && null !== $run[ $key ] && '' !== $run[ $key ] ) || ( null !== $expected_value && (string) $run[ $key ] !== (string) $expected_value ) ) {
				return false;
			}
		}
		foreach ( $data as $key => $expected_value ) {
			if ( 'updated_at' === $key ) {
				continue;
			}
			if ( ! array_key_exists( $key, $run ) || ( null === $expected_value && null !== $run[ $key ] && '' !== $run[ $key ] ) || ( null !== $expected_value && (string) $run[ $key ] !== (string) $expected_value ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Renew a run lease without allowing a stale worker to take ownership.
	 *
	 * @param int   $run_id       Run ID.
	 * @param array $expected     Expected current column values.
	 * @param int   $lease_seconds Lease duration.
	 * @return bool
	 */
	public function renew_run_lease( $run_id, $expected, $lease_seconds = 300 ) {
		$lease_seconds = max( 30, min( HOUR_IN_SECONDS, absint( $lease_seconds ) ) );
		$expected      = array_merge( (array) $expected, array( 'status' => 'running' ) );

		return $this->update_run_if(
			$run_id,
			array( 'locked_until' => gmdate( 'Y-m-d H:i:s', time() + $lease_seconds ) ),
			$expected
		);
	}

	/**
	 * Release a run lease and optionally persist the progress completed so far.
	 *
	 * @param int   $run_id   Run ID.
	 * @param array $expected Expected current column values.
	 * @param array $data     Progress values to persist.
	 * @return bool
	 */
	public function unlock_run( $run_id, $expected, $data = array() ) {
		$data = array_merge(
			(array) $data,
			array(
				'status'       => 'queued',
				'locked_until' => null,
			)
		);

		return $this->update_run_if( $run_id, $data, $expected );
	}
}
