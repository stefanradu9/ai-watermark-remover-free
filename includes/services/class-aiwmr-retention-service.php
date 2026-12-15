<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Bounded backup retention cleanup.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes expired backups and their operation rows.
 */
final class RetentionService {
	/**
	 * Repository dependency.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Backup service dependency.
	 *
	 * @var BackupService
	 */
	private $backup;

	/**
	 * Wire dependencies.
	 *
	 * @param Repository $repository Repository.
	 */
	public function __construct( $repository ) {
		$this->repository = $repository;
		$this->backup     = new BackupService();
	}

	/**
	 * Delete expired backup files and then their operation rows.
	 *
	 * An operation is deleted only after all of its backup files were
	 * removed; otherwise it is flagged `orphaned_backup` and retried on a
	 * later bounded run so no row is dropped while files remain on disk.
	 *
	 * @param int $limit Maximum operations.
	 * @return int
	 */
	public function cleanup( $limit = 25 ) {
		$limit     = max( 1, min( 100, absint( $limit ) ) );
		$budget    = max( 0, absint( apply_filters( 'aiwmr_retention_time_budget', 5 ) ) );
		$deadline  = microtime( true ) + $budget;
		$count     = 0;
		$processed = 0;

		// Reserve a small independent file budget so operation backlog cannot
		// starve untracked backups. Missing reference readers fail closed.
		if ( method_exists( $this->repository, 'backup_is_referenced' ) ) {
			$orphans = $this->backup->reconcile_backups( $this->repository, min( 10, $limit ) );
			if ( ! is_wp_error( $orphans ) ) {
				$count += $orphans['deleted'];
			}
		}

		while ( $processed < $limit ) {
			$before         = $count;
			$pass_processed = 0;
			$remaining      = $limit - $processed;
			$count         += $this->reconcile_abandoned( $remaining, $pass_processed );
			$processed     += $pass_processed;
			$remaining      = $limit - $processed;

			if ( $remaining > 0 ) {
				$expired = $this->repository->expired_operations( $remaining );
				if ( ! is_wp_error( $expired ) ) {
					$expired_result = $this->cleanup_expired( (array) $expired );
					$count         += $expired_result['deleted'];
					$processed     += $expired_result['processed'];
				}
			}

			$remaining = $limit - $processed;
			if ( $remaining > 0 ) {
				$pruned     = absint( $this->repository->prune_completed_runs( 90, $remaining ) );
				$count     += $pruned;
				$processed += $pruned;
			}

			$remaining = $limit - $processed;
			if ( $remaining > 0 && method_exists( $this->repository, 'prune_manual_results' ) ) {
				$manual = $this->repository->prune_manual_results( 90, $remaining );
				if ( ! is_wp_error( $manual ) ) {
					$count     += absint( $manual );
					$processed += absint( $manual );
				}
			}

			if ( $count === $before || microtime( true ) >= $deadline ) {
				break;
			}
		}

		// Expired object-lock options from crashed operations are swept in one bounded batch.
		if ( method_exists( $this->repository, 'prune_expired_locks' ) ) {
			$count += absint( $this->repository->prune_expired_locks( 100 ) );
		}

		return $count;
	}

	/**
	 * Whether at least one bounded sweep category still has eligible work.
	 *
	 * Mirrors the four retention passes in cleanup(): abandoned started
	 * operations, expired operations, old run history, and old manual
	 * results. Used to decide whether the daily event needs a continuation.
	 *
	 * @return bool
	 */
	public function has_pending_work() {
		if ( $this->repository->has_abandoned_operations() ) {
			return true;
		}
		if ( $this->repository->has_expired_operations() ) {
			return true;
		}
		if ( $this->repository->has_prunable_runs( 90 ) ) {
			return true;
		}

		return method_exists( $this->repository, 'has_prunable_manual_results' ) && $this->repository->has_prunable_manual_results( 90 );
	}

	/**
	 * Delete one bounded batch of expired operations.
	 *
	 * @param array $operations Expired operation rows.
	 * @return array{deleted:int,processed:int}
	 */
	private function cleanup_expired( $operations ) {
		$deleted   = 0;
		$processed = 0;
		foreach ( $operations as $operation ) {
			++$processed;
			$manifest = json_decode( (string) ( $operation['backup_manifest'] ?? '' ), true );
			$entries  = is_array( $manifest ) ? array_values( array_filter( $manifest, 'is_array' ) ) : array();

			if ( empty( $entries ) ) {
				if ( $this->repository->delete_operation( $operation['id'] ) ) {
					++$deleted;
				}
				continue;
			}

			$all_deleted = true;
			foreach ( $entries as $entry ) {
				if ( true !== $this->backup->delete_manifest( $entry ) ) {
					$all_deleted = false;
				}
			}

			if ( $all_deleted && $this->repository->delete_operation( $operation['id'] ) ) {
				++$deleted;
			} elseif ( ! $all_deleted ) {
				$this->repository->update_operation( $operation['id'], array( 'error_code' => 'orphaned_backup' ) );
			}
		}
		return array(
			'deleted'   => $deleted,
			'processed' => $processed,
		);
	}

	/**
	 * Reconcile operations abandoned in started state after a worker crash.
	 *
	 * @param int      $limit Maximum operations.
	 * @param int|null $processed Number of rows examined, by reference.
	 * @return int
	 */
	public function reconcile_abandoned( $limit = 25, &$processed = null ) {
		$count = 0;
		$rows  = $this->repository->abandoned_operations( max( 1, min( 100, absint( $limit ) ) ) );
		if ( is_wp_error( $rows ) ) {
			if ( null !== $processed ) {
				$processed = 0;
			}
			return 0;
		}
		foreach ( (array) $rows as $operation ) {
			if ( null !== $processed ) {
				++$processed;
			}
			$type       = sanitize_key( $operation['object_type'] ?? '' );
			$error_code = 'image' === $type ? $this->reconcile_image( $operation ) : $this->reconcile_text( $operation );
			if ( $this->repository->update_operation(
				$operation['id'],
				array(
					'status'     => 'failed',
					'error_code' => $error_code,
				)
			) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Restore a text operation from its owned revision and verify its hash.
	 *
	 * @param array $operation Operation row.
	 * @return string
	 */
	private function reconcile_text( $operation ) {
		$type     = sanitize_key( $operation['object_type'] ?? '' );
		$revision = ! empty( $operation['revision_id'] ) ? wp_get_post_revision( absint( $operation['revision_id'] ) ) : false;
		$post     = get_post( absint( $operation['object_id'] ) );
		$before   = (string) ( $operation['before_hash'] ?? '' );
		$after    = (string) ( $operation['after_hash'] ?? '' );
		if ( ! $type || 'image' === $type || ! preg_match( '/^[a-f0-9]{64}$/', $before ) || ! preg_match( '/^[a-f0-9]{64}$/', $after ) || ! $revision || ! $post || in_array( $post->post_status ?? '', array( 'trash', 'auto-draft' ), true ) || 'revision' !== $revision->post_type || absint( $revision->post_parent ) !== absint( $post->ID ) || (string) $post->post_type !== $type ) {
			return 'recovery_conflict';
		}
		// The original text with cleaned Elementor data is a crash between the two writes.
		$elementor = new ElementorText();
		$current   = hash( 'sha256', (string) $post->post_content );
		$touched   = ! $elementor->changed_since( $post->ID, $revision->ID );
		if ( ! hash_equals( $after, $current ) && ! ( $touched && hash_equals( $before, $current ) ) ) {
			return 'recovery_conflict';
		}
		if ( $touched && ! $elementor->restore( $post->ID, $revision->ID ) ) {
			return 'recovery_restore_failed';
		}
		$restored = wp_update_post(
			wp_slash(
				array(
					'ID'           => absint( $post->ID ),
					'post_content' => (string) $revision->post_content,
				)
			),
			true
		);
		if ( is_wp_error( $restored ) || ! $restored ) {
			return 'recovery_restore_failed';
		}
		$restored = get_post( absint( $operation['object_id'] ) );
		return $restored && hash_equals( $before, hash( 'sha256', (string) $restored->post_content ) ) ? 'abandoned_reconciled' : 'recovery_restore_failed';
	}

	/**
	 * Restore image backups only after every live file matches its expected cleaned hash.
	 *
	 * @param array $operation Operation row.
	 * @return string
	 */
	private function reconcile_image( $operation ) {
		$manifest = json_decode( (string) ( $operation['backup_manifest'] ?? '' ), true );
		if ( ! is_array( $manifest ) || empty( $manifest ) ) {
			return 'recovery_conflict';
		}
		$uploads = wp_upload_dir();
		$base    = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		if ( ! $base ) {
			return 'recovery_conflict';
		}
		foreach ( $manifest as $entry ) {
			$source = $entry['source'] ?? '';
			$after  = (string) ( $entry['after_hash'] ?? '' );
			$real   = is_string( $source ) ? realpath( $source ) : false;
			if ( ! preg_match( '/^[a-f0-9]{64}$/', $after ) || ! $real || is_link( $source ) || ! is_file( $real ) || 0 !== strpos( $real, trailingslashit( $base ) ) ) {
				return 'recovery_conflict';
			}
			$current = hash_file( 'sha256', $real );
			if ( false === $current || ! hash_equals( $after, $current ) ) {
				return 'recovery_conflict';
			}
		}
		$failed = false;
		foreach ( $manifest as $entry ) {
			if ( is_wp_error( $this->backup->restore_file( $entry ) ) ) {
				$failed = true;
			}
		}
		return $failed ? 'recovery_restore_failed' : 'abandoned_reconciled';
	}
}
