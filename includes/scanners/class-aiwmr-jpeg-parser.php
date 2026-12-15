<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * JPEG XT and JUMBF parsing helpers.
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
 * Parses JPEG APP11 payloads without making authorship claims.
 */
final class JpegParser {
	/**
	 * A JPEG APP11 payload counts as C2PA only with a JUMBF superbox signature present.
	 *
	 * @param string $payload Segment payload.
	 * @return bool
	 */
	public function is_jumbf_payload( $payload ) {
		if ( ! is_string( $payload ) || strlen( $payload ) < 8 ) {
			return false;
		}
		$jpeg_xt_header = $this->parse_jpeg_xt_header( $payload );
		if ( false !== $jpeg_xt_header ) {
			$payload = substr( $payload, 8 );
		}
		$boxes = $this->parse_jumbf_boxes( $payload );
		if ( false === $boxes ) {
			return false;
		}
		foreach ( $boxes as $box ) {
			if ( 'jumb' !== $box['type'] ) {
				continue;
			}
			$inner_boxes = $this->parse_jumbf_boxes( $box['data'] );
			if ( false === $inner_boxes ) {
				continue;
			}
			foreach ( $inner_boxes as $inner_box ) {
				if ( 'c2pa' === $inner_box['type'] || ( 'jumd' === $inner_box['type'] && ( 0 === strpos( $inner_box['data'], 'c2pa' ) || 0 === strpos( $inner_box['data'], 'urn:c2pa:' ) ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Return APP11 segment ordinals belonging to confirmed C2PA enclosures.
	 *
	 * The ordinals are zero-based among APP11 segments before the JPEG scan.
	 * This keeps the cleaner independent from marker fill-byte formatting while
	 * allowing it to remove every segment in a confirmed JPEG XT enclosure.
	 *
	 * @param string $bytes JPEG bytes.
	 * @return array<int,bool>
	 */
	public function jpeg_c2pa_app11_indexes( $bytes ) {
		$segments = $this->collect_jpeg_app11_segments( $bytes );
		if ( false === $segments ) {
			return array();
		}

		return $this->find_c2pa_app11_indexes( $segments );
	}

	/**
	 * Find confirmed C2PA APP11 segment ordinals from parsed payloads.
	 *
	 * @param array $segments APP11 payload records.
	 * @return array<int,bool>
	 */
	public function find_c2pa_app11_indexes( $segments ) {
		$confirmed  = array();
		$candidates = array();

		foreach ( $segments as $index => $segment ) {
			$payload = isset( $segment['payload'] ) ? $segment['payload'] : '';
			if ( $this->is_jumbf_payload( $payload ) ) {
				$confirmed[ $index ] = true;
				continue;
			}

			$header = $this->parse_jpeg_xt_header( $payload );
			if ( false === $header ) {
				continue;
			}
			$key = bin2hex( $header['en'] );
			if ( 1 === $header['sequence'] ) {
				$store = substr( $payload, 8 );
				$box   = $this->parse_jumbf_box_header( $store );
				if ( false === $box || 'jumb' !== $box['type'] || strlen( $store ) > $box['size'] ) {
					continue;
				}

				$candidates[ $key ] = array(
					'indexes'   => array( $index ),
					'expected'  => 2,
					'declared'  => $box['size'],
					'header'    => substr( $store, 0, 8 ),
					'assembled' => $store,
				);
				if ( strlen( $store ) === $box['size'] ) {
					if ( $this->is_jumbf_payload( $store ) ) {
						$confirmed[ $index ] = true;
					}
					unset( $candidates[ $key ] );
				}
				continue;
			}

			if ( ! isset( $candidates[ $key ] ) || $header['sequence'] !== $candidates[ $key ]['expected'] ) {
				unset( $candidates[ $key ] );
				continue;
			}

			$candidate = $candidates[ $key ];
			$chunk     = substr( $payload, 8 );
			if ( strlen( $chunk ) >= 8 && 0 === strncmp( $chunk, $candidate['header'], 8 ) ) {
				$chunk = substr( $chunk, 8 );
			}
			$candidate['assembled'] .= $chunk;
			$candidate['indexes'][]  = $index;
			if ( strlen( $candidate['assembled'] ) > $candidate['declared'] ) {
				unset( $candidates[ $key ] );
				continue;
			}
			if ( strlen( $candidate['assembled'] ) === $candidate['declared'] ) {
				if ( $this->is_jumbf_payload( $candidate['assembled'] ) ) {
					foreach ( $candidate['indexes'] as $confirmed_index ) {
						$confirmed[ $confirmed_index ] = true;
					}
				}
				unset( $candidates[ $key ] );
				continue;
			}
			++$candidate['expected'];
			$candidates[ $key ] = $candidate;
		}

		return $confirmed;
	}

	/**
	 * Parse the JPEG XT APP11 framing header used by C2PA carriers.
	 *
	 * CI is the two-byte JP signature, En is the enclosure identifier, and Z
	 * is the one-based packet sequence number. The JUMBF box follows this
	 * eight-byte framing header.
	 *
	 * @param string $payload APP11 payload.
	 * @return array|false
	 */
	private function parse_jpeg_xt_header( $payload ) {
		if ( ! is_string( $payload ) || strlen( $payload ) < 8 || 'JP' !== substr( $payload, 0, 2 ) ) {
			return false;
		}

		$sequence = unpack( 'N', substr( $payload, 4, 4 ) );
		if ( false === $sequence || 1 > $sequence[1] ) {
			return false;
		}

		return array(
			'en'       => substr( $payload, 2, 2 ),
			'sequence' => (int) $sequence[1],
		);
	}

	/**
	 * Collect APP11 payloads from the JPEG header.
	 *
	 * @param string $bytes JPEG bytes.
	 * @return array|false
	 */
	private function collect_jpeg_app11_segments( $bytes ) {
		if ( ! is_string( $bytes ) || 0 !== strpos( $bytes, "\xFF\xD8\xFF" ) ) {
			return false;
		}

		$segments = array();
		$offset   = 2;
		$length   = strlen( $bytes );
		$items    = 0;
		while ( true ) {
			if ( $offset >= $length || 0xFF !== ord( $bytes[ $offset ] ) ) {
				return false;
			}
			if ( ++$items > ImageScanner::MAX_STRUCTURE_ITEMS ) {
				return false;
			}
			while ( $offset < $length && 0xFF === ord( $bytes[ $offset ] ) ) {
				++$offset;
			}
			if ( $offset >= $length ) {
				return false;
			}
			$marker = ord( $bytes[ $offset ] );
			++$offset;
			if ( 0xD9 === $marker || 0xDA === $marker ) {
				return $segments;
			}
			if ( 0x00 === $marker ) {
				return false;
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				continue;
			}
			if ( $offset + 2 > $length ) {
				return false;
			}
			$segment_length = unpack( 'n', substr( $bytes, $offset, 2 ) );
			if ( false === $segment_length || 2 > $segment_length[1] || $offset + $segment_length[1] > $length ) {
				return false;
			}
			if ( 0xEB === $marker ) {
				$segments[] = array(
					'payload' => substr( $bytes, $offset + 2, $segment_length[1] - 2 ),
				);
			}
			$offset += $segment_length[1];
		}
	}

	/**
	 * Parse a JUMBF box header without accepting open-ended or extended boxes.
	 *
	 * @param string $bytes Box bytes.
	 * @return array|false
	 */
	private function parse_jumbf_box_header( $bytes ) {
		if ( ! is_string( $bytes ) || strlen( $bytes ) < 8 ) {
			return false;
		}
		$size = unpack( 'N', substr( $bytes, 0, 4 ) );
		if ( false === $size || 8 > $size[1] ) {
			return false;
		}

		return array(
			'size' => (int) $size[1],
			'type' => substr( $bytes, 4, 4 ),
		);
	}

	/**
	 * Parse a complete sequence of JUMBF-style boxes.
	 *
	 * @param string $bytes Box sequence.
	 * @return array|false
	 */
	private function parse_jumbf_boxes( $bytes ) {
		$boxes  = array();
		$offset = 0;
		$length = strlen( $bytes );
		while ( $offset < $length ) {
			if ( $offset + 8 > $length ) {
				return false;
			}
			$size = unpack( 'N', substr( $bytes, $offset, 4 ) )[1];
			$type = substr( $bytes, $offset + 4, 4 );
			if ( $size < 8 || $size > $length - $offset ) {
				return false;
			}
			$boxes[] = array(
				'type' => $type,
				'data' => substr( $bytes, $offset + 8, $size - 8 ),
			);
			$offset += $size;
		}
		return $offset === $length ? $boxes : false;
	}
}
