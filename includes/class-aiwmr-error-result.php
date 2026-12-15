<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Platform-independent error result used by the scanner/cleaner engine.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	if ( ! defined( 'AIWMR_ENGINE_READY' ) ) {
		exit;
	}
}

require_once __DIR__ . '/aiwmr-translate.php';

/**
 * Bridges engine failures to WP_Error in WordPress and a small value object elsewhere.
 *
 * Callers pass already-translated messages (literal __() calls) so that
 * translation tools can extract every string.
 */
final class ErrorResult {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	private $code;

	/**
	 * Error message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Optional error data.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Build an engine error, retaining WP_Error on a WordPress request.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message, already translated by the caller.
	 * @param mixed  $data    Optional error data.
	 * @return \WP_Error|self
	 */
	public static function create( $code, $message, $data = array() ) {
		if ( class_exists( '\WP_Error' ) ) {
			return new \WP_Error( $code, $message, $data );
		}

		return new self( $code, $message, $data );
	}

	/**
	 * Detect an engine error in either runtime.
	 *
	 * @param mixed $value Candidate result.
	 * @return bool
	 */
	public static function is_error( $value ) {
		if ( $value instanceof self ) {
			return true;
		}
		if ( class_exists( '\WP_Error' ) && $value instanceof \WP_Error ) {
			return true;
		}
		return function_exists( 'is_wp_error' ) && is_wp_error( $value );
	}

	/**
	 * Constructor for standalone value objects.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param mixed  $data    Optional error data.
	 */
	private function __construct( $code, $message, $data ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}

	/**
	 * Return the error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->code;
	}

	/**
	 * Return the error message.
	 *
	 * @return string
	 */
	public function get_error_message() {
		return $this->message;
	}

	/**
	 * Return optional error data.
	 *
	 * @return mixed
	 */
	public function get_error_data() {
		return $this->data;
	}
}
