<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * WebP RIFF structure validation and provenance scanning for ImageScanner.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	if ( ! defined( 'AIWMR_ENGINE_READY' ) ) {
		exit;
	}
}

/**
 * Methods split out of ImageScanner to keep that class within its size budget.
 */
trait ImageScannerWebpSupport {
	/**
	 * Validate the minimum semantic structure of a WebP image/frame chunk.
	 *
	 * @param string $type WebP chunk type.
	 * @param string $data WebP chunk payload.
	 * @return bool
	 */
	public function is_valid_webp_chunk( $type, $data ) {
		if ( 'VP8 ' === $type ) {
			if ( strlen( $data ) < 10 || 0 !== ( ord( $data[0] ) & 1 ) || "\x9D\x01\x2A" !== substr( $data, 3, 3 ) ) {
				return false;
			}
			$dimensions = unpack( 'v2', substr( $data, 6, 4 ) );
			return 0 < ( $dimensions[1] & 0x3FFF ) && 0 < ( $dimensions[2] & 0x3FFF );
		}
		if ( 'VP8L' === $type ) {
			return strlen( $data ) >= 5 && 0x2F === ord( $data[0] );
		}
		if ( 'VP8X' === $type ) {
			if ( 10 !== strlen( $data ) ) {
				return false;
			}
			$width  = 1 + ( ord( $data[4] ) | ( ord( $data[5] ) << 8 ) | ( ord( $data[6] ) << 16 ) );
			$height = 1 + ( ord( $data[7] ) | ( ord( $data[8] ) << 8 ) | ( ord( $data[9] ) << 16 ) );
			return $width > 0 && $height > 0;
		}
		if ( 'ANIM' === $type ) {
			return strlen( $data ) >= 6;
		}
		if ( 'ANMF' === $type ) {
			return strlen( $data ) >= 16;
		}

		return true;
	}

	/**
	 * Find AI/C2PA markers in WebP RIFF chunks; returns findings or array('reason' => ...).
	 *
	 * @param string $bytes WebP bytes.
	 * @return array
	 */
	private function webp_findings( $bytes ) {
		$length = strlen( $bytes );
		if ( $length < 12 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			return array( 'reason' => 'invalid_webp_signature' );
		}
		if ( unpack( 'V', substr( $bytes, 4, 4 ) )[1] !== $length - 8 ) {
			return array( 'reason' => 'riff_declared_size_mismatch' );
		}

		$findings  = array();
		$offset    = 12;
		$has_image = false;
		$chunks    = 0;

		while ( $offset < $length ) {
			if ( $offset + 8 > $length ) {
				return array( 'reason' => 'truncated_riff_chunk_header' );
			}
			if ( ++$chunks > self::MAX_STRUCTURE_ITEMS ) {
				return array( 'reason' => 'too_many_webp_chunks' );
			}
			$type = substr( $bytes, $offset, 4 );
			$size = unpack( 'V', substr( $bytes, $offset + 4, 4 ) )[1];
			if ( $offset + 8 + $size + ( $size % 2 ) > $length ) {
				return array( 'reason' => 'truncated_riff_chunk_data' );
			}
			$data = substr( $bytes, $offset + 8, $size );
			if ( ! $this->is_valid_webp_chunk( $type, $data ) ) {
				return array( 'reason' => 'invalid_webp_image_chunk' );
			}
			if ( in_array( $type, array( 'VP8 ', 'VP8L', 'ANMF' ), true ) ) {
				$has_image = true;
			}

			if ( in_array( $type, array( 'C2PA', 'JUMB' ), true ) ) {
				$findings[] = array(
					'location'   => $type,
					'finding'    => 'WebP C2PA/JUMBF-like chunk',
					'confidence' => 'confirmed',
				);
			} elseif ( in_array( $type, array( 'EXIF', 'XMP ' ), true ) ) {
				if ( $this->contains_ai_marker( $data ) ) {
					$findings[] = array(
						'location'   => $type,
						'finding'    => 'WebP metadata chunk contains AI/C2PA marker',
						'confidence' => 'probable',
					);
				}
			} elseif ( ! in_array( $type, array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' ), true ) && $this->contains_ai_marker( $data ) ) {
				$findings[] = array(
					'location'   => $type,
					'finding'    => 'WebP chunk contains AI/C2PA marker',
					'confidence' => 'probable',
				);
			}

			$offset += 8 + $size + ( $size % 2 );
		}
		if ( ! $has_image ) {
			return array( 'reason' => 'missing_webp_image_chunk' );
		}

		return $findings;
	}
}
