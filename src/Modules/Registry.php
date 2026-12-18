<?php
/**
 * Holds the available modules and boots the enabled ones.
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules;

use CompanionForPolylang\Dependency;
use CompanionForPolylang\Modules\Acf\AcfModule;
use CompanionForPolylang\Modules\BlockIds\BlockIdsModule;
use CompanionForPolylang\Modules\Bulk\BulkModule;
use CompanionForPolylang\Modules\Chrome\ChromeModule;
use CompanionForPolylang\Modules\Status\StatusModule;
use CompanionForPolylang\Modules\Mt\MtModule;
use CompanionForPolylang\Modules\Tpi\TpiBundleModule;
use CompanionForPolylang\Modules\Tpi\TpiModule;
use CompanionForPolylang\Modules\Xliff\XliffModule;
use CompanionForPolylang\Modules\Dup\DupModule;
use CompanionForPolylang\Modules\Health\HealthModule;
use CompanionForPolylang\Modules\Media\MediaModule;
use CompanionForPolylang\Modules\Slug\SlugModule;
use CompanionForPolylang\Modules\Sync\SyncModule;
use CompanionForPolylang\Polylang\Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * Module registry.
 */
final class Registry {

	/**
	 * Ids no module may take: `modules` holds the on/off switches in `cfpll_settings`.
	 */
	public const RESERVED_IDS = array( 'modules' );

	/**
	 * Modules keyed by id.
	 *
	 * @var array<string, ModuleInterface>
	 */
	private array $modules = array();

	/**
	 * Ids of modules that were booted.
	 *
	 * @var string[]
	 */
	private array $booted = array();

	/**
	 * Ids of enabled modules held back because Polylang Pro is active.
	 *
	 * @var string[]
	 */
	private array $blocked_by_pro = array();

	/**
	 * Constructor.
	 *
	 * @param iterable $modules Candidate modules. Anything that is not a ModuleInterface, or has an invalid or duplicate id, is ignored.
	 *
	 * @phpstan-param iterable<mixed> $modules
	 */
	public function __construct( iterable $modules ) {
		foreach ( $modules as $module ) {
			if ( ! $module instanceof ModuleInterface ) {
				continue;
			}
			$id = $module->id();
			if ( ! preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $id ) || isset( $this->modules[ $id ] ) || in_array( $id, self::RESERVED_IDS, true ) ) {
				continue;
			}
			$this->modules[ $id ] = $module;
		}
	}

	/**
	 * Builds the registry from the built-in modules plus the `cfpll_modules` filter.
	 */
	public static function from_filter(): self {
		/**
		 * Filters the list of Companion modules.
		 *
		 * @param ModuleInterface[] $modules Built-in modules.
		 */
		$modules = apply_filters( 'cfpll_modules', self::builtin() );

		return new self( is_iterable( $modules ) ? $modules : array() );
	}

	/**
	 * Built-in modules. Each milestone adds its module here.
	 *
	 * @return ModuleInterface[]
	 */
	public static function builtin(): array {
		return array(
			new DupModule(),
			new BulkModule(),
			new MediaModule(),
			new SyncModule(),
			new AcfModule(),
			new BlockIdsModule(),
			new SlugModule(),
			new HealthModule(),
			new StatusModule(),
			new TpiModule(),
			new TpiBundleModule(),
			new ChromeModule(),
			new XliffModule(),
			new MtModule(),
		);
	}

	/**
	 * All registered modules keyed by id.
	 *
	 * @return array<string, ModuleInterface>
	 */
	public function all(): array {
		return $this->modules;
	}

	/**
	 * Registered modules that have their own settings, keyed by id, in registry order.
	 *
	 * @return array<string, HasSettings>
	 */
	public function with_settings(): array {
		$out = array();
		foreach ( $this->modules as $id => $module ) {
			if ( $module instanceof HasSettings ) {
				$out[ $id ] = $module;
			}
		}
		return $out;
	}

	/**
	 * Registered module ids.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->modules );
	}

	/**
	 * Whether a module's switch is on: the stored switch when there is one, otherwise on only for a module
	 * that implements EnabledByDefault.
	 *
	 * @param array<string, bool> $stored Stored switches, module id => flag.
	 * @param string              $id     Module id.
	 */
	public function switched_on( array $stored, string $id ): bool {
		if ( array_key_exists( $id, $stored ) ) {
			return ! empty( $stored[ $id ] );
		}
		return isset( $this->modules[ $id ] ) && $this->modules[ $id ] instanceof EnabledByDefault;
	}

	/**
	 * Boots every enabled module that is allowed to run.
	 *
	 * @param array<string, bool> $enabled Stored switches, module id => enabled flag (see switched_on()).
	 * @param string              $status  A Dependency status.
	 * @param Adapter             $polylang Polylang adapter passed to modules.
	 * @return string[] Ids of the modules booted by this call.
	 */
	public function boot( array $enabled, string $status, Adapter $polylang ): array {
		if ( ! Dependency::can_boot( $status ) ) {
			return array();
		}

		$booted_now = array();
		foreach ( $this->modules as $id => $module ) {
			if ( ! $this->switched_on( $enabled, $id ) || in_array( $id, $this->booted, true ) ) {
				continue;
			}
			if ( Dependency::PRO_ACTIVE === $status && $module->overlaps_pro() ) {
				$this->blocked_by_pro[] = $id;
				continue;
			}
			$module->register( $polylang );
			$this->booted[] = $id;
			$booted_now[]   = $id;
		}

		return $booted_now;
	}

	/**
	 * Ids of modules booted so far.
	 *
	 * @return string[]
	 */
	public function booted(): array {
		return $this->booted;
	}

	/**
	 * Ids of enabled modules held back because Polylang Pro is active.
	 *
	 * @return string[]
	 */
	public function blocked_by_pro(): array {
		return array_values( array_unique( $this->blocked_by_pro ) );
	}
}
