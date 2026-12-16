<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Persisted, content-free object status for admin and future PRO consumers.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads stored scan summaries and operation state without scanning or mutating.
 */
final class StatusService {
	/**
	 * Persistence dependency.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Wire the status reader.
	 *
	 * @param Repository $repository Persistence.
	 */
	public function __construct( $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Return the safe persisted status for one object.
	 *
	 * @param string $object_type Object type, image, post, page, or a recorded CPT.
	 * @param int    $object_id Object ID.
	 * @param bool   $include_current Whether to hash the current content to detect staleness; false returns the stored state only.
	 * @return array|WP_Error
	 */
	public function for_object( $object_type, $object_id, $include_current = true ) {
		$type = sanitize_key( $object_type );
		$id   = absint( $object_id );
		if ( ! $type || ! $id ) {
			return new \WP_Error( 'aiwmr_invalid_object', __( 'The requested object is invalid.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}

		$result = $this->repository->latest_result( $type, $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$operations = $this->repository->operations_for_object( $type, $id, 10 );
		if ( is_wp_error( $operations ) ) {
			return $operations;
		}

		// Hashing files costs several queries per size, so it runs only when a stored result exists to compare against.
		$check   = (bool) $include_current && null !== $result && false !== $result;
		$current = $check ? $this->current_state( $type, $id ) : array(
			'hash'      => null,
			'available' => true,
		);
		$report  = $result ? json_decode( (string) ( $result['findings'] ?? '' ), true ) : array();
		$report  = is_array( $report ) ? $report : array();
		$scanned = $result && preg_match( '/^[a-f0-9]{64}$/', (string) ( $result['content_hash'] ?? '' ) ) ? (string) $result['content_hash'] : null;
		$status  = $this->result_status( $result, $report );
		$counts  = $this->confidence_counts( $report );
		$running = $this->has_running_state( $operations, $result );
		if ( $running ) {
			$status = 'running';
		} elseif ( ! $result ) {
			$status = $this->has_error_operation( $operations ) ? 'error' : 'not_scanned';
		} elseif ( ! $scanned || ( $check && ! $current['available'] ) ) {
			$status = 'error';
		} elseif ( $check && $current['hash'] !== $scanned ) {
			$status = 'stale';
		}

		return array(
			'object_type'        => $type,
			'object_id'          => $id,
			'status'             => $status,
			'current_hash'       => $current['hash'],
			'scanned_hash'       => $scanned,
			'finding_count'      => $this->finding_count( $result, $report ),
			'confirmed_count'    => $counts['confirmed'],
			'ambiguous_count'    => $counts['ambiguous'],
			'issue_count'        => absint( $report['issue_count'] ?? 0 ),
			'files'              => $this->file_summaries( $report ),
			'last_scan_at'       => $result && ! empty( $result['created_at'] ) ? (string) $result['created_at'] : null,
			'rollback_operation' => $this->rollback_operation( $type, $operations ),
		);
	}

	/**
	 * Count persisted findings by confidence without returning finding payloads.
	 *
	 * @param array $report Decoded report.
	 * @return array{confirmed:int,ambiguous:int}
	 */
	private function confidence_counts( $report ) {
		$counts = array(
			'confirmed' => 0,
			'ambiguous' => 0,
		);
		foreach ( (array) ( $report['findings'] ?? array() ) as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}
			if ( 'ambiguous' === sanitize_key( $finding['confidence'] ?? '' ) ) {
				++$counts['ambiguous'];
			} else {
				++$counts['confirmed'];
			}
		}
		return $counts;
	}

	/**
	 * Reduce registered-size reports to the content-free status contract.
	 *
	 * @param array $report Decoded report.
	 * @return array
	 */
	private function file_summaries( $report ) {
		$summaries = array();
		foreach ( (array) ( $report['files'] ?? array() ) as $file ) {
			if ( ! is_array( $file ) ) {
				continue;
			}
			$summaries[] = array(
				'name'          => sanitize_file_name( $file['size_name'] ?? ( $file['name'] ?? '' ) ),
				'format'        => sanitize_key( $file['format'] ?? '' ),
				'status'        => sanitize_key( $file['status'] ?? '' ),
				'finding_count' => absint( $file['finding_count'] ?? 0 ),
				'issue_count'   => absint( $file['issue_count'] ?? 0 ),
				'suspicious'    => ! empty( $file['suspicious'] ),
			);
		}
		return $summaries;
	}

	/**
	 * Read the current hash without returning content or paths.
	 *
	 * @param string $type Object type.
	 * @param int    $id Object ID.
	 * @return array{hash:string|null,available:bool}
	 */
	private function current_state( $type, $id ) {
		$post = get_post( $id );
		if ( ! $post || ( 'image' !== $type && (string) $post->post_type !== $type ) ) {
			return array(
				'hash'      => null,
				'available' => false,
			);
		}
		if ( 'image' === $type ) {
			if ( 'attachment' !== (string) $post->post_type ) {
				return array(
					'hash'      => null,
					'available' => false,
				);
			}
			return $this->image_state( $id );
		}
		return array(
			'hash'      => hash( 'sha256', (string) $post->post_content ),
			'available' => true,
		);
	}

	/**
	 * Hash the original and currently registered derivative files.
	 *
	 * Missing derivatives remain representable as a partial current set; a missing
	 * original makes the current hash unavailable and therefore an error.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{hash:string|null,available:bool}
	 */
	private function image_state( $attachment_id ) {
		$uploads  = wp_upload_dir();
		$base     = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		$original = get_attached_file( $attachment_id );
		if ( ! $base || ! is_string( $original ) || ! $this->safe_file( $original, $base ) ) {
			return array(
				'hash'      => null,
				'available' => false,
			);
		}

		$paths = array( $original => true );
		$meta  = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$directory = trailingslashit( dirname( $original ) );
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[ $directory . wp_basename( $size['file'] ) ] = true;
				}
			}
		}

		$hashes = array();
		foreach ( array_keys( $paths ) as $path ) {
			if ( ! $this->safe_file( $path, $base ) ) {
				if ( $path === $original ) {
					return array(
						'hash'      => null,
						'available' => false,
					);
				}
				continue;
			}
			$hash = hash_file( 'sha256', realpath( $path ) );
			if ( false === $hash ) {
				if ( $path === $original ) {
					return array(
						'hash'      => null,
						'available' => false,
					);
				}
				continue;
			}
			$hashes[] = $hash;
		}

		return empty( $hashes ) ? array(
			'hash'      => null,
			'available' => false,
		) : array(
			'hash'      => hash( 'sha256', wp_json_encode( $hashes ) ),
			'available' => true,
		);
	}

	/**
	 * Confirm a path is a regular file below uploads without exposing it.
	 *
	 * @param string $path Candidate path.
	 * @param string $base Uploads root.
	 * @return bool
	 */
	private function safe_file( $path, $base ) {
		if ( ! is_string( $path ) || is_link( $path ) ) {
			return false;
		}
		$real = realpath( $path );
		return $real && is_file( $real ) && ! is_link( $real ) && 0 === strpos( $real, trailingslashit( $base ) );
	}

	/**
	 * Map persisted result evidence to the public status vocabulary.
	 *
	 * @param array|null $result Result row.
	 * @param array      $report Decoded report.
	 * @return string
	 */
	private function result_status( $result, $report ) {
		if ( ! $result ) {
			return 'not_scanned';
		}
		$stored = sanitize_key( $result['status'] ?? '' );
		if ( in_array( $stored, array( 'error', 'failed', 'malformed', 'unsupported' ), true ) ) {
			return 'error';
		}
		if ( 'partial' === $stored || 'partial' === sanitize_key( $report['status'] ?? '' ) || ! empty( $report['issue_count'] ) ) {
			return 'partial';
		}
		if ( 'ambiguous' === $stored || $this->all_findings_ambiguous( $report ) ) {
			return 'ambiguous';
		}
		if ( in_array( $stored, array( 'finding', 'findings' ), true ) || $this->finding_count( $result, $report ) > 0 ) {
			return 'findings';
		}
		return in_array( $stored, array( 'clean', 'cleaned' ), true ) ? 'clean' : 'error';
	}

	/**
	 * Count only persisted finding metadata.
	 *
	 * @param array|null $result Result row.
	 * @param array      $report Decoded report.
	 * @return int
	 */
	private function finding_count( $result, $report ) {
		if ( array_key_exists( 'finding_count', $report ) ) {
			return absint( $report['finding_count'] );
		}
		if ( isset( $report['findings'] ) && is_array( $report['findings'] ) ) {
			return count( $report['findings'] );
		}
		return $result ? 0 : 0;
	}

	/**
	 * Determine whether all persisted findings are explicitly ambiguous.
	 *
	 * @param array $report Decoded report.
	 * @return bool
	 */
	private function all_findings_ambiguous( $report ) {
		if ( empty( $report['findings'] ) || ! is_array( $report['findings'] ) ) {
			return false;
		}
		$found = false;
		foreach ( $report['findings'] as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}
			$found = true;
			if ( 'ambiguous' !== sanitize_key( $finding['confidence'] ?? '' ) ) {
				return false;
			}
		}
		return $found;
	}

	/**
	 * Check for an active operation or a batch run still processing this result.
	 *
	 * @param array      $operations Operation rows.
	 * @param array|null $result Latest result.
	 * @return bool
	 */
	private function has_running_state( $operations, $result ) {
		foreach ( (array) $operations as $operation ) {
			if ( 'started' === sanitize_key( $operation['status'] ?? '' ) || 'running' === sanitize_key( $operation['status'] ?? '' ) ) {
				return true;
			}
		}
		if ( $result && ! empty( $result['run_id'] ) && method_exists( $this->repository, 'get_run' ) ) {
			$run = $this->repository->get_run( $result['run_id'] );
			return is_array( $run ) && in_array( sanitize_key( $run['status'] ?? '' ), array( 'queued', 'running' ), true );
		}
		return false;
	}

	/**
	 * Check for a persisted operation failure when no result exists.
	 *
	 * @param array $operations Operation rows.
	 * @return bool
	 */
	private function has_error_operation( $operations ) {
		foreach ( (array) $operations as $operation ) {
			if ( in_array( sanitize_key( $operation['status'] ?? '' ), array( 'failed', 'error' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return the newest unexpired operation that has a rollback anchor.
	 *
	 * @param string $type Object type.
	 * @param array  $operations Operation rows.
	 * @return array|null
	 */
	private function rollback_operation( $type, $operations ) {
		foreach ( (array) $operations as $operation ) {
			$status = sanitize_key( $operation['status'] ?? '' );
			$after  = (string) ( $operation['after_hash'] ?? '' );
			if ( 'success' !== $status || ! preg_match( '/^[a-f0-9]{64}$/', $after ) || ! $this->not_expired( $operation['expires_at'] ?? null ) ) {
				continue;
			}
			$has_anchor = 'image' === $type ? true : ! empty( $operation['revision_id'] );
			if ( ! $has_anchor ) {
				continue;
			}
			return array(
				'id'          => absint( $operation['id'] ),
				'mode'        => sanitize_key( $operation['mode'] ?? '' ),
				'status'      => $status,
				'before_hash' => (string) ( $operation['before_hash'] ?? '' ),
				'after_hash'  => $after,
				'created_at'  => (string) ( $operation['created_at'] ?? '' ),
				'expires_at'  => ! empty( $operation['expires_at'] ) ? (string) $operation['expires_at'] : null,
			);
		}
		return null;
	}

	/**
	 * Treat a missing expiry as the repository's still-valid default.
	 *
	 * @param string|null $expires_at Expiry.
	 * @return bool
	 */
	private function not_expired( $expires_at ) {
		if ( empty( $expires_at ) ) {
			return true;
		}
		$timestamp = strtotime( (string) $expires_at );
		return false === $timestamp || $timestamp >= time();
	}
}
