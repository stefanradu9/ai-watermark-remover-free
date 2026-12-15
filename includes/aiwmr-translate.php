<?php
/**
 * Translation delegate for engine messages: WordPress when loaded, passthrough standalone.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	if ( ! defined( 'AIWMR_ENGINE_READY' ) ) {
		exit;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\__' ) ) {
	/**
	 * Delegate to WordPress translation when present; pass through in the standalone engine.
	 *
	 * @param string $text   Literal English message.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function __( $text, $domain = null ) {
		// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Callers pass literal strings; this delegate only forwards them.
		return function_exists( '\__' ) ? \__( $text, $domain ) : $text;
		// phpcs:enable
	}
}
