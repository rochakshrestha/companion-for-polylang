<?php
/**
 * Maps post, attachment and term IDs to their translations (docs/specs/acf.md, ACF-02, ACF-03, ACF-08).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * An ID keeps its PHP type: an integer stays an integer and a numeric string stays a numeric string, so
 * Polylang's live sync still finds the mapped previous value on the translation (ACF-02). Anything that
 * is not a positive whole number, an ID of no object, an object of an untranslated type and an object
 * without a translation in the target language come back unchanged.
 *
 * Results are kept until reset(), which the module calls at the start of each copy, sync and
 * duplication, so one copy looks up each distinct object once whatever the number of rows (ACF-12).
 */
final class IdMapper {

	/**
	 * Polylang adapter.
	 *
	 * @var Adapter
	 */
	private Adapter $polylang;

	/**
	 * Translation IDs (0: none) by kind, source ID, language, read check and user.
	 *
	 * @var array<string, int>
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param Adapter $polylang Polylang adapter.
	 */
	public function __construct( Adapter $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Forgets the translations looked up so far.
	 */
	public function reset(): void {
		$this->memo = array();
	}

	/**
	 * A post or attachment ID mapped to its translation.
	 *
	 * With `$check` and a logged-in user, a translation that user cannot `read_post` is not used (ACF-08).
	 *
	 * @param mixed  $value Stored value.
	 * @param string $lang  Target language slug.
	 * @param bool   $check Whether the read rule applies (copy mode and duplication).
	 * @return mixed
	 */
	public function post( $value, string $lang, bool $check ) {
		$id = self::id( $value );
		if ( null === $id ) {
			return $value;
		}
		$user = $check ? get_current_user_id() : 0;
		$memo = 'p|' . $id . '|' . $lang . '|' . $user;
		if ( ! isset( $this->memo[ $memo ] ) ) {
			$this->memo[ $memo ] = $this->post_translation( $id, $lang, $user );
		}
		return self::typed( $value, $this->memo[ $memo ] );
	}

	/**
	 * A term ID mapped to its translation. Terms have no read capability, so there is no read rule.
	 *
	 * @param mixed  $value Stored value.
	 * @param string $lang  Target language slug.
	 * @return mixed
	 */
	public function term( $value, string $lang ) {
		$id = self::id( $value );
		if ( null === $id ) {
			return $value;
		}
		$memo = 't|' . $id . '|' . $lang;
		if ( ! isset( $this->memo[ $memo ] ) ) {
			$this->memo[ $memo ] = $this->term_translation( $id, $lang );
		}
		return self::typed( $value, $this->memo[ $memo ] );
	}

	/**
	 * Translation of a post of a translated type, or 0.
	 *
	 * @param int    $id   Source ID.
	 * @param string $lang Target language slug.
	 * @param int    $user User the read rule applies to, 0 for none.
	 */
	private function post_translation( int $id, string $lang, int $user ): int {
		$post = get_post( $id );
		if ( ! $post || ! $this->polylang->is_translated_post_type( $post->post_type ) ) {
			return 0;
		}
		$tr = pll_get_post( $id, $lang );
		$tr = is_numeric( $tr ) ? (int) $tr : 0;
		if ( $tr <= 0 || $tr === $id ) {
			return 0;
		}
		if ( $user > 0 && ! current_user_can( 'read_post', $tr ) ) {
			return 0;
		}
		return $tr;
	}

	/**
	 * Translation of a term of a translated taxonomy, or 0.
	 *
	 * @param int    $id   Source term ID.
	 * @param string $lang Target language slug.
	 */
	private function term_translation( int $id, string $lang ): int {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term || ! $this->polylang->is_translated_taxonomy( $term->taxonomy ) ) {
			return 0;
		}
		$tr = pll_get_term( $id, $lang );
		$tr = is_numeric( $tr ) ? (int) $tr : 0;
		return $tr > 0 && $tr !== $id ? $tr : 0;
	}

	/**
	 * The ID a value holds: a positive integer or a string of digits without a leading zero.
	 *
	 * @param mixed $value Value.
	 */
	private static function id( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $value ) ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * The translation in the type of the stored value, or the value when there is none.
	 *
	 * @param mixed $value Stored value (an integer or a numeric string).
	 * @param int   $tr    Translation ID, 0 for none.
	 * @return mixed
	 */
	private static function typed( $value, int $tr ) {
		if ( 0 === $tr ) {
			return $value;
		}
		return is_int( $value ) ? $tr : (string) $tr;
	}
}
