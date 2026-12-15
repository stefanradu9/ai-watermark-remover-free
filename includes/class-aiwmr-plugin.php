<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Plugin composition root.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the Free services together.
 */
final class Plugin {
	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance;

	/**
	 * Prevent duplicate hook registration.
	 *
	 * @var bool
	 */
	private $registered = false;

	/**
	 * Services are intentionally wired here; behavior lives elsewhere.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Return the coordinator.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register selected surfaces.
	 *
	 * @return void
	 */
	public function register_hooks() {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;
		$this->repository = new Repository();
		$backup           = new BackupService();
		$text_scanner     = new TextScanner();
		$text_cleaner     = new TextCleaner( $text_scanner );
		$text_service     = new TextService( $this->repository, $text_scanner, $text_cleaner );
		$image_scanner    = new ImageScanner();
		$image_cleaner    = new ImageCleaner( $image_scanner );
		$image_service    = new ImageService( $this->repository, $backup, $image_scanner, $image_cleaner );
		$batch_service    = new BatchService( $this->repository, $text_service, $image_service );
		$retention        = new RetentionService( $this->repository );
		$status           = new StatusService( $this->repository );

		( new Admin() )->register_hooks();
		( new ContextUi( $status ) )->register_hooks();
		( new Rest( $this->repository, $text_service, $image_service, $batch_service, $status ) )->register_hooks();
		( new Cron( $retention ) )->register_hooks();
		add_action( 'admin_init', array( Activator::class, 'maybe_upgrade' ) );
	}
}
