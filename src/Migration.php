<?php
/**
 * Moves settings stored under the plugin's former name, Toolkit for Polylang.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang;

defined( 'ABSPATH' ) || exit;

/**
 * Releases up to 0.1.0 were called Toolkit for Polylang and stored `tkpll_settings` and `tkpll_secrets`.
 * run() copies each one to its new name once and deletes the old option (CORE-13).
 */
final class Migration {

	/**
	 * Former option name => current option name.
	 *
	 * @var array<string, string>
	 */
	public const LEGACY_OPTIONS = array(
		'tkpll_settings' => Options::OPTION_NAME,
		'tkpll_secrets'  => Options::SECRETS_NAME,
	);

	/**
	 * Copies each former option whose new option does not exist yet, then deletes the former one.
	 * An existing new option is never overwritten. Secrets stay out of autoload.
	 */
	public static function run(): void {
		foreach ( self::LEGACY_OPTIONS as $legacy => $current ) {
			if ( false !== get_option( $current ) ) {
				continue;
			}
			$value = get_option( $legacy );
			if ( false === $value ) {
				continue;
			}
			add_option( $current, $value, '', Options::SECRETS_NAME !== $current );
			delete_option( $legacy );
		}
	}
}
