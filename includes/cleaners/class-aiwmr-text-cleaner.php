<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Deterministic text cleaner.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	if ( ! defined( 'AIWMR_ENGINE_READY' ) ) {
		exit;
	}
}

require_once __DIR__ . '/../class-aiwmr-error-result.php';

/**
 * Removes hidden Unicode carriers from text.
 */
final class TextCleaner {
	/**
	 * Scanner dependency.
	 *
	 * @var TextScanner
	 */
	private $scanner;

	/**
	 * Wire dependencies.
	 *
	 * @param TextScanner|null $scanner Scanner.
	 */
	public function __construct( $scanner = null ) {
		$this->scanner = $scanner instanceof TextScanner ? $scanner : new TextScanner();
	}

	/**
	 * Remove only confirmed carriers; ambiguous controls are left for manual review,
	 * and removal fails open to the original byte when PCRE cannot handle the input.
	 *
	 * @param string $text Text.
	 * @return array
	 */
	public function clean( $text ) {
		$cleaned       = $text;
		$before_report = $this->scanner->inspect( $text );

		foreach ( $this->scanner->confirmed_carriers() as $codepoint => $unused ) {
			$cleaned = str_replace( TextScanner::codepoint( $codepoint ), '', $cleaned );
		}

		$runs = preg_replace( '/[' . $this->scanner->zero_width_class() . ']{3,}/u', '', $cleaned );
		if ( null !== $runs ) {
			$cleaned = $runs;
		}

		$midword = preg_replace( '/([\p{L}\p{N}])\x{FEFF}(?=[\p{L}\p{N}])/u', '$1', $cleaned );
		if ( null !== $midword ) {
			$cleaned = $midword;
		}

		$after_report = $this->scanner->inspect( $cleaned );

		return array(
			'cleaned'       => $cleaned,
			'before_hash'   => hash( 'sha256', $text ),
			'after_hash'    => hash( 'sha256', $cleaned ),
			'changed'       => $cleaned !== $text,
			'report'        => $after_report,
			'before_report' => $before_report,
		);
	}
}
