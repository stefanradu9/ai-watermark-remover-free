<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Shared image-service report and snapshot helpers.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps ImageService orchestration below the project class-size budget. */
final class ImageServiceSupport {
	/**
	 * Validate per-file and aggregate image byte limits before reading files.
	 *
	 * @param array $files Resolved files.
	 * @return true|\WP_Error
	 */
	public static function validate_file_limits( $files ) {
		$max_file_bytes  = max( 1, absint( apply_filters( 'aiwmr_image_max_file_bytes', 50 * MB_IN_BYTES ) ) );
		$max_total_bytes = max( $max_file_bytes, absint( apply_filters( 'aiwmr_image_max_total_bytes', 200 * MB_IN_BYTES ) ) );
		$total_bytes     = 0;

		foreach ( (array) $files as $file ) {
			$path = is_array( $file ) && isset( $file['path'] ) ? (string) $file['path'] : '';
			$size = '' === $path ? false : filesize( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Bounded local uploads file; metadata is checked before hashing or reading.
			if ( false === $size || $size < 0 ) {
				return new \WP_Error( 'aiwmr_image_size_unavailable', __( 'An attachment file size could not be verified.', 'wta-ai-watermark-remover' ) );
			}
			if ( $size > $max_file_bytes ) {
				return new \WP_Error( 'aiwmr_image_file_too_large', __( 'An attachment file exceeds the configured size limit.', 'wta-ai-watermark-remover' ), array( 'status' => 413 ) );
			}
			$memory = self::validate_memory_budget( $size );
			if ( is_wp_error( $memory ) ) {
				return $memory;
			}
			$total_bytes += $size;
			if ( $total_bytes > $max_total_bytes ) {
				return new \WP_Error( 'aiwmr_image_set_too_large', __( 'The attachment and its registered sizes exceed the configured total size limit.', 'wta-ai-watermark-remover' ), array( 'status' => 413 ) );
			}
		}

		return true;
	}

	/**
	 * Refuse a file before a binary read can exhaust PHP's memory limit.
	 *
	 * Image inspection and cleaning temporarily hold the source, transformed
	 * bytes, parser buffers, and (for a changed file) an encrypted backup. A
	 * conservative multiplier keeps a large upload from turning into a fatal
	 * out-of-memory error that bypasses the operation journal.
	 *
	 * @param int $size File size in bytes.
	 * @return true|\WP_Error
	 */
	private static function validate_memory_budget( $size ) {
		$memory_limit = self::memory_limit_bytes();
		if ( $memory_limit <= 0 || ! function_exists( 'memory_get_usage' ) ) {
			return true;
		}

		$usage    = memory_get_usage( true );
		$reserve  = max( MB_IN_BYTES, absint( apply_filters( 'aiwmr_image_memory_reserve_bytes', 8 * MB_IN_BYTES ) ) );
		$factor   = max( 2, absint( apply_filters( 'aiwmr_image_memory_multiplier', 6 ) ) );
		$required = (int) ceil( max( 0, (int) $size ) * $factor );
		if ( $usage + $reserve + $required <= $memory_limit ) {
			return true;
		}

		return new \WP_Error(
			'aiwmr_image_memory_limit',
			__( 'This image is too large for the available PHP memory budget; increase the memory limit or process a smaller file.', 'wta-ai-watermark-remover' ),
			array(
				'status'         => 413,
				'retryable'      => false,
				'memory_limit'   => $memory_limit,
				'required_bytes' => $required,
				'reserve_bytes'  => $reserve,
			)
		);
	}

	/**
	 * Convert the effective PHP memory limit to bytes.
	 *
	 * A filter lets hosting integrations expose their effective worker budget
	 * when PHP's ini value is not the final process limit, and keeps this check
	 * testable without changing the host configuration.
	 *
	 * @return int Zero means unlimited or unavailable.
	 */
	private static function memory_limit_bytes() {
		$ini = function_exists( 'ini_get' ) ? ini_get( 'memory_limit' ) : '';
		$ini = is_string( $ini ) ? trim( $ini ) : '';
		if ( '' === $ini || '-1' === $ini ) {
			$bytes = 0;
		} else {
			$unit  = strtolower( substr( $ini, -1 ) );
			$value = (float) $ini;
			if ( in_array( $unit, array( 'k', 'm', 'g', 't' ), true ) ) {
				$value = (float) substr( $ini, 0, -1 );
			}
			$factor = array(
				'k' => 1024,
				'm' => 1024 * 1024,
				'g' => 1024 * 1024 * 1024,
				't' => 1024 * 1024 * 1024 * 1024,
			);
			$bytes  = (int) max( 0, $value * ( $factor[ $unit ] ?? 1 ) );
		}

		return max( 0, absint( apply_filters( 'aiwmr_image_memory_limit_bytes', $bytes ) ) );
	}

	/**
	 * Merge per-size inspection reports.
	 *
	 * @param array $reports Reports.
	 * @param array $issues Resolver issues.
	 * @return array
	 */
	public static function aggregate( $reports, $issues = array() ) {
		$findings = array();
		$hashes   = array();
		$status   = empty( $issues ) ? 'supported' : 'partial';
		foreach ( $reports as $report ) {
			$findings = array_merge( $findings, $report['findings'] );
			$hashes[] = $report['input_hash'];
			if ( 'supported' !== $report['status'] ) {
				$status = 'partial';
			}
		}
		return array(
			'kind'          => 'image-set',
			'status'        => $status,
			'suspicious'    => ! empty( $findings ),
			'findings'      => $findings,
			'finding_count' => count( $findings ),
			'input_hash'    => hash( 'sha256', wp_json_encode( $hashes ) ),
			'files'         => $reports,
			'issues'        => $issues,
			'issue_count'   => count( $issues ),
		);
	}

	/**
	 * Merge per-size cleaning reports.
	 *
	 * @param array $reports Reports.
	 * @param array $issues Resolver issues.
	 * @return array
	 */
	public static function aggregate_cleaned( $reports, $issues = array() ) {
		$findings = array();
		$hashes   = array();
		$changed  = false;
		$status   = empty( $issues ) ? 'supported' : 'partial';
		foreach ( $reports as $report ) {
			$findings = array_merge( $findings, $report['after']['findings'] );
			$hashes[] = $report['after_hash'];
			$changed  = $changed || $report['changed'];
			if ( 'supported' !== $report['after']['status'] ) {
				$status = 'partial';
			}
		}
		return array(
			'kind'          => 'image-set',
			'status'        => $status,
			'suspicious'    => ! empty( $findings ),
			'changed'       => $changed,
			'findings'      => $findings,
			'finding_count' => count( $findings ),
			'input_hash'    => hash( 'sha256', wp_json_encode( $hashes ) ),
			'files'         => $reports,
			'issues'        => $issues,
			'issue_count'   => count( $issues ),
		);
	}

	/**
	 * Hash the current files again after the object lock is held.
	 *
	 * @param array $files Resolved files.
	 * @return array|\WP_Error
	 */
	public static function snapshot_files( $files ) {
		$limits = self::validate_file_limits( $files );
		if ( is_wp_error( $limits ) ) {
			return $limits;
		}
		$parts = array();
		foreach ( $files as $file ) {
			$hash = hash_file( 'sha256', $file['path'] );
			if ( false === $hash ) {
				return new \WP_Error( 'aiwmr_read_failed', __( 'An attachment file could not be read.', 'wta-ai-watermark-remover' ) );
			}
			$parts[] = $hash;
		}

		// Locks use concatenation. Inspection reports use an ordered JSON array.
		$hashes = implode( '', $parts );
		return array(
			'hashes'          => $hashes,
			'input_hash'      => hash( 'sha256', $hashes ),
			'inspection_hash' => hash( 'sha256', wp_json_encode( $parts ) ),
		);
	}
}
