<?php
/**
 * Fetches a sample of the site's own pages and reads what HEALTH checks (docs/specs/health.md, HEALTH-02, HEALTH-17).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Health;

defined( 'ABSPATH' ) || exit;

/**
 * One run: every language home, then up to three recent translated posts per language, then the hreflang
 * targets on the site's own hosts. Each URL is fetched once, as a logged-out visitor, without following
 * redirects. A run stops after 30 fetches, starts no fetch more than 20 seconds after it began, and stops
 * after the homes when none of them answers.
 *
 * @phpstan-type Alternate array{code: string, href: string}
 * @phpstan-type Page array{error: string, code: int, location: string, noindex: bool, lang: string, canonical: string, alternates: list<Alternate>}
 * @phpstan-type Sampled array{lang: string, group: array<string, string>}
 * @phpstan-type Scan array{languages: array<string, array{name: string, locale: string}>, homes: array<string, string>, sampled: array<string, Sampled>, pages: array<string, Page>, limited: bool, stopped: bool, unreachable: bool}
 */
final class Scanner {

	public const MAX_FETCHES        = 30;
	public const TIME_BUDGET        = 20.0;
	public const TIMEOUT            = 5;
	public const POSTS_PER_LANGUAGE = 3;

	/**
	 * When the run began, on the HEALTH clock.
	 *
	 * @var float
	 */
	private float $start = 0.0;

	/**
	 * Fetched pages by URL, in fetch order.
	 *
	 * @var array<string, Page>
	 */
	private array $pages = array();

	/**
	 * Whether a fetch was skipped because of the fetch limit.
	 *
	 * @var bool
	 */
	private bool $limited = false;

	/**
	 * Whether a fetch was skipped because of the time budget.
	 *
	 * @var bool
	 */
	private bool $stopped = false;

	/**
	 * Scheme, host and port of every language home, as `scheme://host[:port]`.
	 *
	 * @var string[]
	 */
	private array $origins = array();

	/**
	 * Home URL of every language, by slug.
	 *
	 * @var array<string, string>
	 */
	private array $homes = array();

	/**
	 * Runs the scan.
	 *
	 * @return Scan
	 */
	public function scan(): array {
		$this->start   = self::now();
		$this->pages   = array();
		$this->limited = false;
		$this->stopped = false;

		$languages = self::languages();
		$homes     = array();
		foreach ( array_keys( $languages ) as $slug ) {
			$homes[ $slug ] = (string) pll_home_url( $slug );
		}
		$this->homes   = $homes;
		$this->origins = array_values( array_unique( array_filter( array_map( array( self::class, 'origin' ), $homes ) ) ) );

		$sampled = array();
		foreach ( $homes as $slug => $url ) {
			$sampled[ $url ] = array(
				'lang'  => $slug,
				'group' => $homes,
			);
			$this->fetch( $url );
		}

		$reached = false;
		foreach ( $homes as $url ) {
			if ( isset( $this->pages[ $url ] ) && ! self::failed( $this->pages[ $url ] ) ) {
				$reached = true;
			}
		}
		if ( ! $reached ) {
			return $this->result( $languages, $sampled, true );
		}

		foreach ( self::recent_posts( array_keys( $languages ) ) as $post_id ) {
			$url   = (string) get_permalink( $post_id );
			$group = array();
			foreach ( pll_get_post_translations( $post_id ) as $slug => $translation ) {
				$group[ (string) $slug ] = (string) get_permalink( (int) $translation );
			}
			$sampled[ $url ] = array(
				'lang'  => (string) pll_get_post_language( $post_id ),
				'group' => $group,
			);
			$this->fetch( $url );
		}

		foreach ( array_keys( $sampled ) as $url ) {
			foreach ( $this->pages[ $url ]['alternates'] ?? array() as $alternate ) {
				if ( $this->is_own( $alternate['href'] ) ) {
					$this->fetch( $alternate['href'] );
				}
			}
		}

		return $this->result( $languages, $sampled, false );
	}

	/**
	 * Whether a fetched page could not be checked: a request error or a server error.
	 *
	 * @param array $page Page.
	 *
	 * @phpstan-param Page $page
	 */
	public static function failed( array $page ): bool {
		return '' !== $page['error'] || $page['code'] >= 500;
	}

	/**
	 * A URL reduced for comparisons: lowercase scheme and host, no trailing slash, no fragment.
	 *
	 * @param string $url URL.
	 */
	public static function normalize( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return trim( $url );
		}
		$out = strtolower( $parts['scheme'] ?? 'http' ) . '://' . strtolower( $parts['host'] );
		if ( ! empty( $parts['port'] ) ) {
			$out .= ':' . $parts['port'];
		}
		$out .= untrailingslashit( $parts['path'] ?? '' );
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$out .= '?' . $parts['query'];
		}
		return $out;
	}

	/**
	 * Whether a URL is absolute (http or https with a host).
	 *
	 * @param string $url URL.
	 */
	public static function is_absolute( string $url ): bool {
		$parts = wp_parse_url( trim( $url ) );
		return is_array( $parts ) && ! empty( $parts['host'] ) && in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true );
	}

	/**
	 * `scheme://host[:port]` of a URL, or '' when it is not absolute.
	 *
	 * @param string $url URL.
	 */
	public static function origin( string $url ): string {
		if ( ! self::is_absolute( $url ) ) {
			return '';
		}
		$parts = (array) wp_parse_url( trim( $url ) );
		$out   = strtolower( (string) ( $parts['scheme'] ?? '' ) ) . '://' . strtolower( (string) ( $parts['host'] ?? '' ) );
		return empty( $parts['port'] ) ? $out : $out . ':' . (int) $parts['port'];
	}

	/**
	 * Whether a URL is on the scheme and host of a language home.
	 *
	 * @param string $url URL.
	 */
	private function is_own( string $url ): bool {
		$origin = self::origin( $url );
		return '' !== $origin && in_array( $origin, $this->origins, true );
	}

	/**
	 * Fetches a URL once, within the fetch limit and the time budget.
	 *
	 * @param string $url URL.
	 */
	private function fetch( string $url ): void {
		if ( '' === $url || isset( $this->pages[ $url ] ) ) {
			return;
		}
		if ( count( $this->pages ) >= self::MAX_FETCHES ) {
			$this->limited = true;
			return;
		}
		if ( self::now() - $this->start > self::TIME_BUDGET ) {
			$this->stopped = true;
			return;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'cookies'             => array(),
				'headers'             => array( 'Accept' => 'text/html' ),
				'limit_response_size' => 2 * MB_IN_BYTES,
				// Core's own filter for requests to the site itself, as core's loopback test uses it.
				'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, not ours.
			)
		);
		$this->pages[ $url ] = self::read( $response );
	}

	/**
	 * Reads a response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 * @return Page
	 */
	private static function read( $response ): array {
		$page = array(
			'error'      => '',
			'code'       => 0,
			'location'   => '',
			'noindex'    => false,
			'lang'       => '',
			'canonical'  => '',
			'alternates' => array(),
		);
		if ( is_wp_error( $response ) ) {
			$page['error'] = $response->get_error_message();
			return $page;
		}

		$page['code']     = (int) wp_remote_retrieve_response_code( $response );
		$page['location'] = self::header( $response, 'location' );
		if ( false !== stripos( self::header( $response, 'x-robots-tag' ), 'noindex' ) ) {
			$page['noindex'] = true;
		}
		if ( $page['code'] < 200 || $page['code'] >= 300 ) {
			return $page;
		}

		$tags = new \WP_HTML_Tag_Processor( (string) wp_remote_retrieve_body( $response ) );
		$html = false;
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'HTML' === $tag && ! $html ) {
				$html         = true;
				$lang         = $tags->get_attribute( 'lang' );
				$page['lang'] = is_string( $lang ) ? trim( $lang ) : '';
			} elseif ( 'LINK' === $tag ) {
				$rel  = $tags->get_attribute( 'rel' );
				$href = $tags->get_attribute( 'href' );
				if ( ! is_string( $rel ) || ! is_string( $href ) ) {
					continue;
				}
				$rels     = preg_split( '/\s+/', strtolower( trim( $rel ) ) );
				$rels     = is_array( $rels ) ? $rels : array();
				$hreflang = $tags->get_attribute( 'hreflang' );
				if ( in_array( 'alternate', $rels, true ) && is_string( $hreflang ) ) {
					$page['alternates'][] = array(
						'code' => trim( $hreflang ),
						'href' => trim( $href ),
					);
				}
				if ( in_array( 'canonical', $rels, true ) && '' === $page['canonical'] ) {
					$page['canonical'] = trim( $href );
				}
			} elseif ( 'META' === $tag ) {
				$name    = $tags->get_attribute( 'name' );
				$content = $tags->get_attribute( 'content' );
				if ( is_string( $name ) && 'robots' === strtolower( trim( $name ) ) && is_string( $content ) && false !== stripos( $content, 'noindex' ) ) {
					$page['noindex'] = true;
				}
			}
		}
		return $page;
	}

	/**
	 * A response header as one string.
	 *
	 * @param array<string, mixed> $response Response.
	 * @param string               $name     Header name.
	 */
	private static function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
	}

	/**
	 * The result of the run.
	 *
	 * @param array<string, array{name: string, locale: string}> $languages   Languages.
	 * @param array<string, Sampled>                             $sampled     Sampled pages.
	 * @param bool                                               $unreachable Whether no home answered.
	 * @return Scan
	 */
	private function result( array $languages, array $sampled, bool $unreachable ): array {
		return array(
			'languages'   => $languages,
			'homes'       => $this->homes,
			'sampled'     => $sampled,
			'pages'       => $this->pages,
			'limited'     => $this->limited,
			'stopped'     => $this->stopped,
			'unreachable' => $unreachable,
		);
	}

	/**
	 * The languages, by slug, in Polylang's order.
	 *
	 * @return array<string, array{name: string, locale: string}>
	 */
	public static function languages(): array {
		$slugs   = pll_languages_list( array( 'fields' => 'slug' ) );
		$names   = pll_languages_list( array( 'fields' => 'name' ) );
		$locales = pll_languages_list( array( 'fields' => 'locale' ) );
		$out     = array();
		foreach ( array_values( (array) $slugs ) as $i => $slug ) {
			$out[ (string) $slug ] = array(
				'name'   => (string) ( array_values( (array) $names )[ $i ] ?? $slug ),
				'locale' => (string) ( array_values( (array) $locales )[ $i ] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Up to three published posts per language that have at least one translation, most recently modified first.
	 *
	 * When a language has a post that shares its slug with a translation in its group (HEALTH-19), the most
	 * recently modified one takes one of that language's three places: such posts are the most likely to
	 * resolve to another language.
	 *
	 * Read from the posts table, not through WP_Query: Polylang filters admin and REST queries by the current
	 * language, and the sample needs every language.
	 *
	 * @param string[] $slugs Language slugs.
	 * @return int[] Post ids.
	 */
	private static function recent_posts( array $slugs ): array {
		global $wpdb;
		$types = array_values(
			array_filter(
				array_map( 'strval', get_post_types( array( 'public' => true ) ) ),
				static fn( string $type ): bool => 'attachment' !== $type && pll_is_translated_post_type( $type )
			)
		);
		if ( empty( $types ) || empty( $slugs ) ) {
			return array();
		}

		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs only during a HEALTH run, and must not go through Polylang's language filter.
			$wpdb->prepare(
				"SELECT ID, post_name FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY post_modified_gmt DESC, ID DESC LIMIT 200',
				$types
			),
			ARRAY_A
		);
		$names = array();
		foreach ( (array) $rows as $row ) {
			$names[ (int) $row['ID'] ] = (string) $row['post_name'];
		}

		// Translated posts of each language, most recent first, and each language's most recent shared-slug post.
		// Slugs are compared only among the posts read here.
		$recent = array_fill_keys( $slugs, array() );
		$shared = array();
		foreach ( $names as $id => $name ) {
			$lang = pll_get_post_language( $id );
			if ( ! is_string( $lang ) || ! isset( $recent[ $lang ] ) ) {
				continue;
			}
			$translations = pll_get_post_translations( $id );
			if ( count( $translations ) < 2 ) {
				continue;
			}
			if ( count( $recent[ $lang ] ) < self::POSTS_PER_LANGUAGE ) {
				$recent[ $lang ][] = $id;
			}
			if ( ! isset( $shared[ $lang ] ) && '' !== $name ) {
				foreach ( $translations as $translation ) {
					$translation = (int) $translation;
					if ( $translation !== $id && ( $names[ $translation ] ?? '' ) === $name ) {
						$shared[ $lang ] = $id;
						break;
					}
				}
			}
		}

		$keep = array();
		foreach ( $recent as $lang => $ids ) {
			if ( isset( $shared[ $lang ] ) && ! in_array( $shared[ $lang ], $ids, true ) ) {
				$ids   = array_slice( $ids, 0, self::POSTS_PER_LANGUAGE - 1 );
				$ids[] = $shared[ $lang ];
			}
			foreach ( $ids as $id ) {
				$keep[ $id ] = true;
			}
		}

		// In the order of the query: most recently modified first.
		return array_values( array_filter( array_keys( $names ), static fn( int $id ): bool => isset( $keep[ $id ] ) ) );
	}

	/**
	 * The HEALTH clock, in seconds.
	 */
	private static function now(): float {
		/**
		 * Filters the clock HEALTH uses for its time budget (HEALTH-17). For tests.
		 *
		 * @param float $now Seconds, as microtime( true ).
		 */
		return (float) apply_filters( 'cfpll_health_now', microtime( true ) );
	}
}
