<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Semantic validation at the WordPress request boundary.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates request objects and modes at the boundary.
 */
final class Validator {
	/**
	 * Validate an object ID and type.
	 *
	 * @param string $type Object type.
	 * @param int    $object_id Object ID.
	 * @return WP_Post|WP_Error
	 */
	public static function object( $type, $object_id ) {
		$type      = sanitize_key( $type );
		$object_id = absint( $object_id );
		if ( ! in_array( $type, array( 'post', 'page', 'image' ), true ) || ! $object_id ) {
			return new \WP_Error( 'aiwmr_invalid_object', __( 'The requested object is invalid.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		$post = get_post( $object_id );
		if ( ! $post ) {
			return new \WP_Error( 'aiwmr_not_found', __( 'The requested object was not found.', 'wta-ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return new \WP_Error( 'aiwmr_unsupported_status', __( 'Trashed and auto-draft objects are not supported.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		if ( 'image' === $type ) {
			if ( 'attachment' !== $post->post_type || ! in_array( get_post_mime_type( $object_id ), array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
				return new \WP_Error( 'aiwmr_unsupported_object', __( 'Only JPEG, PNG, and WebP attachments are supported in Free.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
			}
		} elseif ( $post->post_type !== $type ) {
			return new \WP_Error( 'aiwmr_type_mismatch', __( 'The object type does not match the requested post.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}

		return $post;
	}

	/**
	 * Validate cleaning mode.
	 *
	 * @param string $mode Mode.
	 * @return string|WP_Error
	 */
	public static function mode( $mode ) {
		$mode = sanitize_key( $mode );
		return in_array( $mode, array( 'ai-only', 'strip-all' ), true ) ? $mode : new \WP_Error( 'aiwmr_invalid_mode', __( 'Choose AI-only or removable metadata.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
	}

	/**
	 * Require the site administrator capability used by Free 0.1.0.
	 *
	 * @return true|WP_Error
	 */
	public static function administrator() {
		return current_user_can( 'manage_options' ) ? true : new \WP_Error( 'aiwmr_forbidden', __( 'Administrator permission is required.', 'wta-ai-watermark-remover' ), array( 'status' => 403 ) );
	}

	/**
	 * Require the administrator role plus capability for one object.
	 *
	 * Status reads are private technical data, so they use the same object
	 * capability as mutations. This keeps editor and media details scoped to an
	 * object the current user can edit while retaining the Free admin boundary.
	 *
	 * @param string $type      Object type.
	 * @param int    $object_id Object ID.
	 * @return true|WP_Error
	 */
	public static function object_permission( $type, $object_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'aiwmr_forbidden', __( 'Administrator permission is required.', 'wta-ai-watermark-remover' ), array( 'status' => 403 ) );
		}
		$object = self::object( $type, $object_id );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		if ( ! current_user_can( 'edit_post', absint( $object_id ) ) ) {
			return new \WP_Error( 'aiwmr_object_forbidden', __( 'You do not have permission to access this object.', 'wta-ai-watermark-remover' ), array( 'status' => 403 ) );
		}
		return true;
	}
}
