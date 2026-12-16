<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Contextual editor and media controls for the Free plugin.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds Scan and Clean buttons to the post editor and to image details. Rendering never invokes a scanner or mutates data.
 */
final class ContextUi {
	/**
	 * Status reader.
	 *
	 * @var StatusService
	 */
	private $status;

	/**
	 * Wire the status reader.
	 *
	 * @param StatusService $status Status service.
	 */
	public function __construct( $status ) {
		$this->status = $status;
	}

	/**
	 * Register contextual hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_boxes' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'attachment_fields_to_edit' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Register metaboxes only on supported edit screens.
	 *
	 * @param string       $post_type Current post type supplied by WordPress.
	 * @param WP_Post|null $post      Current post, including the auto-draft used by post-new.php.
	 * @return void
	 */
	public function register_meta_boxes( $post_type = '', $post = null ) {
		$screen = $this->current_screen();
		if ( ! $screen || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$current_type = sanitize_key( $post_type ? $post_type : ( $screen->post_type ?? '' ) );
		$post_id      = is_object( $post ) ? absint( $post->ID ?? 0 ) : absint( get_the_ID() );

		if ( in_array( $current_type, array( 'post', 'page' ), true ) && $post_id && current_user_can( 'edit_post', $post_id ) ) {
			add_meta_box(
				'aiwmr-context-editor',
				__( 'WTA – AI Watermark Remover', 'wta-ai-watermark-remover' ),
				array( $this, 'render_editor' ),
				$current_type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Add the contextual panel to Media Library attachment details.
	 *
	 * @param array   $form_fields Existing attachment fields.
	 * @param WP_Post $post         Attachment post.
	 * @return array
	 */
	public function attachment_fields_to_edit( $form_fields, $post ) {
		if ( ! is_object( $post ) || 'attachment' !== ( $post->post_type ?? '' ) || ! $this->supported_attachment( $post->ID ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $form_fields;
		}

		$form_fields['aiwmr_context'] = array(
			'label'        => __( 'WTA – AI Watermark Remover', 'wta-ai-watermark-remover' ),
			'input'        => 'html',
			'html'         => $this->panel( 'image', absint( $post->ID ) ),
			'show_in_edit' => true,
		);

		return $form_fields;
	}

	/**
	 * Enqueue contextual assets only on editor and attachment surfaces.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function assets( $hook ) {
		$screen = $this->current_screen();
		if ( ! $screen || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$post_type = $screen->post_type ?? '';
		$is_editor = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && in_array( $post_type, array( 'post', 'page' ), true );
		$is_media  = 'upload.php' === $hook || ( 'post.php' === $hook && 'attachment' === $post_type );
		if ( ! $is_editor && ! $is_media ) {
			return;
		}

		wp_enqueue_style( 'aiwmr-context', AIWMR_URL . 'assets/admin.css', array(), AIWMR_VERSION );
		wp_enqueue_script( 'aiwmr-context', AIWMR_URL . 'assets/context-panel.js', array(), AIWMR_VERSION, true );
		wp_localize_script(
			'aiwmr-context',
			'AIWMRContext',
			array(
				'restUrl' => esc_url_raw( rest_url( 'aiwmr/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'clean'      => __( 'Clean and back up', 'wta-ai-watermark-remover' ),
					'undo'       => __( 'Undo', 'wta-ai-watermark-remover' ),
					'nothing'    => __( 'Nothing to clean.', 'wta-ai-watermark-remover' ),
					'foundText'  => __( 'Hidden watermark found. Use Clean and back up to remove it.', 'wta-ai-watermark-remover' ),
					'foundImage' => __( 'AI metadata found. Use Clean and back up to remove it.', 'wta-ai-watermark-remover' ),
					'unread'     => __( 'Some files of this image could not be read.', 'wta-ai-watermark-remover' ),
					'cleaned'    => __( 'Cleaned.', 'wta-ai-watermark-remover' ),
					'restored'   => __( 'Original restored.', 'wta-ai-watermark-remover' ),
					'busy'       => __( 'A clean is already running. Try again in a moment.', 'wta-ai-watermark-remover' ),
					'failed'     => __( 'The action failed. Try again.', 'wta-ai-watermark-remover' ),
					'saveFirst'  => __( 'Save your changes first.', 'wta-ai-watermark-remover' ),
				),
			)
		);
	}

	/**
	 * Render the post/page metabox.
	 *
	 * @param WP_Post $post Current post.
	 * @return void
	 */
	public function render_editor( $post ) {
		$type = 'page' === ( $post->post_type ?? '' ) ? 'page' : 'post';
		echo wp_kses_post( $this->panel( $type, absint( $post->ID ?? 0 ), $this->undo_operation( $type, $post ) ) );
	}

	/**
	 * Build the panel: Scan, Clean (or Undo right after a clean) and one message line.
	 *
	 * @param string $type      Object type.
	 * @param int    $id        Object ID.
	 * @param int    $operation Operation the second button undoes, 0 to clean.
	 * @return string
	 */
	private function panel( $type, $id, $operation = 0 ) {
		$html  = '<div class="aiwmr-context" data-aiwmr-type="' . esc_attr( $type ) . '" data-aiwmr-object-id="' . absint( $id ) . '" data-aiwmr-operation-id="' . absint( $operation ) . '">';
		$html .= '<div class="aiwmr-context__actions">';
		$html .= '<button type="button" class="button button-primary" data-aiwmr-action="scan">' . esc_html__( 'Scan', 'wta-ai-watermark-remover' ) . '</button> ';
		$html .= '<button type="button" class="button" data-aiwmr-action="clean">' . ( $operation ? esc_html__( 'Undo', 'wta-ai-watermark-remover' ) : esc_html__( 'Clean and back up', 'wta-ai-watermark-remover' ) ) . '</button>';
		$html .= '</div>';
		$html .= '<p class="aiwmr-context__message" data-aiwmr-role="message" role="status">' . ( $operation ? esc_html__( 'Cleaned.', 'wta-ai-watermark-remover' ) : '' ) . '</p>';
		$html .= '</div>';
		return $html;
	}

	/**
	 * Find the clean that produced the saved text, so it can be undone.
	 *
	 * @param string  $type Object type.
	 * @param WP_Post $post Current post.
	 * @return int Operation ID, or 0 when the text changed since or was never cleaned.
	 */
	private function undo_operation( $type, $post ) {
		$state     = $this->status->for_object( $type, absint( $post->ID ?? 0 ), false );
		$operation = is_array( $state ) ? $state['rollback_operation'] : null;
		return $operation && hash( 'sha256', (string) $post->post_content ) === $operation['after_hash'] ? absint( $operation['id'] ) : 0;
	}

	/**
	 * Return the current admin screen when available.
	 *
	 * @return object|null
	 */
	private function current_screen() {
		return function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	}

	/**
	 * Keep the contextual image UI on Free-supported formats.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function supported_attachment( $attachment_id ) {
		if ( ! function_exists( 'get_post_mime_type' ) ) {
			return true;
		}
		return in_array( get_post_mime_type( absint( $attachment_id ) ), array( 'image/jpeg', 'image/png', 'image/webp' ), true );
	}
}
