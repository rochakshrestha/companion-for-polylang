<?php
/**
 * Marker for a module that is on until an administrator switches it off (docs/specs/health.md, "Contract").
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * A module's switch is the stored `cfpll_settings[modules][<id>]` when that key exists. When it does not,
 * the switch is on for a module that implements this interface and off for any other (CORE-04, HEALTH-13).
 */
interface EnabledByDefault extends ModuleInterface {
}
