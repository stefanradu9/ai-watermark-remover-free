<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Text that Elementor keeps outside post_content.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, cleans, backs up, and restores the Elementor document of a post.
 *
 * The document is JSON in post meta. Only the string values that hold a
 * confirmed carrier are rewritten; every other byte stays as Elementor saved it.
 */
final class ElementorText {
	const DATA_KEY   = '_elementor_data';
	const BACKUP_KEY = '_aiwmr_elementor_backup';

	/**
	 * Cleaner dependency.
	 *
	 * @var TextCleaner|null
	 */
	private $cleaner;

	/**
	 * Wire dependencies.
	 *
	 * @param TextCleaner|null $cleaner Cleaner; restoring does not need one.
	 */
	public function __construct( $cleaner = null ) {
		$this->cleaner = $cleaner;
	}

	/**
	 * Clean the stored document in memory, without saving it.
	 *
	 * @param int $post_id Post ID.
	 * @return array{before:string,after:string,changed:bool,count:int}|WP_Error
	 */
	public function clean( $post_id ) {
		$before = 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ? $this->read( $post_id ) : '';
		$after  = $before;
		$count  = 0;
		// Elementor escapes non-ASCII text, so a carrier is normally stored as ​ or ﻿.
		if ( preg_match( '/\\\\u(?:200b|feff)|\xE2\x80\x8B|\xEF\xBB\xBF/i', $before ) && null !== json_decode( $before ) ) {
			// Matches whole JSON strings; a string followed by a colon is a key and is left alone.
			$after = preg_replace_callback(
				'/"(?:[^"\\\\]++|\\\\.)*+"(\s*+:)?/s',
				function ( $token ) use ( &$count ) {
					$text = isset( $token[1] ) ? null : json_decode( $token[0] );
					if ( ! is_string( $text ) ) {
						return $token[0];
					}
					$cleaned = $this->cleaner->clean( $text );
					$encoded = $cleaned['changed'] ? wp_json_encode( $cleaned['cleaned'] ) : false;
					if ( false === $encoded ) {
						return $token[0];
					}
					foreach ( $cleaned['before_report']['findings'] as $finding ) {
						$count += 'confirmed' === $finding['confidence'] ? $finding['count'] : 0;
					}
					return $encoded;
				},
				$before
			);
			if ( null === $after || null === json_decode( $after ) ) {
				return new \WP_Error( 'aiwmr_elementor_unreadable', __( 'The Elementor content of this item could not be read.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
			}
		}
		return array(
			'before'  => $before,
			'after'   => $after,
			'changed' => $after !== $before,
			'count'   => $count,
		);
	}

	/**
	 * Keep the original document on the revision that anchors the rollback.
	 *
	 * @param int   $revision_id Revision ID.
	 * @param array $document    Result of clean().
	 * @return bool
	 */
	public function backup( $revision_id, $document ) {
		$backup = array(
			'data'       => $document['before'],
			'after_hash' => hash( 'sha256', $document['after'] ),
		);
		// update_post_meta() would write to the parent post instead of the revision.
		update_metadata( 'post', $revision_id, self::BACKUP_KEY, wp_slash( $backup ) );
		wp_cache_delete( $revision_id, 'post_meta' );
		return get_post_meta( $revision_id, self::BACKUP_KEY, true ) === $backup;
	}

	/**
	 * Whether the document changed after the clean that this revision anchors.
	 *
	 * @param int $post_id     Post ID.
	 * @param int $revision_id Revision ID.
	 * @return bool
	 */
	public function changed_since( $post_id, $revision_id ) {
		$backup = get_post_meta( $revision_id, self::BACKUP_KEY, true );
		return is_array( $backup ) && hash( 'sha256', $this->read( $post_id ) ) !== $backup['after_hash'];
	}

	/**
	 * Put the original document back when the revision holds one.
	 *
	 * @param int $post_id     Post ID.
	 * @param int $revision_id Revision ID.
	 * @return bool
	 */
	public function restore( $post_id, $revision_id ) {
		$backup = get_post_meta( $revision_id, self::BACKUP_KEY, true );
		return ! is_array( $backup ) || $this->write( $post_id, (string) $backup['data'] );
	}

	/**
	 * Read the stored document.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function read( $post_id ) {
		wp_cache_delete( $post_id, 'post_meta' );
		$data = get_post_meta( $post_id, self::DATA_KEY, true );
		return is_string( $data ) ? $data : '';
	}

	/**
	 * Save the document and verify the stored bytes.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $data    Document JSON.
	 * @return bool
	 */
	public function write( $post_id, $data ) {
		update_post_meta( $post_id, self::DATA_KEY, wp_slash( $data ) );
		// Elementor can serve the old text from its rendered copy of the elements.
		delete_post_meta( $post_id, '_elementor_element_cache' );
		return $this->read( $post_id ) === $data;
	}
}
