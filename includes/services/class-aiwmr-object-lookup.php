<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Title search for the admin object pickers.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds posts, pages, other post types and images by title or ID for the pickers.
 */
final class ObjectLookup {
	/**
	 * Image MIME types the scanners support.
	 */
	const IMAGE_MIMES = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Return the objects of one type whose title or ID matches, limited to what the user can edit.
	 *
	 * @param string $type   Post type, or image.
	 * @param string $search Title words or an ID.
	 * @param int    $limit  Maximum rows.
	 * @return array<int, array{id:int, title:string}>
	 */
	public static function search( $type, $search = '', $limit = 20 ) {
		$type   = sanitize_key( $type );
		$search = trim( sanitize_text_field( (string) $search ) );
		$args   = array(
			'posts_per_page' => max( 1, min( 50, absint( $limit ) ) ),
			'orderby'        => 'modified',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		if ( 'image' === $type ) {
			$args['post_type']      = 'attachment';
			$args['post_status']    = array( 'inherit', 'private' );
			$args['post_mime_type'] = self::IMAGE_MIMES;
		} elseif ( post_type_exists( $type ) ) {
			$args['post_type']   = $type;
			$args['post_status'] = array( 'publish', 'future', 'draft', 'pending', 'private' );
		} else {
			return array();
		}
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$ids = array_map( 'absint', (array) get_posts( $args ) );
		if ( ctype_digit( $search ) && self::matches_type( absint( $search ), $type ) ) {
			array_unshift( $ids, absint( $search ) );
		}

		$items = array();
		foreach ( array_unique( $ids ) as $id ) {
			if ( $id && current_user_can( 'edit_post', $id ) ) {
				$items[] = array(
					'id'    => $id,
					'title' => self::title( $id ),
				);
			}
		}
		return $items;
	}

	/**
	 * Return a readable title for an object.
	 *
	 * @param int $id Post or attachment ID.
	 * @return string
	 */
	public static function title( $id ) {
		$title = wp_strip_all_tags( (string) get_the_title( absint( $id ) ) );
		return '' !== trim( $title ) ? $title : __( '(no title)', 'wta-ai-watermark-remover' );
	}

	/**
	 * Whether an ID typed in the search box belongs to the chosen type.
	 *
	 * @param int    $id   Object ID.
	 * @param string $type Post type, or image.
	 * @return bool
	 */
	private static function matches_type( $id, $type ) {
		$post = $id ? get_post( $id ) : null;
		if ( ! $post ) {
			return false;
		}
		if ( 'image' === $type ) {
			return 'attachment' === $post->post_type && in_array( $post->post_mime_type, self::IMAGE_MIMES, true );
		}
		return $type === $post->post_type;
	}
}
