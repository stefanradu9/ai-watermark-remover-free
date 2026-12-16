<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Deterministic JPEG, PNG, and WebP metadata cleaner.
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
 * Removes provenance metadata from image bytes.
 */
final class ImageCleaner {
	/**
	 * Scanner dependency.
	 *
	 * @var ImageScanner
	 */
	private $scanner;

	/**
	 * Wire dependencies.
	 *
	 * @param ImageScanner|null $scanner Scanner.
	 */
	public function __construct( $scanner = null ) {
		$this->scanner = $scanner instanceof ImageScanner ? $scanner : new ImageScanner();
	}

	/**
	 * Clean supported image bytes without re-encoding pixels.
	 *
	 * @param string $bytes Image bytes.
	 * @param string $name Original name.
	 * @param string $mode ai-only or strip-all.
	 * @return array|WP_Error
	 */
	public function clean( $bytes, $name, $mode = 'ai-only' ) {
		$format = $this->scanner->format( $bytes, $name );
		if ( ! in_array( $mode, array( 'ai-only', 'strip-all' ), true ) ) {
			return ErrorResult::create( 'aiwmr_invalid_mode', __( 'Unsupported metadata cleaning mode.', 'wta-ai-watermark-remover' ) );
		}
		$before = $this->scanner->inspect( $bytes, $name );
		if ( 'malformed' === $before['status'] ) {
			return ErrorResult::create( 'aiwmr_malformed_image', __( 'The image container is malformed or incomplete.', 'wta-ai-watermark-remover' ) );
		}
		if ( 'jpeg' === $format ) {
			$cleaned = $this->clean_jpeg( $bytes, $mode );
		} elseif ( 'png' === $format ) {
			$cleaned = $this->clean_png( $bytes, $mode );
		} elseif ( 'webp' === $format ) {
			$cleaned = $this->clean_webp( $bytes, $mode );
		} else {
			return ErrorResult::create( 'aiwmr_unsupported_image', __( 'This image format is not supported by the local cleaner.', 'wta-ai-watermark-remover' ) );
		}

		if ( ErrorResult::is_error( $cleaned ) ) {
			return $cleaned;
		}
		$after = $this->scanner->inspect( $cleaned, $name );
		if ( 'malformed' === $after['status'] ) {
			return ErrorResult::create( 'aiwmr_cleaned_image_invalid', __( 'Metadata cleaning would produce an invalid image container.', 'wta-ai-watermark-remover' ) );
		}

		return array(
			'bytes'       => $cleaned,
			'format'      => $format,
			'mode'        => $mode,
			'before_hash' => hash( 'sha256', $bytes ),
			'after_hash'  => hash( 'sha256', $cleaned ),
			'changed'     => $cleaned !== $bytes,
			'before'      => $before,
			'after'       => $after,
		);
	}

	/**
	 * Clean JPEG marker segments.
	 *
	 * @param string $bytes JPEG bytes.
	 * @param string $mode Mode.
	 * @return string|WP_Error
	 */
	private function clean_jpeg( $bytes, $mode ) {
		if ( ! preg_match( '/^\xFF\xD8\xFF/', $bytes ) ) {
			return ErrorResult::create( 'aiwmr_invalid_jpeg', __( 'The JPEG signature is invalid.', 'wta-ai-watermark-remover' ) );
		}

		$out         = substr( $bytes, 0, 2 );
		$offset      = 2;
		$length      = strlen( $bytes );
		$terminated  = false;
		$sos_offset  = 0;
		$app11_index = 0;
		$c2pa_app11  = $this->scanner->jpeg_c2pa_app11_indexes( $bytes );
		$items       = 0;
		$kept_turn   = false;

		while ( true ) {
			if ( $offset >= $length ) {
				break;
			}
			if ( ++$items > ImageScanner::MAX_STRUCTURE_ITEMS ) {
				return ErrorResult::create( 'aiwmr_malformed_jpeg', __( 'The JPEG has too many segments to clean safely.', 'wta-ai-watermark-remover' ) );
			}
			if ( 0xFF !== ord( $bytes[ $offset ] ) ) {
				return ErrorResult::create( 'aiwmr_malformed_jpeg', __( 'The JPEG marker stream is malformed.', 'wta-ai-watermark-remover' ) );
			}
			$marker_start = $offset;
			while ( $offset < $length && 0xFF === ord( $bytes[ $offset ] ) ) {
				++$offset;
			}
			if ( $offset >= $length ) {
				break;
			}
			$marker = ord( $bytes[ $offset ] );
			++$offset;
			if ( 0x00 === $marker ) {
				return ErrorResult::create( 'aiwmr_malformed_jpeg', __( 'The JPEG marker stream is malformed.', 'wta-ai-watermark-remover' ) );
			}
			$start = $marker_start;

			if ( 0xD9 === $marker || 0xDA === $marker ) {
				$terminated = true;
				$sos_offset = $offset;
				$out       .= substr( $bytes, $start );
				break;
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$out .= substr( $bytes, $start, 2 );
				continue;
			}
			if ( $offset + 2 > $length ) {
				return ErrorResult::create( 'aiwmr_truncated_jpeg', __( 'The JPEG segment length is truncated.', 'wta-ai-watermark-remover' ) );
			}
			$segment_length = unpack( 'n', substr( $bytes, $offset, 2 ) )[1];
			if ( $segment_length < 2 || $offset + $segment_length > $length ) {
				return ErrorResult::create( 'aiwmr_malformed_jpeg', __( 'The JPEG segment length is invalid.', 'wta-ai-watermark-remover' ) );
			}
			$segment       = substr( $bytes, $start, 2 + $segment_length );
			$payload       = substr( $bytes, $offset + 2, $segment_length - 2 );
			$is_c2pa_app11 = 0xEB === $marker && isset( $c2pa_app11[ $app11_index ] );
			if ( 0xEB === $marker ) {
				++$app11_index;
			}
			$drop = $this->drop_jpeg_segment( $marker, $payload, $mode, $is_c2pa_app11 );
			if ( ! $drop ) {
				$out .= $segment;
			} elseif ( 'strip-all' === $mode && 0xE1 === $marker && ! $kept_turn && 0 === strpos( $payload, "Exif\0\0" ) ) {
				$turn      = $this->orientation_exif( $payload );
				$kept_turn = '' !== $turn;
				$out      .= $kept_turn ? "\xFF\xE1" . pack( 'n', 8 + strlen( $turn ) ) . "Exif\0\0" . $turn : '';
			}
			$offset += $segment_length;
		}

		if ( ! $terminated ) {
			return ErrorResult::create( 'aiwmr_truncated_jpeg', __( 'The JPEG stream ends without a scan or EOI marker.', 'wta-ai-watermark-remover' ) );
		}
		if ( 0xDA === $marker && false === strpos( (string) substr( $bytes, $sos_offset ), "\xFF\xD9" ) ) {
			return ErrorResult::create( 'aiwmr_truncated_jpeg', __( 'The JPEG stream ends without an EOI marker.', 'wta-ai-watermark-remover' ) );
		}

		return $out;
	}

	/**
	 * Decide whether a JPEG segment is removable.
	 *
	 * @param int    $marker Marker.
	 * @param string $payload Payload.
	 * @param string $mode           Mode.
	 * @param bool   $is_c2pa_app11 Whether this segment belongs to a confirmed C2PA enclosure.
	 * @return bool
	 */
	private function drop_jpeg_segment( $marker, $payload, $mode, $is_c2pa_app11 = false ) {
		if ( 'strip-all' === $mode ) {
			// APP2 carries ICC profiles and APP14 the Adobe transform; both change color interpretation.
			return in_array( $marker, array( 0xE1, 0xEB, 0xED ), true );
		}
		if ( 0xEB === $marker ) {
			return $is_c2pa_app11 || $this->scanner->is_jumbf_payload( $payload );
		}
		if ( $marker < 0xE0 || $marker > 0xEF || 0xE0 === $marker ) {
			return false;
		}
		return $this->scanner->contains_ai_marker( $payload );
	}

	/**
	 * Reduce EXIF to its orientation tag, so a stripped photo is not shown sideways.
	 *
	 * @param string $exif EXIF payload, with or without the Exif header.
	 * @return string Minimal TIFF block, or an empty string when the image needs no rotation.
	 */
	private function orientation_exif( $exif ) {
		$tiff  = 0 === strpos( $exif, "Exif\0\0" ) ? substr( $exif, 6 ) : $exif;
		$order = substr( $tiff, 0, 4 );
		if ( strlen( $tiff ) < 26 || ! in_array( $order, array( "II*\0", "MM\0*" ), true ) ) {
			return '';
		}
		$short = 'II' === substr( $order, 0, 2 ) ? 'v' : 'n';
		$start = unpack( 'v' === $short ? 'V' : 'N', substr( $tiff, 4, 4 ) )[1];
		if ( $start < 8 || $start > strlen( $tiff ) - 2 ) {
			return '';
		}
		$count = unpack( $short, substr( $tiff, $start, 2 ) )[1];
		for ( $index = 0; $index < $count; $index++ ) {
			$entry = substr( $tiff, $start + 2 + 12 * $index, 12 );
			if ( 12 !== strlen( $entry ) ) {
				return '';
			}
			if ( 0x0112 === unpack( $short, $entry )[1] ) {
				$value = unpack( $short, substr( $entry, 8, 2 ) )[1];
				return $value >= 2 && $value <= 8 ? "II*\0" . pack( 'VvvvVvvV', 8, 1, 0x0112, 3, 1, $value, 0, 0 ) : '';
			}
		}
		return '';
	}

	/**
	 * Clean PNG chunks and recalculate the remaining structure unchanged.
	 *
	 * @param string $bytes PNG bytes.
	 * @param string $mode Mode.
	 * @return string|WP_Error
	 */
	private function clean_png( $bytes, $mode ) {
		$signature = "\x89PNG\r\n\x1A\n";
		if ( 0 !== strpos( $bytes, $signature ) || strlen( $bytes ) < 29 ) {
			return ErrorResult::create( 'aiwmr_invalid_png', __( 'The PNG signature is invalid.', 'wta-ai-watermark-remover' ) );
		}
		$out       = $signature;
		$offset    = 8;
		$length    = strlen( $bytes );
		$seen_iend = false;
		$seen_ihdr = false;
		$chunks    = 0;

		while ( true ) {
			if ( $offset + 12 > $length ) {
				break;
			}
			if ( ++$chunks > ImageScanner::MAX_STRUCTURE_ITEMS ) {
				return ErrorResult::create( 'aiwmr_malformed_png', __( 'The PNG has too many chunks to clean safely.', 'wta-ai-watermark-remover' ) );
			}
			$chunk_length = unpack( 'N', substr( $bytes, $offset, 4 ) )[1];
			$type         = substr( $bytes, $offset + 4, 4 );
			if ( $chunk_length > $length - $offset - 12 ) {
				return ErrorResult::create( 'aiwmr_malformed_png', __( 'The PNG chunk length is invalid.', 'wta-ai-watermark-remover' ) );
			}
			$data         = substr( $bytes, $offset + 8, $chunk_length );
			$actual_crc   = sprintf( '%u', crc32( $type . $data ) ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- Keep the two CRC values readable while normalizing unsigned representations.
			$expected_crc = sprintf( '%u', unpack( 'N', substr( $bytes, $offset + 8 + $chunk_length, 4 ) )[1] );
			if ( $actual_crc !== $expected_crc ) {
				return ErrorResult::create( 'aiwmr_corrupt_png', __( 'A PNG chunk failed its CRC check.', 'wta-ai-watermark-remover' ) );
			}
			if ( ! $seen_ihdr ) {
				if ( 'IHDR' !== $type || 13 !== $chunk_length ) {
					return ErrorResult::create( 'aiwmr_malformed_png', __( 'The PNG stream does not start with a valid IHDR chunk.', 'wta-ai-watermark-remover' ) );
				}
				$seen_ihdr = true;
			}

			$original = substr( $bytes, $offset, 12 + $chunk_length );
			$drop     = $this->drop_png_chunk( $type, $data, $mode );
			if ( ! $drop ) {
				$out .= $original;
			} elseif ( 'strip-all' === $mode && 'eXIf' === $type ) {
				$turn = $this->orientation_exif( $data );
				$out .= '' === $turn ? '' : pack( 'N', strlen( $turn ) ) . 'eXIf' . $turn . pack( 'N', crc32( 'eXIf' . $turn ) );
			}
			$offset += 12 + $chunk_length;
			if ( 'IEND' === $type ) {
				$seen_iend = true;
				if ( $offset !== $length ) {
					return ErrorResult::create( 'aiwmr_png_trailing_data', __( 'The PNG stream contains unknown data after IEND.', 'wta-ai-watermark-remover' ) );
				}
				break;
			}
		}

		if ( ! $seen_iend ) {
			return ErrorResult::create( 'aiwmr_truncated_png', __( 'The PNG stream has no valid IEND chunk.', 'wta-ai-watermark-remover' ) );
		}

		return $out;
	}

	/**
	 * Decide whether a PNG chunk is removable.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data.
	 * @param string $mode Mode.
	 * @return bool
	 */
	private function drop_png_chunk( $type, $data, $mode ) {
		if ( 'caBX' === $type ) {
			// C2PA manifest store chunk: removed in both modes, matching the scanner's confirmed finding.
			return true;
		}
		if ( 'strip-all' === $mode ) {
			// Removal is allowlisted to metadata/text chunks so rendering-relevant ancillary chunks survive.
			if ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME' ), true ) ) {
				return true;
			}
			return ord( $type[0] ) >= 97 && $this->scanner->contains_ai_marker( $type . ' ' . $data );
		}
		if ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt', 'eXIf' ), true ) ) {
			return $this->scanner->png_metadata_matches_markers( $type, $data );
		}
		return ord( $type[0] ) >= 97 && $this->scanner->contains_ai_marker( $type . ' ' . $data );
	}

	/**
	 * Clean WebP RIFF chunks.
	 *
	 * @param string $bytes WebP bytes.
	 * @param string $mode Mode.
	 * @return string|WP_Error
	 */
	private function clean_webp( $bytes, $mode ) {
		$length = strlen( $bytes );
		if ( $length < 12 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			return ErrorResult::create( 'aiwmr_invalid_webp', __( 'The WebP RIFF signature is invalid.', 'wta-ai-watermark-remover' ) );
		}
		if ( unpack( 'V', substr( $bytes, 4, 4 ) )[1] !== $length - 8 ) {
			return ErrorResult::create( 'aiwmr_corrupt_webp', __( 'The WebP RIFF declared size does not match the file.', 'wta-ai-watermark-remover' ) );
		}

		$entries = array();
		$offset  = 12;
		$chunks  = 0;

		while ( $offset < $length ) {
			if ( $offset + 8 > $length ) {
				return ErrorResult::create( 'aiwmr_truncated_webp', __( 'The WebP chunk header is truncated.', 'wta-ai-watermark-remover' ) );
			}
			if ( ++$chunks > ImageScanner::MAX_STRUCTURE_ITEMS ) {
				return ErrorResult::create( 'aiwmr_malformed_webp', __( 'The WebP has too many chunks to clean safely.', 'wta-ai-watermark-remover' ) );
			}
			$type = substr( $bytes, $offset, 4 );
			$size = unpack( 'V', substr( $bytes, $offset + 4, 4 ) )[1];
			if ( $offset + 8 + $size + ( $size % 2 ) > $length ) {
				return ErrorResult::create( 'aiwmr_malformed_webp', __( 'The WebP chunk length is invalid.', 'wta-ai-watermark-remover' ) );
			}
			$entries[] = array(
				'type' => $type,
				'data' => substr( $bytes, $offset + 8, $size ),
				// Keep the complete source chunk for every non-removable extension.
				// This preserves unknown chunk padding and any future chunk framing
				// details instead of re-encoding data we do not own.
				'raw'  => substr( $bytes, $offset, 8 + $size + ( $size % 2 ) ),
			);
			$offset   += 8 + $size + ( $size % 2 );
		}

		$out          = substr( $bytes, 0, 12 );
		$vp8x_pos     = false;
		$dropped_exif = false;
		$kept_exif    = false;
		$dropped_xmp  = false;
		$kept_xmp     = false;
		$dropped_iccp = false;
		$kept_iccp    = false;

		foreach ( $entries as $entry ) {
			$type = $entry['type'];
			$data = $entry['data'];
			$drop = $this->drop_webp_chunk( $type, $data, $mode );
			$turn = 'strip-all' === $mode && 'EXIF' === $type ? $this->orientation_exif( $data ) : '';
			if ( '' !== $turn ) {
				$drop         = false;
				$entry['raw'] = 'EXIF' . pack( 'V', strlen( $turn ) ) . $turn;
			}
			if ( 'EXIF' === $type ) {
				$dropped_exif = $dropped_exif || $drop;
				$kept_exif    = $kept_exif || ! $drop;
			}
			if ( 'XMP ' === $type ) {
				$dropped_xmp = $dropped_xmp || $drop;
				$kept_xmp    = $kept_xmp || ! $drop;
			}
			if ( 'ICCP' === $type ) {
				$dropped_iccp = $dropped_iccp || $drop;
				$kept_iccp    = $kept_iccp || ! $drop;
			}
			if ( ! $drop ) {
				if ( 'VP8X' === $type && false === $vp8x_pos ) {
					$vp8x_pos = strlen( $out ) + 8;
				}
				$out .= $entry['raw'];
			}
		}

		if ( false !== $vp8x_pos && ( ( $dropped_exif && ! $kept_exif ) || ( $dropped_xmp && ! $kept_xmp ) || ( $dropped_iccp && ! $kept_iccp ) ) ) {
			$out = $this->patch_vp8x_flags( $out, $vp8x_pos, $dropped_exif && ! $kept_exif, $dropped_xmp && ! $kept_xmp, $dropped_iccp && ! $kept_iccp );
		}

		$out = substr_replace( $out, pack( 'V', strlen( $out ) - 8 ), 4, 4 );
		return $out;
	}

	/**
	 * Clear stale EXIF/XMP feature bits in the VP8X flags byte.
	 *
	 * @param string $out Assembled WebP body.
	 * @param int    $flag_pos Absolute offset of the VP8X flags byte.
	 * @param bool   $clear_exif Remove the EXIF bit.
	 * @param bool   $clear_xmp Remove the XMP bit.
	 * @param bool   $clear_iccp Remove the ICCP bit.
	 * @return string
	 */
	private function patch_vp8x_flags( $out, $flag_pos, $clear_exif, $clear_xmp, $clear_iccp = false ) {
		$flags = ord( $out[ $flag_pos ] );
		if ( $clear_exif ) {
			$flags &= ~0x08;
		}
		if ( $clear_xmp ) {
			$flags &= ~0x04;
		}
		if ( $clear_iccp ) {
			$flags &= ~0x20;
		}
		$out[ $flag_pos ] = chr( $flags );
		return $out;
	}

	/**
	 * Decide whether a WebP chunk is removable.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data.
	 * @param string $mode Mode.
	 * @return bool
	 */
	private function drop_webp_chunk( $type, $data, $mode ) {
		if ( 'strip-all' === $mode ) {
			// `strip-all` is a compatibility name for the allowlisted removable
			// metadata mode. ICCP and unknown extension chunks can affect color
			// interpretation or decoder behavior, so preserve them byte-for-byte.
			return in_array( $type, array( 'EXIF', 'XMP ', 'C2PA', 'JUMB' ), true );
		}
		if ( in_array( $type, array( 'C2PA', 'JUMB' ), true ) ) {
			return true;
		}
		if ( in_array( $type, array( 'EXIF', 'XMP ' ), true ) ) {
			return $this->scanner->contains_ai_marker( $data );
		}
		if ( in_array( $type, array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' ), true ) ) {
			return false;
		}
		// Unknown chunks are outside the cleaner's ownership boundary. Marker
		// text in an opaque payload is not sufficient evidence to remove or
		// rewrite a binary chunk; retain its complete original framing and pad.
		return false;
	}
}
