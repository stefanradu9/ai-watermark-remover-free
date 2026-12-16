<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Admin-only lookups that fill the object and operation pickers.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets administrators pick objects and operations by name instead of typing IDs.
 */
trait RestLookupRoutes {
	/**
	 * Register the picker routes.
	 *
	 * @param callable $permission Administrator permission callback.
	 * @return void
	 */
	private function register_lookup_routes( $permission ) {
		register_rest_route(
			'aiwmr/v1',
			'/lookup/objects',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'lookup_objects' ),
				'permission_callback' => $permission,
				'args'                => array(
					'type'   => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => static function ( $value ) {
							return in_array( $value, array( 'post', 'page', 'image' ), true );
						},
					),
					'search' => array(
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/lookup/operations',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'lookup_operations' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Return matching posts, pages or images with their titles.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function lookup_objects( WP_REST_Request $request ) {
		return rest_ensure_response( ObjectLookup::search( $request['type'], $request['search'] ) );
	}

	/**
	 * Return the operations that can still be rolled back, with the object title.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function lookup_operations() {
		$rows = $this->repository->recent_operations( 50 );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$items = array();
		foreach ( $rows as $row ) {
			$object_id = absint( $row['object_id'] ?? 0 );
			$items[]   = array(
				'id'          => absint( $row['id'] ?? 0 ),
				'object_type' => sanitize_key( $row['object_type'] ?? '' ),
				'object_id'   => $object_id,
				'title'       => ObjectLookup::title( $object_id ),
				'mode'        => sanitize_key( $row['mode'] ?? '' ),
				'date'        => get_date_from_gmt( (string) ( $row['created_at'] ?? '' ), 'Y-m-d H:i' ),
				'by'          => $this->operation_actor( absint( $row['actor_id'] ?? 0 ) ),
			);
		}
		return rest_ensure_response( $items );
	}

	/** Display name of the user who ran an operation, so a clean is never mistaken for an unexplained one.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function operation_actor( $user_id ) {
		$user = $user_id ? get_userdata( $user_id ) : false;
		return $user ? (string) $user->display_name : __( 'unknown user', 'wta-ai-watermark-remover' );
	}
}
