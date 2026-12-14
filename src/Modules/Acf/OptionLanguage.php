<?php
/**
 * Option values per language for ACF options pages (docs/specs/acf-gallery-clone-options.md, ACF-20 to ACF-24),
 * used when the ACF module's `option_values` setting is `'language'` (docs/specs/acf-option-values.md).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * ACF stores an options page with the default post ID `options` as `options_<name>`. In a language other
 * than the default, this class sends that post ID to `options_<lang>`, so ACF itself writes and reads
 * `options_<lang>_<name>`, with its own reference check (ACF-20). A value never saved in that language
 * (no reference) is read from the default names (ACF-21). The language is always Polylang's current
 * language, never one named in the request (ACF-22); "all languages" and the default language keep ACF's
 * own names (ACF-22, ACF-23).
 *
 * Nothing here runs a query of its own: the language is read from Polylang, and the reference the fallback
 * checks is the one ACF has just read (ACF-24).
 */
final class OptionLanguage {

	/**
	 * The post IDs ACF uses for options (`option` is the alias `acf_get_valid_post_id()` turns into `options`).
	 */
	private const OPTION_IDS = array( 'options', 'option' );

	/**
	 * While true, the post ID is not sent to a language: the fallback reads the default names.
	 *
	 * @var bool
	 */
	private bool $bypass = false;

	/**
	 * The default language slug, read once per request; null until read.
	 *
	 * @var string|null
	 */
	private ?string $default = null;

	/**
	 * Adds the filters and the options page notice.
	 */
	public function register(): void {
		add_filter( 'acf/decode_post_id', array( $this, 'decode' ), 10, 2 );
		add_filter( 'acf/load_value', array( $this, 'fallback' ), PHP_INT_MAX, 3 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Sends the options post ID to the current language (ACF-20).
	 *
	 * @param mixed $props   Decoded `type` and `id`.
	 * @param mixed $post_id The post ID ACF decoded.
	 * @return mixed
	 */
	public function decode( $props, $post_id ) {
		unset( $post_id );
		if ( $this->bypass || ! is_array( $props ) || 'option' !== ( $props['type'] ?? null ) || ! in_array( $props['id'] ?? null, self::OPTION_IDS, true ) ) {
			return $props;
		}
		$lang = $this->language();
		if ( null !== $lang ) {
			$props['id'] = 'options_' . $lang;
		}
		return $props;
	}

	/**
	 * Reads the default-language value of a field never saved in the current language (ACF-21). A value
	 * saved empty has a reference, so it stays empty.
	 *
	 * @param mixed $value   Loaded value.
	 * @param mixed $post_id Post ID as passed to ACF.
	 * @param mixed $field   Field.
	 * @return mixed
	 */
	public function fallback( $value, $post_id, $field ) {
		if ( $this->bypass || ! in_array( $post_id, self::OPTION_IDS, true ) || ! is_array( $field ) || ! function_exists( 'acf_get_value' ) ) {
			return $value;
		}
		$name = (string) ( $field['name'] ?? '' );
		$lang = '' === $name ? null : $this->language();
		if ( null === $lang || false !== get_option( '_options_' . $lang . '_' . $name ) ) {
			return $value;
		}

		$this->bypass = true;
		try {
			$value = acf_get_value( 'options', $field );
		} finally {
			$this->bypass = false;
			// ACF keys its value store by the post ID it was given, which is `options` in every language.
			if ( function_exists( 'acf_get_store' ) ) {
				acf_get_store( 'values' )->remove( 'options:' . $name );
			}
		}
		return $value;
	}

	/**
	 * On an ACF options page, says where the values go: to the current language only (ACF-42), or to the
	 * default language when "all languages" is selected or the language's slug cannot be used in an
	 * option name (ACF-22).
	 */
	public function notice(): void {
		global $plugin_page;
		if ( ! is_string( $plugin_page ) || '' === $plugin_page || ! function_exists( 'acf_get_options_page' ) ) {
			return;
		}
		$page = acf_get_options_page( $plugin_page );
		if ( ! is_array( $page ) || ! in_array( $page['post_id'] ?? null, self::OPTION_IDS, true ) ) {
			return;
		}
		$current = pll_current_language();
		$default = self::language_name( $this->default_language() );
		if ( is_string( $current ) && ! str_contains( $current, '_' ) ) {
			if ( '' === $current || $current === $this->default_language() ) {
				return;
			}
			$message = sprintf(
				/* translators: 1: language name, 2: name of the default language. */
				__( 'The values on this page are saved for %1$s only. Other languages keep their own values. A field never saved in %1$s shows the value of the default language, %2$s.', 'companion-for-polylang' ),
				self::language_name( $current ),
				$default
			);
			echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
			return;
		}
		$message = is_string( $current )
			? sprintf(
				/* translators: 1: language name, 2: name of the default language. */
				__( 'The values on this page cannot be kept separately for %1$s, so the values of the default language, %2$s, are shown and saved.', 'companion-for-polylang' ),
				self::language_name( $current ),
				$default
			)
			: sprintf(
				/* translators: %s: name of the default language. */
				__( 'All languages are selected, so the values on this page are saved for the default language, %s. Choose a language in the admin bar to edit its values.', 'companion-for-polylang' ),
				$default
			);
		echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * The language option values go to, or null for ACF's own names: "all languages", the default
	 * language, or a slug with `_` (which would make `options_<slug>_<name>` ambiguous).
	 */
	private function language(): ?string {
		$current = pll_current_language();
		if ( ! is_string( $current ) || '' === $current || str_contains( $current, '_' ) || $current === $this->default_language() ) {
			return null;
		}
		return $current;
	}

	/**
	 * The default language slug, read once per request.
	 */
	private function default_language(): string {
		if ( null === $this->default ) {
			$default       = pll_default_language();
			$this->default = is_string( $default ) ? $default : '';
		}
		return $this->default;
	}

	/**
	 * A language's name, or its slug when Polylang has none.
	 *
	 * @param string $slug Language slug.
	 */
	public static function language_name( string $slug ): string {
		$slugs = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		$names = array_values( (array) pll_languages_list( array( 'fields' => 'name' ) ) );
		$i     = array_search( $slug, $slugs, true );
		return false === $i ? $slug : (string) ( $names[ $i ] ?? $slug );
	}
}
