<?php
/**
 * Translates stored field values with TranslatePress's own matching, keeping the stored markup.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * TranslatePress keys its dictionary by text nodes as the front end renders them (docs/specs/tp-import.md,
 * "How TranslatePress stores translations"). This class renders each stored value the way the front end does
 * for matching purposes, hands the HTML to a translator (TranslatePress's `translate_page()`, run in the
 * TranslatePress context), and maps the result back onto the stored value:
 *
 * - Text is texturized (`wptexturize()`) before matching, as titles and content are on the front end.
 * - In content without block markup (classic content, ACF textareas and WYSIWYG fields), a newline inside
 *   text splits the node, and a blank line at the top level starts a paragraph, as `wpautop()` does. Those
 *   breaks are added for matching only and never written back (TPI-05 `classic`, TPI-07).
 * - Tags, attributes and block comments are always written back from the stored value, so links stay as
 *   stored even though TranslatePress rewrites them, and markup is byte-identical (TPI-05).
 * - A text node TranslatePress left alone is written back as stored, not as its texturized form.
 * - Where TranslatePress replaced the inside of an element with a translation block (a row of `block_type`
 *   1 spanning inline markup), that translated inside is written as TranslatePress returned it.
 *
 * It has no TranslatePress dependency itself: the translator is a callable.
 */
final class ContentTranslator {

	/**
	 * Splits HTML into comments, tags and text.
	 */
	private const SPLIT = '/(<!--.*?-->|<[^>]*>)/s';

	/**
	 * Tags that never contain anything.
	 */
	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/**
	 * How far ahead the alignment looks for a tag it lost.
	 */
	private const WINDOW = 64;

	/**
	 * Translator: HTML in, translated HTML out.
	 *
	 * @var callable(string): string
	 */
	private $translator;


	/**
	 * Constructor.
	 *
	 * @param callable(string): string $translator Translates an HTML string.
	 */
	public function __construct( callable $translator ) {
		$this->translator = $translator;
	}

	/**
	 * Translates several fields in one call to the translator.
	 *
	 * Each field is `[ 'value' => stored value, 'mode' => 'text'|'html', 'raw' => bool ]`. `text` is plain text
	 * such as a title; `html` is markup, classic when it has no block comments. With `raw`, a field that comes
	 * back with nothing translated is tried again without texturizing (an ACF text field, which ACF prints raw).
	 *
	 * The result per field: the value to store, whether anything was translated, and the misses: the position
	 * of each untranslated text node in the field and its text.
	 *
	 * @param array<string, array{value: string, mode: string, raw?: bool}> $fields Fields by name.
	 * @return array<string, array{value: string, translated: bool, misses: list<array{position: int, text: string}>}>
	 */
	public function translate( array $fields ): array {
		$out = $this->pass( $fields, true );

		$again = array();
		foreach ( $fields as $name => $field ) {
			if ( ! empty( $field['raw'] ) && ! $out[ $name ]['translated'] && array() !== $out[ $name ]['misses'] ) {
				$again[ $name ] = $field;
			}
		}
		if ( array() !== $again ) {
			foreach ( $this->pass( $again, false ) as $name => $result ) {
				if ( $result['translated'] ) {
					$out[ $name ] = $result;
				}
			}
		}
		return $out;
	}

	/**
	 * One call to the translator for a set of fields.
	 *
	 * @param array<string, array{value: string, mode: string, raw?: bool}> $fields    Fields.
	 * @param bool                                                          $texturize Whether text is texturized for matching.
	 * @return array<string, array{value: string, translated: bool, misses: list<array{position: int, text: string}>}>
	 */
	private function pass( array $fields, bool $texturize ): array {
		$tokens = array();
		$index  = 0;
		foreach ( $fields as $field ) {
			$tokens[] = array(
				'type'  => 'tag',
				'raw'   => '<div data-cfpll-field="' . $index . '">',
				'emit'  => '',
				'field' => $index,
				'open'  => true,
			);
			$value    = (string) $field['value'];
			$classic  = 'html' === $field['mode'] && ! str_contains( $value, '<!-- wp:' );
			foreach ( $this->source_tokens( $value, $classic, $index ) as $token ) {
				$tokens[] = $token;
			}
			$tokens[] = array(
				'type'  => 'tag',
				'raw'   => '</div>',
				'emit'  => '',
				'field' => $index,
				'close' => true,
			);
			++$index;
		}

		$html = implode( '', array_column( $tokens, 'raw' ) );
		if ( $texturize ) {
			$texturized = self::split( wptexturize( $html ) );
			if ( count( $texturized ) === count( $tokens ) ) {
				foreach ( $texturized as $i => $piece ) {
					$tokens[ $i ]['raw'] = $piece;
				}
			} else {
				foreach ( $tokens as $i => $token ) {
					if ( 'text' === $token['type'] ) {
						$tokens[ $i ]['raw'] = wptexturize( $token['raw'] );
					}
				}
			}
			$html = implode( '', array_column( $tokens, 'raw' ) );
		}

		$translated = self::split( (string) call_user_func( $this->translator, $html ) );
		$result     = $this->align( $tokens, $translated );

		$names = array_keys( $fields );
		$out   = array();
		foreach ( $names as $i => $name ) {
			$out[ $name ] = $result[ $i ] ?? array(
				'value'      => (string) $fields[ $name ]['value'],
				'translated' => false,
				'misses'     => array(),
			);
		}
		return $out;
	}

	/**
	 * The tokens of a stored value, each with what to write back for it. Classic values get the breaks
	 * `wpautop()` would make, as synthetic tags that write back the stored whitespace.
	 *
	 * @param string $value   Stored value.
	 * @param bool   $classic Whether newlines split text, as in content without block markup.
	 * @param int    $field   Field index.
	 * @return list<array<string, mixed>>
	 */
	private function source_tokens( string $value, bool $classic, int $field ): array {
		$tokens = array();
		if ( $classic ) {
			$tokens[] = self::synthetic( '<p>', '', $field );
		}
		$depth = 0;
		foreach ( self::split( $value ) as $piece ) {
			if ( '' === $piece ) {
				continue;
			}
			if ( '<' === $piece[0] ) {
				$tokens[] = array(
					'type'  => 'tag',
					'raw'   => $piece,
					'emit'  => $piece,
					'field' => $field,
				);
				$depth   += self::depth_change( $piece );
				$depth    = max( 0, $depth );
				continue;
			}
			if ( ! $classic ) {
				$tokens[] = self::text( $piece, $field );
				continue;
			}
			$parts = preg_split( '/(\s*\n\s*)/', $piece, -1, PREG_SPLIT_DELIM_CAPTURE );
			$parts = is_array( $parts ) ? $parts : array( $piece );
			$last  = count( $parts ) - 1;
			foreach ( $parts as $i => $part ) {
				if ( 0 === $i % 2 ) {
					if ( '' !== $part ) {
						$tokens[] = self::text( $part, $field );
					}
					continue;
				}
				$edge = '' === $parts[ $i - 1 ] || ( $i + 1 <= $last && '' === $parts[ $i + 1 ] );
				if ( $edge ) {
					$tokens[] = self::text( $part, $field ); // Whitespace next to a tag: kept as text, not a break.
				} elseif ( 0 === $depth && substr_count( $part, "\n" ) > 1 ) {
					$tokens[] = self::synthetic( '</p>', $part, $field );
					$tokens[] = self::synthetic( '<p>', '', $field );
				} else {
					$tokens[] = self::synthetic( '<br>', $part, $field );
				}
			}
		}
		if ( $classic ) {
			$tokens[] = self::synthetic( '</p>', '', $field );
		}
		return $tokens;
	}

	/**
	 * Matches the translated tokens to the sent ones and builds each field's value.
	 *
	 * @param array<int, array<string, mixed>> $sent       Tokens sent.
	 * @param array<int, string>               $translated Tokens of the translated HTML.
	 * @return array<int, array{value: string, translated: bool, misses: list<array{position: int, text: string}>}>
	 */
	private function align( array $sent, array $translated ): array {
		$pairs   = $this->anchor_pairs( $sent, $translated );
		$pairs[] = array( count( $sent ), count( $translated ) );

		$replaced = array(); // Sent index => translated HTML written in its place ('' for the rest of the region).
		$texts    = array(); // Sent text index => translated text.
		$prev_h   = -1;
		$prev_t   = -1;
		foreach ( $pairs as list( $h_at, $t_at ) ) {
			$h_run  = $h_at - $prev_h > 1 ? range( $prev_h + 1, $h_at - 1 ) : array();
			$t_run  = $t_at - $prev_t > 1 ? range( $prev_t + 1, $t_at - 1 ) : array();
			$prev_h = $h_at;
			$prev_t = $t_at;
			$this->compare_run( $sent, $translated, $h_run, $t_run, $replaced, $texts );
		}

		$out = array();
		foreach ( $sent as $i => $token ) {
			$field = (int) $token['field'];
			if ( ! isset( $out[ $field ] ) ) {
				$out[ $field ] = array(
					'value'      => '',
					'translated' => false,
					'misses'     => array(),
					'position'   => 0,
				);
			}
			if ( ! empty( $token['open'] ) || ! empty( $token['close'] ) ) {
				continue;
			}
			if ( array_key_exists( $i, $replaced ) ) {
				$out[ $field ]['value']     .= $replaced[ $i ];
				$out[ $field ]['translated'] = $out[ $field ]['translated'] || '' !== $replaced[ $i ];
				if ( 'text' === $token['type'] ) {
					++$out[ $field ]['position'];
				}
				continue;
			}
			if ( 'text' !== $token['type'] ) {
				$out[ $field ]['value'] .= (string) $token['emit'];
				continue;
			}
			$position = $out[ $field ]['position']++;
			if ( isset( $texts[ $i ] ) && $texts[ $i ] !== $token['raw'] ) {
				$out[ $field ]['value']     .= $texts[ $i ];
				$out[ $field ]['translated'] = true;
				continue;
			}
			$out[ $field ]['value'] .= (string) $token['emit'];
			$text                    = self::visible( (string) $token['emit'] );
			if ( '' !== $text && preg_match( '/\p{L}/u', $text ) ) {
				$out[ $field ]['misses'][] = array(
					'position' => $position,
					'text'     => $text,
				);
			}
		}
		foreach ( $out as $field => $result ) {
			unset( $out[ $field ]['position'] );
		}
		return $out;
	}

	/**
	 * Compares the tokens between two matched anchors.
	 *
	 * @param array<int, array<string, mixed>> $sent       Sent tokens.
	 * @param array<int, string>               $translated Translated tokens.
	 * @param int[]                            $h_run      Sent indexes in the run.
	 * @param int[]                            $t_run      Translated indexes in the run.
	 * @param array<int, string>               $replaced   Replaced regions (by reference).
	 * @param array<int, string>               $texts      Translated texts (by reference).
	 */
	private function compare_run( array $sent, array $translated, array $h_run, array $t_run, array &$replaced, array &$texts ): void {
		if ( array() === $h_run ) {
			return;
		}
		$h_raw = '';
		foreach ( $h_run as $i ) {
			$h_raw .= (string) $sent[ $i ]['raw'];
		}
		$t_raw = '';
		foreach ( $t_run as $j ) {
			$t_raw .= $translated[ $j ];
		}
		if ( $h_raw === $t_raw ) {
			return;
		}

		$h_text = array_values( array_filter( $h_run, static fn( $i ) => 'text' === $sent[ $i ]['type'] ) );
		$t_text = array_values( array_filter( $t_run, static fn( $j ) => ! self::is_markup( $translated[ $j ] ) ) );
		if ( count( $h_text ) === count( $h_run ) && count( $t_text ) === count( $t_run ) && count( $h_text ) === count( $t_text ) ) {
			foreach ( $h_text as $k => $i ) {
				$texts[ $i ] = $translated[ $t_text[ $k ] ];
			}
			return;
		}

		// A translation block replaced the inside of an element: write what TranslatePress returned.
		$first = true;
		foreach ( $h_run as $i ) {
			$replaced[ $i ] = $first ? $t_raw : '';
			$first          = false;
		}
	}

	/**
	 * Pairs of matched tags and comments, sent index => translated index, in order. Tags match by name;
	 * TranslatePress changes attributes (links, classes) but not which elements there are.
	 *
	 * @param array<int, array<string, mixed>> $sent       Sent tokens.
	 * @param array<int, string>               $translated Translated tokens.
	 * @return list<array{0: int, 1: int}>
	 */
	private function anchor_pairs( array $sent, array $translated ): array {
		$h = array();
		foreach ( $sent as $i => $token ) {
			if ( 'text' !== $token['type'] ) {
				$h[] = array( $i, self::key( (string) $token['raw'] ) );
			}
		}
		$t = array();
		foreach ( $translated as $j => $piece ) {
			if ( self::is_markup( $piece ) ) {
				$t[] = array( $j, self::key( $piece ) );
			}
		}

		$pairs = array();
		$a     = 0;
		$b     = 0;
		$na    = count( $h );
		$nb    = count( $t );
		while ( $a < $na && $b < $nb ) {
			if ( $h[ $a ][1] === $t[ $b ][1] ) {
				$pairs[] = array( $h[ $a ][0], $t[ $b ][0] );
				++$a;
				++$b;
				continue;
			}
			$skip_t = null;
			for ( $k = 1; $k <= self::WINDOW && $b + $k < $nb; $k++ ) {
				if ( $t[ $b + $k ][1] === $h[ $a ][1] ) {
					$skip_t = $k;
					break;
				}
			}
			$skip_h = null;
			for ( $k = 1; $k <= self::WINDOW && $a + $k < $na; $k++ ) {
				if ( $h[ $a + $k ][1] === $t[ $b ][1] ) {
					$skip_h = $k;
					break;
				}
			}
			if ( null === $skip_t && null === $skip_h ) {
				++$a;
				++$b;
			} elseif ( null === $skip_h || ( null !== $skip_t && $skip_t <= $skip_h ) ) {
				$b += $skip_t;
			} else {
				$a += $skip_h;
			}
		}
		return $pairs;
	}

	/**
	 * What a tag or comment is matched by: a comment by its text, a tag by its name.
	 *
	 * @param string $piece Tag or comment.
	 */
	private static function key( string $piece ): string {
		if ( str_starts_with( $piece, '<!--' ) ) {
			return $piece;
		}
		return preg_match( '#^<\s*(/?)\s*([a-zA-Z0-9:-]+)#', $piece, $m ) ? $m[1] . strtolower( $m[2] ) : $piece;
	}

	/**
	 * Whether a piece is a tag or a comment.
	 *
	 * @param string $piece Piece.
	 */
	private static function is_markup( string $piece ): bool {
		return '' !== $piece && '<' === $piece[0];
	}

	/**
	 * How a tag changes the nesting depth.
	 *
	 * @param string $piece Tag or comment.
	 */
	private static function depth_change( string $piece ): int {
		if ( str_starts_with( $piece, '<!' ) || str_starts_with( $piece, '<?' ) || str_ends_with( $piece, '/>' ) ) {
			return 0;
		}
		$key = self::key( $piece );
		$tag = ltrim( $key, '/' );
		if ( in_array( $tag, self::VOID, true ) ) {
			return 0;
		}
		return str_starts_with( $key, '/' ) ? -1 : 1;
	}

	/**
	 * Splits HTML into pieces, keeping empty text between tags out.
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	private static function split( string $html ): array {
		$pieces = preg_split( self::SPLIT, $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		return is_array( $pieces ) ? $pieces : array( $html );
	}

	/**
	 * A text token.
	 *
	 * @param string $text  Stored text.
	 * @param int    $field Field index.
	 * @return array<string, mixed>
	 */
	private static function text( string $text, int $field ): array {
		return array(
			'type'  => 'text',
			'raw'   => $text,
			'emit'  => $text,
			'field' => $field,
		);
	}

	/**
	 * A tag added for matching only, which writes back `$emit`.
	 *
	 * @param string $tag   Tag sent.
	 * @param string $emit  What is written back for it.
	 * @param int    $field Field index.
	 * @return array<string, mixed>
	 */
	private static function synthetic( string $tag, string $emit, int $field ): array {
		return array(
			'type'      => 'tag',
			'raw'       => $tag,
			'emit'      => $emit,
			'field'     => $field,
			'synthetic' => true,
		);
	}

	/**
	 * Text as a reader sees it: entities decoded, whitespace (non-breaking spaces too) collapsed and trimmed.
	 *
	 * @param string $text Text.
	 */
	public static function visible( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		return trim( $text );
	}
}
