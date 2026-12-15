<?php
/**
 * Standalone smoke tests for the Free scanner/cleaner core.
 *
 * Usage: php tests/run-smoke.php
 *
 * @package AIWatermarkRemover
 */

// Minimal WordPress shims live in the global namespace because plugin
// classes reference \WP_Error directly.
namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = null ) {
			return 'translated:' . $text;
		}
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return $thing instanceof \WP_Error;
		}
	}
	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private $code;
			private $message;
			private $data;
			public function __construct( $code = '', $message = '', $data = array() ) {
				$this->code    = $code;
				$this->message = $message;
				$this->data    = $data;
			}
			public function get_error_code() {
				return $this->code;
			}
			public function get_error_message() {
				return $this->message;
			}
		}
	}
}

namespace AIWatermarkRemover {

require_once __DIR__ . '/../includes/scanners/class-aiwmr-text-scanner.php';
require_once __DIR__ . '/../includes/scanners/class-aiwmr-image-scanner.php';
require_once __DIR__ . '/../includes/cleaners/class-aiwmr-text-cleaner.php';
require_once __DIR__ . '/../includes/cleaners/class-aiwmr-image-cleaner.php';

$failures = 0;
$checks   = 0;

function check( $label, $condition ) {
	global $failures, $checks;
	$checks++;
	if ( ! $condition ) {
		$failures++;
		echo "FAIL: {$label}\n";
	}
}

// --- Text scanner -------------------------------------------------------
$scanner = new TextScanner();
$zwj     = TextScanner::codepoint( 0x200D );
$zwnj    = TextScanner::codepoint( 0x200C );
$zwsp    = TextScanner::codepoint( 0x200B );
$feff    = TextScanner::codepoint( 0xFEFF );
$soft    = TextScanner::codepoint( 0x00AD );
$rlm     = TextScanner::codepoint( 0x200F );
$lrm     = TextScanner::codepoint( 0x200E );
$alm     = TextScanner::codepoint( 0x061C );
$lre     = TextScanner::codepoint( 0x202A );
$pdf     = TextScanner::codepoint( 0x202C );
$rli     = TextScanner::codepoint( 0x2067 );
$pdi     = TextScanner::codepoint( 0x2069 );
$wj      = TextScanner::codepoint( 0x2060 );
$itimes  = TextScanner::codepoint( 0x2062 );

$report = $scanner->inspect( "{$zwsp}{$zwsp}{$zwsp}run{$soft}end" );
check( 'text scanner finds zero-width run and soft hyphen as evidence levels', 2 === $report['finding_count'] && 'confirmed' === $report['findings'][0]['confidence'] && 'ambiguous' === $report['findings'][1]['confidence'] );
check( 'text scanner flags suspicious', $report['suspicious'] );

$ambiguous_text = "family{$zwj}emoji{$zwnj}safe";
$report         = $scanner->inspect( $ambiguous_text );
check( 'text scanner reports ZWJ/ZWNJ as ambiguous', 2 === $report['finding_count'] && $report['suspicious'] );

$bidi_text = "Arabic {$alm}mixed {$rlm}direction {$lre}inner{$pdf} tail {$rli}isolated{$pdi} done";
$math_text = "2 {$itimes} 3 = 6{$wj}";
$report    = $scanner->inspect( $bidi_text . $math_text . $lrm );
check( 'bidi controls reported as ambiguous', $report['suspicious'] && $report['finding_count'] >= 5 );
foreach ( $report['findings'] as $finding ) {
	check( 'bidi/math finding marked ambiguous, not confirmed', 'ambiguous' === $finding['confidence'] );
}

// --- Text cleaner -------------------------------------------------------
$cleaner = new TextCleaner( $scanner );
$dirty   = "A{$soft}{$zwsp}{$zwsp}{$zwsp}B{$feff}C{$zwj}D";
$result  = $cleaner->clean( $dirty );
check( 'text cleaner preserves ambiguous soft hyphen, removes evidenced zero-width carriers, and preserves ZWJ', "A{$soft}BC{$zwj}D" === $result['cleaned'] );
check( 'text cleaner changed flag', $result['changed'] );

$idempotent = $cleaner->clean( $result['cleaned'] );
check( 'text cleaner is idempotent', ! $idempotent['changed'] && "A{$soft}BC{$zwj}D" === $idempotent['cleaned'] );

$result = $cleaner->clean( $bidi_text . $math_text );
check( 'RLM/bidi/isolate/math characters survive ai-only cleaning unchanged', $bidi_text . $math_text === $result['cleaned'] );
check( 'text cleaner reports ambiguous findings without deleting them', $result['changed'] === false && $result['report']['suspicious'] );

$single_zwsp = "keep{$zwsp}single";
$result      = $cleaner->clean( $single_zwsp );
check( 'single isolated zero-width space is not auto-deleted', $single_zwsp === $result['cleaned'] );

// --- JPEG fixtures ------------------------------------------------------
function make_jpeg( $segments ) {
	$out = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
	$frame_payload = chr( 8 ) . pack( 'n2', 1, 1 ) . chr( 1 ) . chr( 1 ) . chr( 0x11 ) . chr( 0 );
	$out .= "\xFF\xC0" . pack( 'n', strlen( $frame_payload ) + 2 ) . $frame_payload;
	foreach ( $segments as $segment ) {
		if ( isset( $segment['raw'] ) ) {
			$out .= $segment['raw'];
			continue;
		}
		$len  = strlen( $segment['payload'] ) + 2;
		$out .= chr( 0xFF ) . chr( $segment['marker'] ) . pack( 'n', $len ) . $segment['payload'];
	}
	$sos_payload = chr( 1 ) . chr( 1 ) . chr( 0 ) . chr( 0 ) . chr( 63 ) . chr( 0 );
	$out .= "\xFF\xDA" . pack( 'n', strlen( $sos_payload ) + 2 ) . $sos_payload . "\x00\xFF\xD9";
	return $out;
}

$jpeg_plain = make_jpeg( array() );
$jpeg_ai    = make_jpeg(
	array(
		array( 'marker' => 0xEB, 'payload' => pack( 'N', 32 ) . "jumb" . pack( 'N', 24 ) . "jumd" . str_pad( 'urn:c2pa:x', 16, "\0" ) ),
		array( 'marker' => 0xE1, 'payload' => "http://ns.adobe.com/xap c2pa manifest" ),
	)
);
$image_scanner = new ImageScanner();
$scan          = $image_scanner->inspect( $jpeg_ai, 'a.jpg' );
check( 'jpeg scanner finds validated JUMBF APP11 and marker segment', 2 === $scan['finding_count'] && 'supported' === $scan['status'] );
check( 'jpeg plain scan is clean', 0 === $image_scanner->inspect( $jpeg_plain, 'a.jpg' )['finding_count'] );

$jpeg_app11_plain = make_jpeg( array( array( 'marker' => 0xEB, 'payload' => "vendor private segment" ) ) );
$scan             = $image_scanner->inspect( $jpeg_app11_plain, 'a.jpg' );
check( 'jpeg APP11 without JUMBF signature is preserved and unreported', 'supported' === $scan['status'] && 0 === $scan['finding_count'] );

$jpeg_cleaner = new ImageCleaner();
$result       = $jpeg_cleaner->clean( $jpeg_ai, 'a.jpg', 'ai-only' );
check( 'jpeg ai-only removes both AI segments', ! $result['changed'] === false && 0 === $result['after']['finding_count'] );
check( 'jpeg ai-only keeps SOI and EOI', 0 === strpos( $result['bytes'], "\xFF\xD8\xFF" ) && substr( $result['bytes'], -2 ) === "\xFF\xD9" );

$result = $jpeg_cleaner->clean( $result['bytes'], 'a.jpg', 'ai-only' );
check( 'jpeg ai-only is idempotent', ! $result['changed'] );

$translation_error = $jpeg_cleaner->clean( $jpeg_plain, 'a.jpg', 'unsupported-mode' );
check( 'WordPress error messages remain translatable', 'translated:Unsupported metadata cleaning mode.' === $translation_error->get_error_message() );

$ordinary_exif = "Exif\0\0II*\x08copyright photographer";
$jpeg_meta_only = make_jpeg(
	array(
		array( 'marker' => 0xE1, 'payload' => $ordinary_exif ),
		array( 'marker' => 0xFE, 'payload' => "comment" ),
		array( 'marker' => 0xEB, 'payload' => "vendor private box" ),
	)
);
$result        = $jpeg_cleaner->clean( $jpeg_meta_only, 'a.jpg', 'ai-only' );
check( 'jpeg ai-only leaves ordinary EXIF stream unchanged', false === $result['changed'] );
check( 'jpeg ai-only preserves ordinary EXIF payload untouched', false !== strpos( $result['bytes'], $ordinary_exif ) );
check( 'jpeg ai-only keeps non-AI metadata segments', false !== strpos( $result['bytes'], 'comment' ) && false !== strpos( $result['bytes'], 'vendor private box' ) );

$jpeg_strip_source = make_jpeg(
	array(
		array( 'marker' => 0xE1, 'payload' => 'exif to strip' ),
		array( 'marker' => 0xE2, 'payload' => "ICC_PROFILE\0" . str_repeat( chr( 0xC1 ), 16 ) ),
		array( 'marker' => 0xEB, 'payload' => pack( 'N', 16 ) . "jumb" . pack( 'N', 8 ) . "c2pa" ),
		array( 'marker' => 0xED, 'payload' => "Photoshop 3.0 IPTC" ),
		array( 'marker' => 0xEE, 'payload' => 'Adobe transform' ),
	)
);
$result            = $jpeg_cleaner->clean( $jpeg_strip_source, 'a.jpg', 'strip-all' );
check( 'jpeg strip-all removes APP1, APP11, and APP13', false === strpos( $result['bytes'], 'exif to strip' ) && false === strpos( $result['bytes'], 'jumb' ) && false === strpos( $result['bytes'], 'IPTC' ) );
check( 'jpeg strip-all never touches APP2 ICC or APP14 Adobe', false !== strpos( $result['bytes'], "ICC_PROFILE\0" ) && false !== strpos( $result['bytes'], 'Adobe transform' ) );

$bad = $jpeg_cleaner->clean( "\xFF\xD8\xFF" . "garbage-no-eoi", 'bad.jpg', 'ai-only' );
check( 'malformed jpeg fails closed', is_wp_error( $bad ) );
check( 'malformed jpeg scans as malformed, not supported', 'malformed' === $image_scanner->inspect( "\xFF\xD8\xFF" . "garbage-no-eoi", 'bad.jpg' )['status'] );
$truncated_jpeg_scan = "\xFF\xD8\xFF\xDA\x00\x02scan-data-without-eoi";
check( 'jpeg scan without EOI returns malformed', 'malformed' === $image_scanner->inspect( $truncated_jpeg_scan, 'bad.jpg' )['status'] );

// --- PNG fixtures -------------------------------------------------------
function png_chunk( $type, $data ) {
	return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
}
function make_png( $chunks ) {
	$out = "\x89PNG\r\n\x1A\n";
	foreach ( $chunks as $chunk ) {
		$out .= png_chunk( $chunk[0], $chunk[1] );
	}
	$out .= png_chunk( 'IEND', '' );
	return $out;
}
function png_ihdr() {
	return pack( 'N2C5', 1, 1, 8, 0, 0, 0, 0 );
}

$IHDR      = png_ihdr();
$IDAT      = gzdeflate( "\x00\x00", 6 );
$png_ai    = make_png(
	array(
		array( 'IHDR', $IHDR ),
		array( 'tEXt', "Comment\0generated by synthid" ),
		array( 'eXIf', "c2pa metadata here" ),
		array( 'tEXt', "Copyright\0(c) 2026 Example Studio. All rights reserved." ),
		array( 'eXIf', "II*\x08normal camera exif" ),
		array( 'IDAT', $IDAT ),
	)
);
$image_scan = $image_scanner->inspect( $png_ai, 'a.png' );
check( 'png scanner finds only marker chunks, supported status', 'supported' === $image_scan['status'] && 2 === $image_scan['finding_count'] );

$png_cleaner = new ImageCleaner();
$result      = $png_cleaner->clean( $png_ai, 'a.png', 'ai-only' );
check( 'png ai-only removes marker chunks', 0 === $result['after']['finding_count'] );
check( 'png ai-only keeps IHDR and IDAT', false !== strpos( $result['bytes'], 'IHDR' ) && false !== strpos( $result['bytes'], 'IDAT' ) );
check( 'png ai-only preserves ordinary tEXt copyright byte-for-byte', false !== strpos( $result['bytes'], "Copyright\0(c) 2026 Example Studio. All rights reserved." ) );
check( 'png ai-only preserves ordinary eXIf byte-for-byte', false !== strpos( $result['bytes'], "II*\x08normal camera exif" ) );

$copyright_chunk = png_chunk( 'tEXt', "Copyright\0(c) 2026 Example Studio. All rights reserved." );
check( 'png ordinary copyright chunk is byte-identical', false !== strpos( $result['bytes'], $copyright_chunk ) );

$png_icc_anim = make_png(
	array(
		array( 'IHDR', $IHDR ),
		array( 'iCCP', "ICC profile\0\0" . str_repeat( chr( 0xCA ), 12 ) ),
		array( 'tRNS', "\0" ),
		array( 'gAMA', pack( 'N', 45455 ) ),
		array( 'acTL', pack( 'N2', 1, 0 ) ),
		array( 'fcTL', str_repeat( chr( 0x02 ), 26 ) ),
		array( 'fdAT', pack( 'N', 1 ) . chr( 0x01 ) ),
		array( 'tIME', "\x07\xEA\x08\x01\x00\x00\x00" ),
		array( 'tEXt', "Comment\0note" ),
		array( 'IDAT', $IDAT ),
	)
);
$result       = $png_cleaner->clean( $png_icc_anim, 'a.png', 'strip-all' );
check( 'png strip-all keeps iCCP, tRNS, gAMA, and animation chunks', false !== strpos( $result['bytes'], 'iCCP' ) && false !== strpos( $result['bytes'], 'tRNS' ) && false !== strpos( $result['bytes'], 'gAMA' ) && false !== strpos( $result['bytes'], 'acTL' ) && false !== strpos( $result['bytes'], 'fcTL' ) && false !== strpos( $result['bytes'], 'fdAT' ) );
check( 'png strip-all removes metadata chunks', false === strpos( $result['bytes'], 'tEXt' ) && false === strpos( $result['bytes'], 'tIME' ) );

$truncated_png = "\x89PNG\r\n\x1A\n" . png_chunk( 'IHDR', $IHDR ) . substr( png_chunk( 'IDAT', $IDAT ), 0, 10 );
$scan          = $image_scanner->inspect( $truncated_png, 'a.png' );
check( 'truncated png returns malformed, not supported', 'malformed' === $scan['status'] && isset( $scan['reason'] ) );
check( 'truncated png fails closed in cleaner', is_wp_error( $png_cleaner->clean( $truncated_png, 'a.png', 'ai-only' ) ) );

$crc_corrupt = make_png(
	array(
		array( 'IHDR', $IHDR ),
		array( 'IDAT', $IDAT ),
	)
);
$crc_pos     = 8 + 25 + 8 + strlen( $IDAT );
$crc_corrupt = substr_replace( $crc_corrupt, pack( 'N', crc32( 'IDAT' . $IDAT ) ^ 0xFFFFFFFF ), $crc_pos, 4 );
$scan        = $image_scanner->inspect( $crc_corrupt, 'a.png' );
check( 'png bad CRC returns malformed', 'malformed' === $scan['status'] );
check( 'png bad CRC fails closed in cleaner', is_wp_error( $png_cleaner->clean( $crc_corrupt, 'a.png', 'ai-only' ) ) );

$bad = $png_cleaner->clean( "\x89PNG\r\n\x1A\n" . 'truncated', 'bad.png', 'ai-only' );
check( 'truncated png fails closed', is_wp_error( $bad ) );

$empty_png = make_png( array( array( 'IHDR', $IHDR ) ) );
$scan       = $image_scanner->inspect( $empty_png, 'empty.png' );
check( 'png container without IDAT is malformed', 'malformed' === $scan['status'] );
check( 'png container without IDAT fails closed in cleaner', is_wp_error( $png_cleaner->clean( $empty_png, 'empty.png', 'ai-only' ) ) );

// --- WebP fixtures ------------------------------------------------------
function riff_chunk( $type, $data ) {
	return $type . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
}
function vp8_keyframe_payload() {
	return chr( 0x30 ) . chr( 0x01 ) . chr( 0x00 ) . "\x9d\x01\x2a" . pack( 'v', 2 ) . pack( 'v', 2 ) . str_repeat( chr( 0x55 ), 9 );
}
function vp8x_payload( $flags ) {
	return pack( 'C', $flags ) . "\x00\x00\x00" . substr( pack( 'V', 1 ), 0, 3 ) . substr( pack( 'V', 1 ), 0, 3 );
}
function make_webp( $chunks ) {
	$body = 'WEBP' . implode( '', $chunks );
	return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
}

define( 'AIWMR_VP8X_EXIF_FLAG', 0x08 );
define( 'AIWMR_VP8X_XMP_FLAG', 0x04 );
define( 'AIWMR_VP8X_ICCP_FLAG', 0x20 );

$webp_ai = make_webp(
	array(
		riff_chunk( 'VP8X', vp8x_payload( AIWMR_VP8X_EXIF_FLAG | AIWMR_VP8X_XMP_FLAG | AIWMR_VP8X_ICCP_FLAG ) ),
		riff_chunk( 'VP8 ', vp8_keyframe_payload() ),
		riff_chunk( 'ICCP', 'ICC profile data' ),
		riff_chunk( 'EXIF', "c2pa provenance" ),
		riff_chunk( 'XMP ', "<x:xmpmeta ai-generated=\"true\">" ),
	)
);
$scan    = $image_scanner->inspect( $webp_ai, 'a.webp' );
check( 'webp scanner finds only marker-bearing EXIF and XMP', 'supported' === $scan['status'] && 2 === $scan['finding_count'] );

$webp_cleaner = new ImageCleaner();
$result       = $webp_cleaner->clean( $webp_ai, 'a.webp', 'ai-only' );
check( 'webp ai-only drops AI EXIF/XMP', 0 === $result['after']['finding_count'] );
check( 'webp ai-only keeps VP8 and ICCP chunk', false !== strpos( $result['bytes'], 'VP8 ' ) && false !== strpos( $result['bytes'], 'ICCP' ) );
$vp8x_pos = strpos( $result['bytes'], 'VP8X' );
check( 'webp EXIF and XMP VP8X flag bits cleared after removal', false !== $vp8x_pos && AIWMR_VP8X_ICCP_FLAG === ( ord( $result['bytes'][ $vp8x_pos + 8 ] ) & ( AIWMR_VP8X_ICCP_FLAG | AIWMR_VP8X_XMP_FLAG | AIWMR_VP8X_EXIF_FLAG ) ) );
check( 'webp riff length stays valid', unpack( 'V', substr( $result['bytes'], 4, 4 ) )[1] === strlen( $result['bytes'] ) - 8 );
check( 'webp ai-only is idempotent', ! $webp_cleaner->clean( $result['bytes'], 'a.webp', 'ai-only' )['changed'] );

$ordinary_exif_bytes = "II*\x08camera notes without markers";
$xmp_ordinary        = "<x:xmpmeta>ordinary dc:title</x:xmpmeta>";
$webp_meta           = make_webp(
	array(
		riff_chunk( 'VP8X', vp8x_payload( AIWMR_VP8X_XMP_FLAG ) ),
		riff_chunk( 'VP8 ', vp8_keyframe_payload() ),
		riff_chunk( 'EXIF', $ordinary_exif_bytes ),
		riff_chunk( 'XMP ', $xmp_ordinary ),
	)
);
$before              = $webp_meta;
$result              = $webp_cleaner->clean( $webp_meta, 'a.webp', 'ai-only' );
check( 'webp ai-only preserves ordinary EXIF and XMP byte-for-byte', $before === $result['bytes'] && false === $result['changed'] );

$webp_strip = $webp_cleaner->clean( $webp_ai, 'a.webp', 'strip-all' );
check( 'webp strip-all keeps VP8X and VP8 only among feature chunks', false !== strpos( $webp_strip['bytes'], 'VP8X' ) && false !== strpos( $webp_strip['bytes'], 'VP8 ' ) && false === strpos( $webp_strip['bytes'], 'EXIF' ) && false === strpos( $webp_strip['bytes'], 'XMP ' ) );
$vp8x_pos   = strpos( $webp_strip['bytes'], 'VP8X' );
check( 'webp strip-all clears stale VP8X flags', false !== $vp8x_pos && 0 === ( ord( $webp_strip['bytes'][ $vp8x_pos + 8 ] ) & ( AIWMR_VP8X_XMP_FLAG | AIWMR_VP8X_EXIF_FLAG ) ) );
check( 'webp strip-all preserves ICCP and its VP8X flag', false !== $vp8x_pos && AIWMR_VP8X_ICCP_FLAG === ( ord( $webp_strip['bytes'][ $vp8x_pos + 8 ] ) & AIWMR_VP8X_ICCP_FLAG ) && false !== strpos( $webp_strip['bytes'], 'ICCP' ) );

$opaque_c2pa = riff_chunk( 'MYST', 'opaque c2pa payload', "\xA5" );
$webp_opaque = make_webp(
	array(
		riff_chunk( 'VP8 ', vp8_keyframe_payload() ),
		$opaque_c2pa,
	)
);
$result = $webp_cleaner->clean( $webp_opaque, 'opaque.webp', 'ai-only' );
check( 'webp ai-only preserves unknown marker chunk byte-for-byte', ! is_wp_error( $result ) && $webp_opaque === $result['bytes'] && false === $result['changed'] && false !== strpos( $result['bytes'], $opaque_c2pa ) );
$result = $webp_cleaner->clean( $webp_opaque, 'opaque.webp', 'strip-all' );
check( 'webp strip-all preserves unknown marker chunk byte-for-byte', ! is_wp_error( $result ) && $webp_opaque === $result['bytes'] && false === $result['changed'] && false !== strpos( $result['bytes'], $opaque_c2pa ) );

$odd = $webp_cleaner->clean( make_webp( array( riff_chunk( 'VP8 ', vp8_keyframe_payload() ) ) ), 'a.webp', 'ai-only' );
check( 'webp odd chunk padding preserved', strlen( $odd['bytes'] ) === 12 + 8 + strlen( vp8_keyframe_payload() ) + 1 );

$size_mismatch = substr_replace( make_webp( array( riff_chunk( 'VP8 ', vp8_keyframe_payload() ) ) ), pack( 'V', 999999 ), 4, 4 );
$scan          = $image_scanner->inspect( $size_mismatch, 'a.webp' );
check( 'webp RIFF declared size mismatch returns malformed', 'malformed' === $scan['status'] );
check( 'webp RIFF size mismatch fails closed in cleaner', is_wp_error( $webp_cleaner->clean( $size_mismatch, 'a.webp', 'ai-only' ) ) );

$truncated_webp = substr( $webp_ai, 0, strlen( $webp_ai ) - 6 );
$scan           = $image_scanner->inspect( $truncated_webp, 'a.webp' );
check( 'truncated webp returns malformed', 'malformed' === $scan['status'] );
check( 'truncated webp fails closed in cleaner', is_wp_error( $webp_cleaner->clean( $truncated_webp, 'a.webp', 'ai-only' ) ) );

$empty_webp = make_webp( array() );
$scan       = $image_scanner->inspect( $empty_webp, 'empty.webp' );
check( 'webp container without an image chunk is malformed', 'malformed' === $scan['status'] );
check( 'webp container without an image chunk fails closed in cleaner', is_wp_error( $webp_cleaner->clean( $empty_webp, 'empty.webp', 'ai-only' ) ) );

// --- Unsupported --------------------------------------------------------
$bad = $webp_cleaner->clean( 'GIF89a-not-supported', 'a.gif', 'ai-only' );
check( 'unsupported format fails closed', is_wp_error( $bad ) );
check( 'unknown format scan reports unsupported', 'unsupported' === $image_scanner->inspect( 'GIF89a', 'a.gif' )['status'] );

echo $failures > 0 ? "SMOKE FAILURES: {$failures}/{$checks}\n" : "SMOKE OK: {$checks} checks passed\n";
exit( $failures > 0 ? 1 : 0 );
}
