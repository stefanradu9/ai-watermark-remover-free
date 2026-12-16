<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Resolve attachment file paths and perform atomic file operations.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves files for attachments and performs atomic file writes.
 */
final class ImageFileResolver {

	/**
	 * Scanner dependency for format detection.
	 *
	 * @var ImageScanner
	 */
	private $scanner;

	/**
	 * Optional test-only write-fault callback.
	 *
	 * @var callable|null
	 */
	private $atomic_write_fault;

	/**
	 * Wire dependencies.
	 *
	 * @param ImageScanner  $scanner            Image scanner.
	 * @param callable|null $atomic_write_fault Optional test-only fault callback.
	 */
	public function __construct( $scanner, $atomic_write_fault = null ) {
		$this->scanner            = $scanner;
		$this->atomic_write_fault = is_callable( $atomic_write_fault ) ? $atomic_write_fault : null;
	}

	/**
	 * Resolve original and metadata files under the uploads directory.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|WP_Error
	 */
	public function files_for_attachment( $attachment_id ) {
		$resolved = $this->resolve_attachment_files( $attachment_id );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		return $resolved['files'];
	}

	/**
	 * Resolve files and retain exact non-fatal derivative issues.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|WP_Error Array with files and safe issue descriptors.
	 */
	public function resolve_attachment_files( $attachment_id ) {
		$uploads  = wp_upload_dir();
		$base     = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		$original = get_attached_file( $attachment_id );
		if ( ! $base || ! $original ) {
			return new \WP_Error( 'aiwmr_attachment_file', __( 'The attachment file is unavailable or unsafe.', 'wta-ai-watermark-remover' ) );
		}
		$paths = array( $original => wp_basename( $original ) );
		$meta  = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$directory = trailingslashit( dirname( $original ) );
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[ $directory . wp_basename( $size['file'] ) ] = wp_basename( $size['file'] );
				}
			}
		}
		$files  = array();
		$issues = array();
		foreach ( $paths as $path => $name ) {
			$issue = $this->resolve_candidate( $path, $name, $base );
			if ( is_wp_error( $issue ) ) {
				if ( $path === $original ) {
					return new \WP_Error( 'aiwmr_attachment_file', __( 'The attachment file is unavailable, unsafe, unreadable, or not a supported image.', 'wta-ai-watermark-remover' ), array( 'issues' => array( $issue->get_error_data() ) ) );
				}
				$issues[] = $issue->get_error_data();
				continue;
			}
			$files[] = $issue;
		}
		if ( empty( $files ) ) {
			return new \WP_Error( 'aiwmr_no_supported_files', __( 'No supported JPEG, PNG, or WebP files were found.', 'wta-ai-watermark-remover' ), array( 'issues' => $issues ) );
		}
		return array(
			'files'  => $files,
			'issues' => $issues,
		);
	}

	/**
	 * Resolve one candidate without exposing filesystem paths in issue data.
	 *
	 * @param string $path Candidate path.
	 * @param string $name Safe display name.
	 * @param string $base Real uploads base.
	 * @return array|WP_Error
	 */
	private function resolve_candidate( $path, $name, $base ) {
		$issue = static function ( $name, $reason ) {
			return new \WP_Error(
				'aiwmr_attachment_candidate',
				'',
				array(
					'name'   => $name,
					'reason' => $reason,
				)
			);
		};
		if ( is_link( $path ) ) {
			return $issue( $name, 'symlink' );
		}
		$real = realpath( $path );
		if ( ! $real ) {
			return $issue( $name, 'missing' );
		}
		if ( 0 !== strpos( $real, trailingslashit( $base ) ) || ! is_file( $real ) || is_link( $real ) ) {
			return $issue( $name, 'outside_uploads' );
		}
		$handle = fopen( $real, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- 32-byte magic-byte probe on a local uploads file.
		if ( ! $handle ) {
			return $issue( $name, 'unreadable' );
		}
		$header = (string) fread( $handle, 32 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Same bounded local probe.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Same bounded local probe.
		$format          = $this->scanner->format( $header, $name );
		$expected_format = $this->expected_format( $name );
		if ( 'unknown' === $format ) {
			return $issue( $name, 'unsupported_format' );
		}
		if ( $expected_format && $expected_format !== $format ) {
			return $issue( $name, 'format_mismatch' );
		}
		return array(
			'path' => $real,
			'name' => $name,
		);
	}

	/**
	 * Infer a supported format from a registered filename when possible.
	 *
	 * @param string $name Filename.
	 * @return string|false
	 */
	private function expected_format( $name ) {
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( in_array( $extension, array( 'jpg', 'jpeg' ), true ) ) {
			return 'jpeg';
		}
		if ( 'png' === $extension ) {
			return 'png';
		}
		if ( 'webp' === $extension ) {
			return 'webp';
		}
		return false;
	}

	/**
	 * Write bytes through a temp file so readers never see partial content.
	 *
	 * @param string $path Target path.
	 * @param string $bytes Bytes.
	 * @return bool
	 */
	public function atomic_write( $path, $bytes ) {
		if ( $this->atomic_write_fault && call_user_func( $this->atomic_write_fault, $path, $bytes ) ) {
			return false;
		}
		if ( is_link( $path ) ) {
			return false;
		}
		$tmp     = trailingslashit( dirname( $path ) ) . '.aiwmr-' . wp_generate_uuid4();
		$written = file_put_contents( $tmp, $bytes, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Atomic same-filesystem write; WP_Filesystem would lose the LOCK_EX and rename guarantees.
		if ( false === $written || strlen( $bytes ) !== $written ) {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return false;
		}
		$stored = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Verify the complete temporary payload before the atomic swap.
		if ( false === $stored || ! hash_equals( hash( 'sha256', $bytes ), hash( 'sha256', $stored ) ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		if ( ! rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- rename() keeps the swap atomic on the same filesystem; WP_Filesystem::move() may fall back to copy.
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	/**
	 * Delete already-created backups when a later backup fails.
	 *
	 * @param array $manifest Backup manifest.
	 * @return string[] Names of backup files that could not be deleted.
	 */
	public function delete_manifest_list( $manifest ) {
		$failed = array();
		foreach ( $manifest as $entry ) {
			$backup = new BackupService();
			if ( true !== $backup->delete_manifest( $entry ) && ! empty( $entry['name'] ) ) {
				$failed[] = $entry['name'];
			}
		}
		return $failed;
	}
}
