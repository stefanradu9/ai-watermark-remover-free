<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Private-ish backup service for rollback payloads.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores and verifies rollback backups under the uploads directory.
 */
final class BackupService {
	/**
	 * Versioned envelope marker for encrypted rollback backups.
	 *
	 * @var string
	 */
	const ENVELOPE = 'AIWMRB1';

	/**
	 * Return the backup root and install web-server deny markers.
	 *
	 * @return string|WP_Error
	 */
	public function directory() {
		static $verified = array(); // Per-request cache: deny markers are verified once per root.

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return new \WP_Error( 'aiwmr_uploads_unavailable', __( 'The WordPress uploads directory is unavailable.', 'wta-ai-watermark-remover' ) );
		}
		$root = trailingslashit( $uploads['basedir'] ) . 'aiwmr-backups';
		if ( isset( $verified[ $root ] ) ) {
			return $root;
		}
		if ( ! wp_mkdir_p( $root ) ) {
			return new \WP_Error( 'aiwmr_backup_directory', __( 'The private backup directory could not be created.', 'wta-ai-watermark-remover' ) );
		}
		$markers = $this->markers();
		foreach ( $markers as $name => $contents ) {
			$marker = trailingslashit( $root ) . $name;
			if ( ! file_exists( $marker ) ) {
				$written = file_put_contents( $marker, $contents, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- One-time deny marker; WP_Filesystem is unavailable during early upload bootstrap.
				if ( false === $written ) {
					return new \WP_Error( 'aiwmr_backup_markers_unverified', __( 'The private backup directory deny markers could not be verified.', 'wta-ai-watermark-remover' ) );
				}
			}
			$stored = is_file( $marker ) && ! is_link( $marker ) ? file_get_contents( $marker ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- Verify the local deny marker before storing rollback payloads.
			if ( ! is_string( $stored ) || ! hash_equals( $contents, $stored ) ) {
				return new \WP_Error( 'aiwmr_backup_markers_unverified', __( 'The private backup directory deny markers could not be verified.', 'wta-ai-watermark-remover' ) );
			}
		}
		$verified[ $root ] = true;

		return $root;
	}

	/**
	 * Return the deny markers required for the backup directory.
	 *
	 * @return array
	 */
	private function markers() {
		return array(
			'index.php'  => "<?php\n// Silence is intentional.\n",
			'.htaccess'  => "Deny from all\n",
			'web.config' => '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
		);
	}

	/**
	 * Encrypt one file to a random backup and verify its hash.
	 *
	 * @param string $source Source path.
	 * @return array|WP_Error
	 */
	public function backup_file( $source ) {
		if ( ! is_file( $source ) || is_link( $source ) ) {
			return new \WP_Error( 'aiwmr_invalid_source', __( 'The source file is missing or symlinked.', 'wta-ai-watermark-remover' ) );
		}
		$budget = $this->validate_memory_budget( $source );
		if ( is_wp_error( $budget ) ) {
			return $budget;
		}
		$root = $this->directory();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$bytes = file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local uploads file is encrypted before it is persisted.
		if ( false === $bytes ) {
			return new \WP_Error( 'aiwmr_backup_read', __( 'The source file could not be read for backup.', 'wta-ai-watermark-remover' ) );
		}
		$payload = $this->encrypt_bytes( $bytes );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$token   = hash( 'sha256', wp_generate_uuid4() . microtime( true ) . $source );
		$backup  = trailingslashit( $root ) . $token . '.bak';
		$written = file_put_contents( $backup, $payload, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local encrypted rollback payload; WP_Filesystem is unavailable during the operation.
		if ( false === $written || strlen( $payload ) !== $written ) {
			if ( is_file( $backup ) ) {
				wp_delete_file( $backup );
			}
			return new \WP_Error( 'aiwmr_backup_copy', __( 'The source file could not be backed up.', 'wta-ai-watermark-remover' ) );
		}
		$stored   = file_get_contents( $backup ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local verification of the just-written encrypted payload.
		$verified = false === $stored ? new \WP_Error( 'aiwmr_backup_verify', 'read' ) : $this->decrypt_bytes( $stored );
		$hash     = hash( 'sha256', $bytes );
		if ( is_wp_error( $verified ) || ! hash_equals( $hash, hash( 'sha256', (string) $verified ) ) ) {
			wp_delete_file( $backup );
			return new \WP_Error( 'aiwmr_backup_verify', __( 'The backup verification failed.', 'wta-ai-watermark-remover' ) );
		}

		return array(
			'source' => $source,
			'backup' => $backup,
			'hash'   => $hash,
		);
	}

	/**
	 * Refuse a backup before reading a file that cannot fit the PHP buffer budget.
	 *
	 * The image-service preflight normally runs first, but BackupService is also
	 * used by rollback and maintenance paths, so the invariant belongs here too.
	 *
	 * @param string $source Source path.
	 * @return true|WP_Error
	 */
	private function validate_memory_budget( $source ) {
		if ( class_exists( __NAMESPACE__ . '\\ImageServiceSupport' ) ) {
			return ImageServiceSupport::validate_file_limits( array( array( 'path' => $source ) ) );
		}
		$size = filesize( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Bounded local file metadata is checked before the binary read.
		if ( false === $size || $size < 0 ) {
			return new \WP_Error( 'aiwmr_backup_size_unavailable', __( 'The source file size could not be verified before backup.', 'wta-ai-watermark-remover' ) );
		}
		$ini = function_exists( 'ini_get' ) ? trim( (string) ini_get( 'memory_limit' ) ) : '';
		if ( '' === $ini || '-1' === $ini || ! function_exists( 'memory_get_usage' ) ) {
			return true;
		}
		$unit     = strtolower( substr( $ini, -1 ) );
		$value    = (float) ( in_array( $unit, array( 'k', 'm', 'g', 't' ), true ) ? substr( $ini, 0, -1 ) : $ini );
		$factor   = array(
			'k' => 1024,
			'm' => 1024 * 1024,
			'g' => 1024 * 1024 * 1024,
			't' => 1024 * 1024 * 1024 * 1024,
		);
		$limit    = (int) max( 0, $value * ( $factor[ $unit ] ?? 1 ) );
		$reserve  = max( MB_IN_BYTES, absint( apply_filters( 'aiwmr_image_memory_reserve_bytes', 8 * MB_IN_BYTES ) ) );
		$required = (int) ceil( $size * max( 2, absint( apply_filters( 'aiwmr_image_memory_multiplier', 6 ) ) ) );
		if ( memory_get_usage( true ) + $reserve + $required <= $limit ) {
			return true;
		}

		return new \WP_Error(
			'aiwmr_backup_memory_limit',
			__( 'This file is too large for the available PHP memory budget; increase the memory limit or process a smaller file.', 'wta-ai-watermark-remover' ),
			array(
				'status'         => 413,
				'retryable'      => false,
				'memory_limit'   => $limit,
				'required_bytes' => $required,
			)
		);
	}

	/**
	 * Restore one verified backup.
	 *
	 * @param array $manifest Backup manifest.
	 * @return true|WP_Error
	 */
	public function restore_file( $manifest ) {
		if ( empty( $manifest['source'] ) || empty( $manifest['backup'] ) || ! is_file( $manifest['backup'] ) ) {
			return new \WP_Error( 'aiwmr_backup_missing', __( 'The rollback backup is missing.', 'wta-ai-watermark-remover' ) );
		}
		$backup_real = realpath( $manifest['backup'] );
		$source_real = realpath( dirname( $manifest['source'] ) );
		$root_path   = $this->directory();
		$root        = is_wp_error( $root_path ) ? false : realpath( $root_path );
		$uploads     = wp_upload_dir();
		$base        = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		if (
			! $backup_real || ! $source_real || ! $root || ! $base
			|| 0 !== strpos( $backup_real, trailingslashit( $root ) )
			|| 0 !== strpos( trailingslashit( $source_real ), trailingslashit( $base ) )
			|| is_link( $manifest['source'] ) || is_link( $manifest['backup'] )
		) {
			return new \WP_Error( 'aiwmr_restore_unsafe', __( 'The rollback paths are outside the allowed directories.', 'wta-ai-watermark-remover' ) );
		}
		$budget = $this->validate_memory_budget( $manifest['backup'] );
		if ( is_wp_error( $budget ) ) {
			return $budget;
		}
		$payload = file_get_contents( $manifest['backup'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local rollback payload read; it is decrypted only in memory after containment and memory checks.
		$bytes   = false === $payload ? false : $this->decrypt_bytes( $payload );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		if ( false === $bytes || ( isset( $manifest['hash'] ) && ! hash_equals( $manifest['hash'], hash( 'sha256', $bytes ) ) ) ) {
			return new \WP_Error( 'aiwmr_backup_changed', __( 'The rollback backup no longer matches its manifest.', 'wta-ai-watermark-remover' ) );
		}
		$directory = dirname( $manifest['backup'] );
		$tmp       = trailingslashit( $directory ) . '.restore-' . wp_generate_uuid4();
		$written   = file_put_contents( $tmp, $bytes, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- rename() keeps the restore atomic on the same filesystem; WP_Filesystem::move() may fall back to copy and lose that guarantee.
		$stored    = false === $written ? false : file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Verify the complete temporary restore payload before the atomic swap.
		if ( false === $written || strlen( $bytes ) !== $written || false === $stored || ! hash_equals( hash( 'sha256', $bytes ), hash( 'sha256', $stored ) ) || ! rename( $tmp, $manifest['source'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- Same-filesystem rename is required to keep the verified restore atomic.
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return new \WP_Error( 'aiwmr_restore_failed', __( 'The file could not be restored atomically.', 'wta-ai-watermark-remover' ) );
		}

		return true;
	}

	/**
	 * Encrypt backup bytes using a key derived from the site's WordPress salts.
	 *
	 * @param string $bytes Original file bytes.
	 * @return string|WP_Error
	 */
	private function encrypt_bytes( $bytes ) {
		$key = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . 'aiwmr-backup-v1', true );
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv         = random_bytes( 12 );
			$tag        = '';
			$ciphertext = openssl_encrypt( $bytes, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
			if ( false !== $ciphertext && 16 === strlen( $tag ) ) {
				return self::ENVELOPE . 'O' . $iv . $tag . $ciphertext;
			}
		}
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return self::ENVELOPE . 'S' . $nonce . sodium_crypto_secretbox( $bytes, $nonce, $key );
		}

		return new \WP_Error( 'aiwmr_backup_encryption_unavailable', __( 'This server has no supported backup encryption provider.', 'wta-ai-watermark-remover' ) );
	}

	/**
	 * Decrypt an encrypted payload. Legacy plaintext backups are rejected
	 * unless an operator explicitly enables the compatibility filter.
	 *
	 * @param string $payload Stored backup bytes.
	 * @return string|WP_Error
	 */
	private function decrypt_bytes( $payload ) {
		if ( self::ENVELOPE !== substr( $payload, 0, strlen( self::ENVELOPE ) ) ) {
			if ( (bool) apply_filters( 'aiwmr_allow_legacy_plaintext_backup', false ) ) {
				return $payload;
			}
			return new \WP_Error( 'aiwmr_legacy_backup_rejected', __( 'This rollback backup predates encrypted backups and was rejected.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		$key       = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . 'aiwmr-backup-v1', true );
		$algorithm = substr( $payload, strlen( self::ENVELOPE ), 1 );
		$offset    = strlen( self::ENVELOPE ) + 1;
		if ( 'O' === $algorithm && function_exists( 'openssl_decrypt' ) ) {
			$iv         = substr( $payload, $offset, 12 );
			$tag        = substr( $payload, $offset + 12, 16 );
			$ciphertext = substr( $payload, $offset + 28 );
			$plaintext  = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '' );
			if ( false !== $plaintext ) {
				return $plaintext;
			}
		}
		if ( 'S' === $algorithm && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$nonce      = substr( $payload, $offset, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = substr( $payload, $offset + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plaintext  = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );
			if ( false !== $plaintext ) {
				return $plaintext;
			}
		}

		return new \WP_Error( 'aiwmr_backup_decrypt_failed', __( 'The rollback backup could not be decrypted with this site key.', 'wta-ai-watermark-remover' ) );
	}

	/**
	 * Remove a bounded sample of old, unreferenced backup files.
	 *
	 * Never infer ownership from age alone. Unknown filenames and symlinks
	 * are preserved. A partial result is not a complete directory inventory.
	 *
	 * @param Repository $repository Authoritative operation reference reader.
	 * @param int        $limit Maximum directory entries examined.
	 * @return array|\WP_Error
	 */
	public function reconcile_backups( $repository, $limit = 100 ) {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return new \WP_Error( 'aiwmr_uploads_unavailable', __( 'The WordPress uploads directory is unavailable.', 'wta-ai-watermark-remover' ) );
		}
		$root   = trailingslashit( $uploads['basedir'] ) . 'aiwmr-backups';
		$result = array(
			'examined' => 0,
			'deleted'  => 0,
			'partial'  => false,
		);
		if ( is_link( $root ) ) {
			return new \WP_Error( 'aiwmr_backup_unsafe', __( 'The backup directory must not be symlinked.', 'wta-ai-watermark-remover' ) );
		}
		if ( ! file_exists( $root ) ) {
			return $result;
		}
		$base = realpath( $uploads['basedir'] );
		$real = realpath( $root );
		if ( ! $base || ! $real || dirname( $real ) !== $base || ! is_dir( $real ) || ! is_readable( $real ) ) {
			return new \WP_Error( 'aiwmr_backup_unsafe', __( 'The backup directory could not be verified.', 'wta-ai-watermark-remover' ) );
		}
		$limit    = max( 1, min( 100, absint( $limit ) ) );
		$cutoff   = time() - 30 * DAY_IN_SECONDS;
		$deadline = microtime( true ) + 2;
		$cursor   = get_option( 'aiwmr_orphan_scan_cursor', array() );
		$offset   = is_array( $cursor ) && ( $cursor['root'] ?? '' ) === $real ? absint( $cursor['offset'] ?? 0 ) : 0;
		$position = 0;
		try {
			$iterator = new \DirectoryIterator( $real );
			if ( $offset > 0 ) {
				try {
					$iterator->seek( $offset );
				} catch ( \OutOfBoundsException $error ) {
					$iterator->rewind();
				}
			}
			while ( $iterator->valid() ) {
				$entry    = $iterator->getFileInfo();
				$position = $iterator->key();
				if ( $iterator->isDot() ) {
					$iterator->next();
					continue;
				}
				if ( $result['examined'] >= $limit || microtime( true ) >= $deadline ) {
					$result['partial'] = true;
					break;
				}
				$iterator->next();
				++$position;
				++$result['examined'];
				$name = $entry->getFilename();
				if ( ! preg_match( '/^(?:[a-f0-9]{64}\.bak|\.restore-[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$/D', $name ) || $entry->isLink() || ! $entry->isFile() || $entry->getMTime() >= $cutoff ) {
					continue;
				}
				$referenced = $repository->backup_is_referenced( $name );
				if ( is_wp_error( $referenced ) ) {
					return $referenced;
				}
				if ( false !== $referenced || microtime( true ) >= $deadline ) {
					$result['partial'] = $result['partial'] || microtime( true ) >= $deadline;
					continue;
				}
				$path = $entry->getPathname();
				clearstatcache( true, $path );
				$mtime = filemtime( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Recheck local age immediately before deletion.
				if ( is_link( $root ) || realpath( $root ) !== $real || is_link( $path ) || ! is_file( $path ) || false === $mtime || $mtime >= $cutoff ) {
					continue;
				}
				wp_delete_file( $path );
				clearstatcache( true, $path );
				if ( file_exists( $path ) ) {
					$result['partial'] = true;
				} else {
					++$result['deleted'];
				}
			}
			update_option(
				'aiwmr_orphan_scan_cursor',
				array(
					'root'   => $real,
					'offset' => $iterator->valid() ? $position : 0,
				),
				false
			);
		} catch ( \RuntimeException $error ) {
			return new \WP_Error( 'aiwmr_backup_inventory_failed', __( 'The backup inventory could not be completed.', 'wta-ai-watermark-remover' ) );
		}
		return $result;
	}

	/**
	 * Delete one expired backup after revalidating containment.
	 *
	 * @param array $manifest Manifest.
	 * @return true|WP_Error
	 */
	public function delete_manifest( $manifest ) {
		if ( empty( $manifest['backup'] ) || ! is_string( $manifest['backup'] ) ) {
			return new \WP_Error( 'aiwmr_backup_manifest_invalid', __( 'The backup manifest has no usable path.', 'wta-ai-watermark-remover' ) );
		}
		$path = $manifest['backup'];
		if ( ! is_link( $path ) && ! file_exists( $path ) ) {
			return true;
		}
		$root   = $this->directory();
		$root_r = is_wp_error( $root ) ? false : realpath( $root );
		$file_r = is_link( $path ) ? false : realpath( $path );
		if (
			! $root_r || ! $file_r
			|| 0 !== strpos( trailingslashit( $file_r ), trailingslashit( $root_r ) )
			|| ! is_file( $file_r )
		) {
			return new \WP_Error( 'aiwmr_backup_unsafe', __( 'The backup path is outside the allowed directory.', 'wta-ai-watermark-remover' ) );
		}
		wp_delete_file( $file_r );
		if ( is_file( $file_r ) ) {
			return new \WP_Error( 'aiwmr_backup_delete_failed', __( 'The backup file could not be deleted.', 'wta-ai-watermark-remover' ) );
		}

		return true;
	}
}
