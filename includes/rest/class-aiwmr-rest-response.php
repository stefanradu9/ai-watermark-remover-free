<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Safe REST response presentation helpers.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reduces persisted service data to the public REST response contract.
 */
final class RestResponsePresenter {
	/**
	 * Limit status output to non-sensitive technical fields.
	 *
	 * @param mixed $result Status result.
	 * @return array
	 */
	public function status( $result ) {
		if ( ! is_array( $result ) ) {
			return array(
				'status'        => 'not_scanned',
				'finding_count' => 0,
			);
		}
		$status  = sanitize_key( $result['status'] ?? 'not_scanned' );
		$map     = array(
			'finding'   => 'findings',
			'cleaned'   => 'clean',
			'supported' => 'clean',
		);
		$status  = $map[ $status ] ?? $status;
		$allowed = array( 'not_scanned', 'clean', 'findings', 'ambiguous', 'partial', 'stale', 'running', 'error', 'malformed', 'unsupported' );
		if ( ! in_array( $status, $allowed, true ) ) {
			$status = 'error';
		}
		$response = array(
			'object_type'     => sanitize_key( $result['object_type'] ?? '' ),
			'object_id'       => absint( $result['object_id'] ?? 0 ),
			'status'          => $status,
			'last_scan'       => sanitize_text_field( (string) ( $result['last_scan'] ?? ( $result['last_scan_at'] ?? '' ) ) ),
			'last_scan_at'    => sanitize_text_field( (string) ( $result['last_scan_at'] ?? ( $result['last_scan'] ?? '' ) ) ),
			'current_hash'    => $this->hash( $result['current_hash'] ?? '' ),
			'scanned_hash'    => $this->hash( $result['scanned_hash'] ?? ( $result['content_hash'] ?? '' ) ),
			'finding_count'   => absint( $result['finding_count'] ?? 0 ),
			'confirmed_count' => absint( $result['confirmed_count'] ?? 0 ),
			'ambiguous_count' => absint( $result['ambiguous_count'] ?? 0 ),
			'issue_count'     => absint( $result['issue_count'] ?? 0 ),
			'error_code'      => sanitize_key( $result['error_code'] ?? '' ),
		);
		if ( isset( $result['rollback_operation'] ) && is_array( $result['rollback_operation'] ) ) {
			$response['rollback_operation'] = $this->operation( $result['rollback_operation'] );
		}
		if ( isset( $result['files'] ) && is_array( $result['files'] ) ) {
			$response['files'] = array_map( array( $this, 'file' ), $result['files'] );
		}
		return $response;
	}

	/**
	 * Limit a stored result to report summaries and per-size counts.
	 *
	 * @param array  $result    Result row.
	 * @param string $type      Object type.
	 * @param int    $object_id Object ID.
	 * @return array
	 */
	public function result( $result, $type, $object_id ) {
		$report = $result['findings'] ?? array();
		if ( is_string( $report ) ) {
			$report = json_decode( $report, true );
		}
		$report    = is_array( $report ) ? $report : array();
		$findings  = isset( $report['findings'] ) && is_array( $report['findings'] ) ? $report['findings'] : array();
		$confirmed = 0;
		$ambiguous = 0;
		foreach ( $findings as $finding ) {
			if ( 'ambiguous' === sanitize_key( $finding['confidence'] ?? '' ) ) {
				++$ambiguous;
			} else {
				++$confirmed;
			}
		}
		$safe = array(
			'id'              => absint( $result['id'] ?? 0 ),
			'run_id'          => absint( $result['run_id'] ?? 0 ),
			'object_type'     => sanitize_key( $result['object_type'] ?? $type ),
			'object_id'       => absint( $result['object_id'] ?? $object_id ),
			'content_hash'    => $this->hash( $result['content_hash'] ?? '' ),
			'status'          => sanitize_key( $result['status'] ?? 'not_scanned' ),
			'created_at'      => sanitize_text_field( (string) ( $result['created_at'] ?? '' ) ),
			'finding_count'   => absint( $report['finding_count'] ?? count( $findings ) ),
			'confirmed_count' => $confirmed,
			'ambiguous_count' => $ambiguous,
			'issue_count'     => absint( $report['issue_count'] ?? 0 ),
		);
		if ( isset( $report['files'] ) && is_array( $report['files'] ) ) {
			$safe['files'] = array_map( array( $this, 'file' ), $report['files'] );
		}
		return $safe;
	}

	/**
	 * Limit an operation row before returning it to the browser.
	 *
	 * @param array $operation Operation row.
	 * @return array
	 */
	public function operation( $operation ) {
		return array(
			'id'          => absint( $operation['id'] ?? 0 ),
			'mode'        => sanitize_key( $operation['mode'] ?? '' ),
			'status'      => sanitize_key( $operation['status'] ?? '' ),
			'before_hash' => $this->hash( $operation['before_hash'] ?? '' ),
			'after_hash'  => $this->hash( $operation['after_hash'] ?? '' ),
			'error_code'  => sanitize_key( $operation['error_code'] ?? '' ),
			'created_at'  => sanitize_text_field( (string) ( $operation['created_at'] ?? '' ) ),
			'expires_at'  => sanitize_text_field( (string) ( $operation['expires_at'] ?? '' ) ),
		);
	}

	/**
	 * Limit an actor's recent run row to progress metadata.
	 *
	 * @param mixed $run Run row.
	 * @return array
	 */
	public function run( $run ) {
		if ( ! is_array( $run ) ) {
			return array();
		}
		return array(
			'id'         => absint( $run['id'] ?? 0 ),
			'kind'       => sanitize_key( $run['kind'] ?? '' ),
			'cursor_id'  => absint( $run['cursor_id'] ?? 0 ),
			'status'     => sanitize_key( $run['status'] ?? '' ),
			'processed'  => absint( $run['processed'] ?? 0 ),
			'findings'   => absint( $run['findings'] ?? 0 ),
			'errors'     => absint( $run['errors'] ?? 0 ),
			'created_at' => sanitize_text_field( (string) ( $run['created_at'] ?? '' ) ),
			'updated_at' => sanitize_text_field( (string) ( $run['updated_at'] ?? '' ) ),
		);
	}

	/**
	 * Limit one per-size report to display-safe fields.
	 *
	 * @param mixed $file Per-size report.
	 * @return array
	 */
	public function file( $file ) {
		if ( ! is_array( $file ) ) {
			return array();
		}
		return array(
			'name'          => sanitize_file_name( $file['size_name'] ?? ( $file['name'] ?? '' ) ),
			'format'        => sanitize_key( $file['format'] ?? '' ),
			'status'        => sanitize_key( $file['status'] ?? '' ),
			'finding_count' => absint( $file['finding_count'] ?? 0 ),
			'issue_count'   => absint( $file['issue_count'] ?? 0 ),
			'suspicious'    => ! empty( $file['suspicious'] ),
		);
	}

	/**
	 * Return a non-sensitive hash value.
	 *
	 * @param mixed $value Hash.
	 * @return string
	 */
	private function hash( $value ) {
		$value = (string) $value;
		return preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}
}
