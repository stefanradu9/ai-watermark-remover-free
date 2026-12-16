<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Small admin surface for Free 0.1.0.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the tools page and its assets.
 */
final class Admin {
	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Register the tools page.
	 *
	 * @return void
	 */
	public function menu() {
		add_management_page( __( 'WTA – AI Watermark Remover', 'wta-ai-watermark-remover' ), __( 'WTA – AI Watermark Remover', 'wta-ai-watermark-remover' ), 'manage_options', 'ai-watermark-remover', array( $this, 'render' ) );
	}

	/**
	 * Enqueue page assets.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( 'tools_page_ai-watermark-remover' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'aiwmr-picker', AIWMR_URL . 'assets/admin-picker.css', array(), AIWMR_VERSION );
		wp_enqueue_style( 'aiwmr-admin', AIWMR_URL . 'assets/admin.css', array( 'aiwmr-picker' ), AIWMR_VERSION );
		wp_enqueue_script( 'aiwmr-picker', AIWMR_URL . 'assets/admin-picker.js', array(), AIWMR_VERSION, true );
		wp_enqueue_script( 'aiwmr-result', AIWMR_URL . 'assets/admin-result.js', array(), AIWMR_VERSION, true );
		wp_enqueue_script( 'aiwmr-batch', AIWMR_URL . 'assets/admin-batch.js', array(), AIWMR_VERSION, true );
		wp_enqueue_script( 'aiwmr-admin', AIWMR_URL . 'assets/admin.js', array( 'aiwmr-picker', 'aiwmr-result', 'aiwmr-batch' ), AIWMR_VERSION, true );
		wp_localize_script(
			'aiwmr-admin',
			'AIWMRAdmin',
			array(
				'restUrl' => esc_url_raw( rest_url( 'aiwmr/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					/* translators: 1: items checked, 2: items in total, 3: content type such as "Posts and pages". */
					'batchRunning'    => __( 'Scanning %3$s: %1$d of %2$d checked.', 'wta-ai-watermark-remover' ),
					/* translators: 1: items checked, 2: items in total, 3: content type such as "Posts and pages". */
					'batchPaused'     => __( 'Unfinished scan of %3$s: %1$d of %2$d checked. Scan all continues it.', 'wta-ai-watermark-remover' ),
					/* translators: 1: items checked, 3: content type such as "Posts and pages". */
					'batchDone'       => __( 'Scan of %3$s complete: %1$d checked.', 'wta-ai-watermark-remover' ),
					/* translators: %1$d: number of items. */
					'batchUnread'     => __( 'Could not be read: %1$d.', 'wta-ai-watermark-remover' ),
					'batchNone'       => __( 'Not scanned yet. Scan all checks every item of this type.', 'wta-ai-watermark-remover' ),
					'batchStopping'   => __( 'Stopping after the current group of 10…', 'wta-ai-watermark-remover' ),
					'batchFailed'     => __( 'The scan stopped because of an error. Scan all retries from where it stopped.', 'wta-ai-watermark-remover' ),
					/* translators: %1$d: number of items. */
					'batchFound'      => __( 'Hidden watermarks found (%1$d)', 'wta-ai-watermark-remover' ),
					'batchMore'       => __( 'Only the first 200 items are listed.', 'wta-ai-watermark-remover' ),
					'nothing'         => __( 'Nothing to clean.', 'wta-ai-watermark-remover' ),
					'foundText'       => __( 'Hidden watermark found. Use Clean and back up to remove it.', 'wta-ai-watermark-remover' ),
					'foundImage'      => __( 'AI metadata found. Use Clean and back up to remove it.', 'wta-ai-watermark-remover' ),
					'unread'          => __( 'Some files of this image could not be read.', 'wta-ai-watermark-remover' ),
					'cleaned'         => __( 'Cleaned.', 'wta-ai-watermark-remover' ),
					'cardCleaned'     => __( 'Cleaned. The original is kept for 30 days: use Rollback to bring it back.', 'wta-ai-watermark-remover' ),
					'restored'        => __( 'Original restored.', 'wta-ai-watermark-remover' ),
					'busy'            => __( 'A clean is already running. Try again in a moment.', 'wta-ai-watermark-remover' ),
					'keptImage'       => __( 'Some metadata is still there. The mode Remove removable metadata removes more.', 'wta-ai-watermark-remover' ),
					'keptImageAll'    => __( 'Some metadata is still there.', 'wta-ai-watermark-remover' ),
					'rowClean'        => __( 'Clean and back up', 'wta-ai-watermark-remover' ),
					'rowUndo'         => __( 'Undo', 'wta-ai-watermark-remover' ),
					'rowFailed'       => __( 'The action failed. Try again.', 'wta-ai-watermark-remover' ),
					'noMatches'       => __( 'No matches.', 'wta-ai-watermark-remover' ),
					'noOperations'    => __( 'No operations can be rolled back.', 'wta-ai-watermark-remover' ),
					'chooseObject'    => __( 'Choose a post, page, or image first.', 'wta-ai-watermark-remover' ),
					'chooseOperation' => __( 'Choose an operation to roll back first.', 'wta-ai-watermark-remover' ),
				),
			)
		);
	}

	/**
	 * Render the tools page markup.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap aiwmr-admin">
			<div class="aiwmr-plugin-shell">
				<header class="aiwmr-plugin-shell__nav-band">
					<div class="aiwmr-plugin-shell__nav-inner">
						<a class="aiwmr-brand" href="#aiwmr-batch-panel" aria-label="<?php echo esc_attr__( 'WTA – AI Watermark Remover scan', 'wta-ai-watermark-remover' ); ?>">
							<span class="aiwmr-brand__mark" aria-hidden="true">
								<svg viewBox="0 0 24 24" focusable="false">
									<rect x="3" y="4" width="18" height="16" rx="3"></rect>
									<path d="M7.5 15.5c1.5-2 3-3 4.5-3s3 1 4.5 3"></path>
									<path d="M8.5 9.5h7"></path>
								</svg>
							</span>
							<strong class="aiwmr-brand__title"><?php echo esc_html__( 'WTA – AI Watermark Remover', 'wta-ai-watermark-remover' ); ?></strong>
						</a>
						<span class="aiwmr-plugin-shell__version" aria-label="<?php echo esc_attr( AIWMR_VERSION ); ?>">Free <?php echo esc_html( AIWMR_VERSION ); ?></span>
					</div>
					<div class="aiwmr-plugin-shell__menu-band">
						<div class="aiwmr-plugin-shell__menu-inner">
							<nav class="aiwmr-top-nav" aria-label="<?php echo esc_attr__( 'WTA – AI Watermark Remover sections', 'wta-ai-watermark-remover' ); ?>">
								<a class="aiwmr-top-nav__item is-active" href="#aiwmr-batch-panel" aria-current="page">
									<span class="aiwmr-top-nav__icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8Zm0 0v5h5M9 13h6M9 17h6"></path></svg></span>
									<span class="aiwmr-top-nav__label"><?php echo esc_html__( 'Batch scan', 'wta-ai-watermark-remover' ); ?></span>
									<span class="aiwmr-top-nav__underline" aria-hidden="true"></span>
								</a>
								<a class="aiwmr-top-nav__item" href="#aiwmr-scan-panel">
									<span class="aiwmr-top-nav__icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M4 4h6v6H4Zm10 0h6v6h-6ZM4 14h6v6H4Zm10 0h6v6h-6Z"></path></svg></span>
									<span class="aiwmr-top-nav__label"><?php echo esc_html__( 'Scan', 'wta-ai-watermark-remover' ); ?></span>
								</a>
								<a class="aiwmr-top-nav__item" href="#aiwmr-rollback-panel">
									<span class="aiwmr-top-nav__icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M9 7H4v5M4 12a8 8 0 1 0 2.3-5.6L4 9"></path></svg></span>
									<span class="aiwmr-top-nav__label"><?php echo esc_html__( 'Rollback', 'wta-ai-watermark-remover' ); ?></span>
								</a>
							</nav>
						</div>
					</div>
				</header>
			</div>

			<main id="aiwmr-main" class="aiwmr-plugin-shell__content">
				<header class="aiwmr-page-header">
					<div class="aiwmr-page-header__copy">
						<h1><?php echo esc_html__( 'Scan and clean', 'wta-ai-watermark-remover' ); ?></h1>
						<p class="aiwmr-page-header__description"><?php /* translators: %s is the installed Free plugin version. */ printf( esc_html__( 'Free %s checks technical provenance metadata and invisible Unicode carriers. It does not prove authorship and does not remove visible watermarks.', 'wta-ai-watermark-remover' ), esc_html( AIWMR_VERSION ) ); ?></p>
					</div>
				</header>

				<div class="aiwmr-admin__grid">
				<section id="aiwmr-batch-panel" class="aiwmr-card aiwmr-card--wide" aria-labelledby="aiwmr-batch-heading">
					<div class="aiwmr-card__header">
						<div>
							<h2 id="aiwmr-batch-heading"><?php echo esc_html__( 'Batch scan', 'wta-ai-watermark-remover' ); ?></h2>
							<p class="aiwmr-card__description"><?php echo esc_html__( 'Check every post and page, or every JPEG, PNG, and WebP image. Nothing is changed; you clean the items you choose, one at a time. A stopped scan continues where it left off.', 'wta-ai-watermark-remover' ); ?></p>
						</div>
					</div>
					<div class="aiwmr-form-grid aiwmr-form-grid--batch">
						<label class="aiwmr-field" for="aiwmr-batch-kind">
							<span class="aiwmr-field__label"><?php echo esc_html__( 'Content to scan', 'wta-ai-watermark-remover' ); ?></span>
							<select id="aiwmr-batch-kind"><option value="posts"><?php echo esc_html__( 'Posts and pages', 'wta-ai-watermark-remover' ); ?></option><option value="images"><?php echo esc_html__( 'JPEG, PNG, WebP images', 'wta-ai-watermark-remover' ); ?></option></select>
						</label>
					</div>
					<div class="aiwmr-actions aiwmr-actions--batch">
						<button type="button" class="button button-primary" id="aiwmr-batch-run"><?php echo esc_html__( 'Scan all', 'wta-ai-watermark-remover' ); ?></button>
						<button type="button" class="button" id="aiwmr-batch-stop" disabled><?php echo esc_html__( 'Stop', 'wta-ai-watermark-remover' ); ?></button>
					</div>
					<progress id="aiwmr-batch-progress" class="aiwmr-batch-progress" max="1" value="0" hidden></progress>
					<p id="aiwmr-batch-status" class="aiwmr-batch-status" aria-live="polite"></p>
					<div id="aiwmr-batch-results" class="aiwmr-batch-results" hidden></div>
				</section>

				<section id="aiwmr-scan-panel" class="aiwmr-card" aria-labelledby="aiwmr-scan-heading">
					<div class="aiwmr-card__header">
						<div>
							<h2 id="aiwmr-scan-heading"><?php echo esc_html__( 'Scan one object', 'wta-ai-watermark-remover' ); ?></h2>
							<p class="aiwmr-card__description"><?php echo esc_html__( 'Check one post, page, or supported image before taking action.', 'wta-ai-watermark-remover' ); ?></p>
						</div>
					</div>
					<div class="aiwmr-form-grid aiwmr-form-grid--object">
						<label class="aiwmr-field" for="aiwmr-type">
							<span class="aiwmr-field__label"><?php echo esc_html__( 'Type', 'wta-ai-watermark-remover' ); ?></span>
							<select id="aiwmr-type"><option value="post"><?php echo esc_html__( 'Post', 'wta-ai-watermark-remover' ); ?></option><option value="page"><?php echo esc_html__( 'Page', 'wta-ai-watermark-remover' ); ?></option><option value="image"><?php echo esc_html__( 'Image', 'wta-ai-watermark-remover' ); ?></option></select>
						</label>
						<div class="aiwmr-field">
							<label class="aiwmr-field__label" for="aiwmr-object-search"><?php echo esc_html__( 'Item', 'wta-ai-watermark-remover' ); ?></label>
							<span class="aiwmr-picker"><input type="text" id="aiwmr-object-search" placeholder="<?php echo esc_attr__( 'Search by title or ID', 'wta-ai-watermark-remover' ); ?>" /></span>
							<input type="hidden" id="aiwmr-object-id" />
						</div>
					</div>
					<div class="aiwmr-form-row aiwmr-form-row--mode">
						<label class="aiwmr-field aiwmr-field--mode" data-aiwmr-field="mode" for="aiwmr-mode">
							<span class="aiwmr-field__label"><?php echo esc_html__( 'Mode', 'wta-ai-watermark-remover' ); ?></span>
							<select id="aiwmr-mode" aria-describedby="aiwmr-mode-help"><option value="ai-only">AI-only</option><option value="strip-all">Remove removable metadata</option></select>
						</label>
						<p class="description" id="aiwmr-mode-help"><?php echo esc_html__( 'The removable-metadata mode uses format-specific allowlists and preserves required image structure; it is not a literal blanket byte strip.', 'wta-ai-watermark-remover' ); ?></p>
					</div>
					<div class="aiwmr-actions">
						<button type="button" class="button button-primary" id="aiwmr-scan" aria-controls="aiwmr-result"><?php echo esc_html__( 'Scan', 'wta-ai-watermark-remover' ); ?></button>
						<button type="button" class="button" id="aiwmr-clean" aria-controls="aiwmr-result"><?php echo esc_html__( 'Clean and back up', 'wta-ai-watermark-remover' ); ?></button>
					</div>
				</section>

				<section id="aiwmr-rollback-panel" class="aiwmr-card" aria-labelledby="aiwmr-rollback-heading">
					<div class="aiwmr-card__header">
						<div>
							<h2 id="aiwmr-rollback-heading"><?php echo esc_html__( 'Rollback an operation', 'wta-ai-watermark-remover' ); ?></h2>
							<p class="aiwmr-card__description"><?php echo esc_html__( 'Restore an earlier clean from its 30-day backup.', 'wta-ai-watermark-remover' ); ?></p>
						</div>
					</div>
					<div class="aiwmr-form-row aiwmr-form-row--rollback">
						<div class="aiwmr-field">
							<label class="aiwmr-field__label" for="aiwmr-operation-search"><?php echo esc_html__( 'Operation', 'wta-ai-watermark-remover' ); ?></label>
							<span class="aiwmr-picker"><input type="text" id="aiwmr-operation-search" placeholder="<?php echo esc_attr__( 'Search by title or ID', 'wta-ai-watermark-remover' ); ?>" /></span>
							<input type="hidden" id="aiwmr-operation-id" />
						</div>
						<div class="aiwmr-actions">
							<button type="button" class="button" id="aiwmr-rollback" aria-controls="aiwmr-result"><?php echo esc_html__( 'Rollback', 'wta-ai-watermark-remover' ); ?></button>
						</div>
					</div>
				</section>
				</div>
				<section id="aiwmr-result" class="aiwmr-card aiwmr-result" aria-label="<?php echo esc_attr__( 'Result', 'wta-ai-watermark-remover' ); ?>" aria-live="polite">
					<h2 id="aiwmr-result-title"></h2>
					<p id="aiwmr-result-message"></p>
					<details id="aiwmr-result-details" hidden>
						<summary><?php echo esc_html__( 'Technical details', 'wta-ai-watermark-remover' ); ?></summary>
						<pre id="aiwmr-output" class="aiwmr-output" tabindex="0"></pre>
					</details>
				</section>
			</main>
		</div>
		<?php
	}
}
