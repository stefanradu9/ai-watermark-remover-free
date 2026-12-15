<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Read-only scanner for hidden Unicode carriers.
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
 * Detects hidden Unicode carriers in text.
 */
final class TextScanner {
	/**
	 * Functional formatting controls: legitimate in bidi text, math, and typography,
	 * so they are reported for review but never auto-removed.
	 *
	 * @var array<int,string>
	 */
	private $ambiguous = array(
		0x00AD => 'SOFT HYPHEN',
		0x180E => 'MONGOLIAN VOWEL SEPARATOR',
		0x061C => 'ARABIC LETTER MARK',
		0x200E => 'LEFT-TO-RIGHT MARK',
		0x200F => 'RIGHT-TO-LEFT MARK',
		0x200C => 'ZERO WIDTH NON-JOINER',
		0x200D => 'ZERO WIDTH JOINER',
		0x202A => 'LEFT-TO-RIGHT EMBEDDING',
		0x202B => 'RIGHT-TO-LEFT EMBEDDING',
		0x202C => 'POP DIRECTIONAL FORMATTING',
		0x202D => 'LEFT-TO-RIGHT OVERRIDE',
		0x202E => 'RIGHT-TO-LEFT OVERRIDE',
		0x2060 => 'WORD JOINER',
		0x2061 => 'FUNCTION APPLICATION',
		0x2062 => 'INVISIBLE TIMES',
		0x2063 => 'INVISIBLE SEPARATOR',
		0x2064 => 'INVISIBLE PLUS',
		0x2066 => 'LEFT-TO-RIGHT ISOLATE',
		0x2067 => 'RIGHT-TO-LEFT ISOLATE',
		0x2068 => 'FIRST STRONG ISOLATE',
		0x2069 => 'POP DIRECTIONAL ISOLATE',
	);

	/**
	 * Carriers removed on sight only when they are established invisible carriers.
	 *
	 * @var array<int,string>
	 */
	private $confirmed = array();

	/**
	 * Zero-width characters that only evidence a watermark when they appear
	 * in runs or mid-word; ZWJ/ZWNJ are always preserved for shaping and emoji.
	 *
	 * @var array<int,int>
	 */
	private $zero_width = array(
		0x200B,
		0xFEFF,
	);

	/**
	 * Inspect text without changing it.
	 *
	 * @param string $text Text.
	 * @return array
	 */
	public function inspect( $text ) {
		$findings = array();

		foreach ( $this->confirmed as $codepoint => $label ) {
			$count = substr_count( $text, self::codepoint( $codepoint ) );
			if ( $count > 0 ) {
				$findings[] = array(
					'codepoint'  => sprintf( 'U+%04X', $codepoint ),
					'label'      => $label,
					'count'      => $count,
					'confidence' => 'confirmed',
				);
			}
		}

		$run_count = $this->zero_width_run_count( $text );
		if ( $run_count > 0 ) {
			$findings[] = array(
				'codepoint'  => 'U+200B/U+FEFF',
				'label'      => 'ZERO WIDTH RUN',
				'count'      => $run_count,
				'confidence' => 'confirmed',
			);
		}

		foreach ( $this->ambiguous as $codepoint => $label ) {
			$count = substr_count( $text, self::codepoint( $codepoint ) );
			if ( $count > 0 ) {
				$findings[] = array(
					'codepoint'  => sprintf( 'U+%04X', $codepoint ),
					'label'      => $label,
					'count'      => $count,
					'confidence' => 'ambiguous',
				);
			}
		}

		return array(
			'kind'              => 'text',
			'suspicious'        => ! empty( $findings ),
			'findings'          => $findings,
			'finding_count'     => count( $findings ),
			'input_hash'        => hash( 'sha256', $text ),
			'raw_content_saved' => false,
		);
	}

	/**
	 * Count zero-width characters that belong to a removable signature:
	 * runs of three or more, or a BOM/zero-width no-break character embedded between letters/digits.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public function zero_width_run_count( $text ) {
		$class = $this->zero_width_class();
		$count = 0;

		// All matched codepoints encode to three UTF-8 bytes.
		if ( preg_match_all( '/[' . $class . ']{3,}/u', $text, $matches ) ) {
			foreach ( $matches[0] as $run ) {
				$count += intdiv( strlen( $run ), 3 );
			}
		}

		if ( preg_match_all( '/[\p{L}\p{N}]\x{FEFF}(?=[\p{L}\p{N}])/u', $text, $matches ) ) {
			$count += count( $matches[0] );
		}

		return $count;
	}

	/**
	 * Return a UTF-8 codepoint without mbstring.
	 *
	 * @param int $codepoint Codepoint.
	 * @return string
	 */
	public static function codepoint( $codepoint ) {
		if ( $codepoint < 0x80 ) {
			return chr( $codepoint );
		}
		if ( $codepoint < 0x800 ) {
			return chr( 0xC0 | ( $codepoint >> 6 ) ) . chr( 0x80 | ( $codepoint & 0x3F ) );
		}
		if ( $codepoint < 0x10000 ) {
			return chr( 0xE0 | ( $codepoint >> 12 ) ) . chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		return chr( 0xF0 | ( $codepoint >> 18 ) ) . chr( 0x80 | ( ( $codepoint >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) );
	}

	/**
	 * Expose the ambiguous carriers kept for manual review.
	 *
	 * @return array<int,string>
	 */
	public function ambiguous_carriers() {
		return $this->ambiguous;
	}

	/**
	 * Expose the unconditionally removable single carriers.
	 *
	 * @return array<int,string>
	 */
	public function confirmed_carriers() {
		return $this->confirmed;
	}

	/**
	 * Expose the zero-width codepoints subject to run/mid-word evidence rules.
	 *
	 * @return array<int,int>
	 */
	public function zero_width_codepoints() {
		return $this->zero_width;
	}

	/**
	 * Build a PCRE character class of the zero-width codepoints.
	 *
	 * @return string
	 */
	public function zero_width_class() {
		$class = '';
		foreach ( $this->zero_width as $codepoint ) {
			$class .= sprintf( '\x{%X}', $codepoint );
		}
		return $class;
	}
}
