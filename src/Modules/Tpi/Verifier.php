<?php
/**
 * `wp cfpll tp-import verify` (TPI-20).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

use CompanionForPolylang\Compat\TranslatePress\Adapter as TranslatePress;

defined( 'ABSPATH' ) || exit;

/**
 * Renders every translated URL twice, as TranslatePress served it (TranslatePress context) and as Polylang
 * serves it now (Polylang's front-end context), each in-process in a WP-CLI child, and compares status,
 * `<html lang>`, `<title>`, meta description, the first H1, canonical and the hreflang set.
 *
 * The TranslatePress address is also asked of Polylang, which must still lead it to the translation.
 * Differences `plan` already lists are not counted:
 * - URLs are compared through the map of every TranslatePress address to its Polylang one, so a kept or
 *   changed slug (a listed URL change) is no difference;
 * - hreflang is compared on language codes; region variants and `x-default` are `plan` recommendations;
 * - TranslatePress keys a `<title>` or H1 as a whole rendered string. When that whole string had no
 *   translation, TranslatePress printed it in the source language even though the post title had one.
 *   The Polylang page then prints the imported title inside it, which is what the import wrote.
 */
final class Verifier {

	/**
	 * Plan.
	 *
	 * @var Plan
	 */
	private Plan $plan;

	/**
	 * Translated URLs compared.
	 *
	 * @var int
	 */
	public int $checked = 0;

	/**
	 * Lines that are not differences (typography only).
	 *
	 * @var list<string>
	 */
	public array $notes = array();

	/**
	 * Expected term-archive differences (translated term names, archive label wording, empty archive
	 * hreflang), never counted as failures (TPI-50).
	 *
	 * @var list<string>
	 */
	public array $expected = array();

	/**
	 * Whether a printed value is a dictionary translation, cached by locale and normalized value:
	 * locale => text key => result (TPI-58). Only matching rows are queried.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private array $translations = array();

	/**
	 * Targeted dictionary rows fetched for term-archive wording checks, keyed by term/locale (TPI-50,
	 * TPI-55). Bounded by the terms actually compared in this verify run.
	 *
	 * @var array<string, list<array{original: string, translated: string}>>
	 */
	private array $term_dictionary = array();

	/**
	 * Results of targeted page-chrome comparisons, keyed by locale and both values (TPI-50, TPI-55).
	 *
	 * @var array<string, bool>
	 */
	private array $chrome_pairs = array();

	/**
	 * Child processes to run at once.
	 *
	 * @var int
	 */
	private int $jobs = 1;

	/**
	 * Optional persistent render cache.
	 *
	 * @var RenderCache|null
	 */
	private ?RenderCache $cache = null;

	/**
	 * Whether baseline verification fetches the Polylang pages over HTTP.
	 *
	 * @var bool
	 */
	private bool $http = false;

	/**
	 * Most concurrent HTTP requests when $http is true.
	 *
	 * @var int
	 */
	private int $http_jobs = 8;

	/**
	 * Whether parallel renders may use persistent forked Polylang workers.
	 *
	 * @var bool
	 */
	private bool $workers = false;

	/**
	 * Whether to compare the full visible page text of both renders (TPI-20).
	 *
	 * @var bool
	 */
	private bool $compare_text = false;

	/**
	 * Summary lines for `--compare-text`: URLs whose chrome only differs versus main content
	 * (TPI-20, issue #279).
	 *
	 * @var list<string>
	 */
	public array $text_summary = array();

	/**
	 * Constructor.
	 *
	 * @param Plan             $plan         Plan.
	 * @param int              $jobs         Child processes to run at once.
	 * @param bool             $compare_text Compare full visible page text.
	 * @param RenderCache|null $cache        Optional render cache.
	 * @param bool             $http         Baseline only: fetch pages over HTTP.
	 * @param int              $http_jobs    Most concurrent HTTP requests.
	 * @param bool             $workers      Use persistent forked Polylang workers when jobs > 1.
	 */
	public function __construct( Plan $plan, int $jobs = 1, bool $compare_text = false, ?RenderCache $cache = null, bool $http = false, int $http_jobs = 8, bool $workers = false ) {
		$this->plan         = $plan;
		$this->jobs         = max( 1, min( 32, $jobs ) );
		$this->compare_text = $compare_text;
		$this->cache        = $cache;
		$this->http         = $http;
		$this->http_jobs    = max( 1, min( 32, $http_jobs ) );
		$this->workers      = $workers;
	}

	/**
	 * Compares every translated URL; returns one line per difference.
	 *
	 * @return list<string>
	 */
	public function run(): array {
		$this->text_summary = array();
		$pairs              = array();
		$map                = array();
		$jobs               = array();
		foreach ( $this->plan->posts as $id ) {
			$map[ $this->plan->tp_url( $id, $this->plan->default ) ] = (string) get_permalink( $id );
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = (int) $this->plan->polylang_post( $id, $lang );
				if ( $translation <= 0 ) {
					continue;
				}
				$tp_url                = $this->plan->tp_url( $id, $locale );
				$source_url            = $this->plan->tp_url( $id, $locale, true );
				$pll_url               = (string) get_permalink( $translation );
				$map[ $tp_url ]        = $pll_url;
				$map[ $source_url ]    = $pll_url; // What free TranslatePress alone still links to.
				$key                   = $id . ':' . $locale;
				$pairs[ $key ]         = array(
					'source'      => $id,
					'translation' => $translation,
					'locale'      => $locale,
					'pll_url'     => $pll_url,
				);
				$jobs[ 'tp:' . $key ]  = $this->job( 'tp', $tp_url, $source_url );
				$jobs[ 'pll:' . $key ] = $this->job( 'pll', $pll_url );
				// The TranslatePress address, asked of Polylang: it must still reach the translation (TPI-44).
				if ( untrailingslashit( $tp_url ) !== untrailingslashit( $pll_url ) && ! $this->plan->uses_listed_base( (string) wp_parse_url( $tp_url, PHP_URL_PATH ), $lang ) ) {
					$jobs[ 'old:' . $key ]   = $this->job( 'pll', $tp_url );
					$pairs[ $key ]['tp_url'] = $tp_url;
				}
			}
		}

		// Term archives, by the same rules as posts (TPI-49), plus the translated pagination address (TPI-52).
		$per_page = max( 1, (int) get_option( 'posts_per_page' ) );
		foreach ( $this->plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term || ! pll_is_translated_taxonomy( $term->taxonomy ) ) {
				continue;
			}
			$source_link = get_term_link( $term );
			if ( is_string( $source_link ) ) {
				$map[ $this->plan->tp_term_path( $term, $this->plan->default ) ] = $source_link;
			}
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = $this->plan->polylang_term( $term_id, $lang );
				if ( null === $translation ) {
					continue;
				}
				$link   = get_term_link( $translation );
				$tp_url = $this->plan->tp_term_path( $term, $locale );
				if ( ! is_string( $link ) || '' === $tp_url ) {
					continue;
				}
				$source_url            = $this->plan->tp_term_path( $term, $locale, true );
				$key                   = 'term' . $term_id . ':' . $locale;
				$map[ $tp_url ]        = $link;
				$map[ $source_url ]    = $link;
				$pairs[ $key ]         = array(
					'source'      => $term_id,
					'translation' => $translation,
					'locale'      => $locale,
					'pll_url'     => $link,
					'term'        => $term_id,
				);
				$jobs[ 'tp:' . $key ]  = $this->job( 'tp', $tp_url, $source_url );
				$jobs[ 'pll:' . $key ] = $this->job( 'pll', $link );
				if ( untrailingslashit( $tp_url ) !== untrailingslashit( $link ) && ! $this->plan->uses_listed_base( (string) wp_parse_url( $tp_url, PHP_URL_PATH ), $lang ) && ! $this->plan->lists_url_change( $tp_url, $link ) ) {
					$jobs[ 'old:' . $key ]   = $this->job( 'pll', $tp_url );
					$pairs[ $key ]['tp_url'] = $tp_url;
				}
				$word = $this->plan->pagination[ $lang ] ?? '';
				if ( $term->count > $per_page && '' !== $word ) {
					$pairs[ $key ]['page_url'] = trailingslashit( $tp_url ) . $word . '/2/';
					$pairs[ $key ]['pll_page'] = trailingslashit( $link ) . 'page/2/';
					$jobs[ 'page:' . $key ]    = $this->job( 'pll', $pairs[ $key ]['page_url'] );
				}
			}
		}
		if ( array() === $pairs ) {
			return array();
		}

		$renders = Spawner::run( $jobs, $this->jobs, $this->cache, $this->workers );

		$printed = array();
		foreach ( $pairs as $key => $pair ) {
			$tp = $renders[ 'tp:' . $key ] ?? null;
			if ( is_array( $tp ) ) {
				$head            = Renderer::head( (string) $tp['html'] );
				$printed[ $key ] = array(
					'locale'      => $pair['locale'],
					'title'       => $head['title'],
					'description' => $head['description'],
				);
			}
		}
		$extracted = Extractor::run( $this->plan, $this->jobs, '', true, true, $printed );
		$extracted = is_array( $extracted ) ? $extracted : array(
			'posts'   => array(),
			'printed' => array(),
		);

		$lines            = array();
		$text_chrome_only = 0;
		$text_main_any    = 0;
		foreach ( $pairs as $key => $pair ) {
			++$this->checked;
			$path = (string) wp_parse_url( $pair['pll_url'], PHP_URL_PATH );
			$tp   = $renders[ 'tp:' . $key ] ?? null;
			$pll  = $renders[ 'pll:' . $key ] ?? null;
			if ( ! is_array( $tp ) || ! is_array( $pll ) ) {
				$lines[] = sprintf( '%s render: %s', $path, __( 'the page could not be rendered', 'companion-for-polylang' ) );
				continue;
			}
			$old = $renders[ 'old:' . $key ] ?? null;
			if ( isset( $pair['tp_url'] ) ) {
				$lost = $this->lost( $pair, (int) $tp['status'], $old, $pll );
				if ( null !== $lost ) {
					$lines[] = $lost;
				}
			}
			$moved = isset( $pair['tp_url'] ) && $this->redirects_to( $old, (string) $pair['pll_url'] );
			if ( (int) $tp['status'] !== (int) $pll['status'] ) {
				$from_url = isset( $pair['tp_url'] ) ? (string) $pair['tp_url'] : (string) $pair['pll_url'];
				if ( $moved || $this->plan->matches_url_change( $from_url, (string) $pair['pll_url'] ) ) {
					continue;
				}
				if ( isset( $pair['term'] ) && 301 === (int) $tp['status'] && 200 === (int) $pll['status'] ) {
					$location = trim( (string) ( $tp['location'] ?? '' ) );
					$term     = get_term( (int) $pair['source'] );
					if ( '' !== $location && $term instanceof \WP_Term ) {
						$source_paths = array();
						$source       = get_term_link( $term );
						if ( is_string( $source ) ) {
							$source_paths[] = self::path_key( $source );
						}
						$source_paths[] = self::path_key( $this->plan->tp_term_path( $term, $this->plan->default ) );
						$locale         = (string) $pair['locale'];
						if ( '' !== $locale ) {
							$source_paths[] = self::path_key( $this->plan->tp_term_path( $term, $locale, true ) );
						}
						if ( in_array( self::path_key( $location ), array_unique( $source_paths ), true ) ) {
							continue;
						}
					}
				}
				$lines[] = sprintf( '%s status: TranslatePress %d, Polylang %d', $path, (int) $tp['status'], (int) $pll['status'] );
				continue;
			}
			$a = Renderer::head( (string) $tp['html'] );
			$b = Renderer::head( (string) $pll['html'] );

			$source     = '';
			$translated = '';
			if ( ! isset( $pair['term'] ) ) {
				$source     = (string) get_post_field( 'post_title', $pair['source'] );
				$field      = $extracted['posts'][ (string) $pair['source'] ][ $pair['locale'] ]['post_title'] ?? null;
				$translated = is_array( $field ) && ! empty( $field['translated'] ) ? (string) $field['value'] : $source;
			}

			foreach ( array( 'lang', 'title', 'description', 'h1' ) as $name ) {
				if ( 'title' === $name && ! isset( $pair['term'] ) && $this->post_has_date_variable( $pair ) ) {
					continue;
				}
				$expected            = array( $a[ $name ] );
				$printed_translation = null;
				$head                = $extracted['printed'][ $key ][ $name ] ?? null;
				if ( is_array( $head ) && ! empty( $head['translated'] ) ) {
					// Free TranslatePress prints <title> and the description in the source language (TPI-46).
					// A value that is already a dictionary translation is not printed untranslated (TPI-58).
					if ( ! $this->is_translation( (string) $pair['locale'], (string) $a[ $name ] ) ) {
						$printed_translation = (string) $head['value'];
						$expected            = array( $printed_translation );
					}
				} elseif ( ! isset( $pair['term'] ) && in_array( $name, array( 'title', 'h1' ), true ) && $translated !== $source ) {
					// As TranslatePress prints a translation: as stored, so WordPress's curled quotes show as typography.
					$expected[] = str_replace( self::printed( $source ), html_entity_decode( $translated, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $a[ $name ] );
				}
				if ( in_array( $b[ $name ], $expected, true ) ) {
					continue;
				}
				if ( in_array( self::typography( $b[ $name ] ), array_map( array( self::class, 'typography' ), $expected ), true ) ) {
					$this->notes[] = sprintf( '%s %s: typography only: TranslatePress "%s", Polylang "%s"', $path, $name, $a[ $name ], $b[ $name ] );
					continue;
				}
				$term_note = $this->expected_term_difference( $pair, $name, $a[ $name ], $b[ $name ] );
				if ( null !== $term_note ) {
					$this->expected[] = sprintf( '%s %s: %s: TranslatePress "%s", Polylang "%s"', $path, $name, $term_note, $a[ $name ], $b[ $name ] );
					continue;
				}
				if ( $this->is_chrome( $a[ $name ], $b[ $name ], (string) $pair['locale'] ) ) {
					$this->expected[] = sprintf( '%s %s: page chrome not imported: TranslatePress "%s", Polylang "%s"', $path, $name, $a[ $name ], $b[ $name ] );
					continue;
				}
				if ( null !== $printed_translation && $b[ $name ] === $a[ $name ] ) {
					// Both print the source value: name the translation the dictionary expected (TPI-58).
					$lines[] = sprintf(
						'%s %s: TranslatePress "%s", Polylang prints the same value; expected "%s"',
						$path,
						$name,
						$a[ $name ],
						$printed_translation
					);
				} else {
					$lines[] = sprintf( '%s %s: TranslatePress "%s", Polylang "%s"', $path, $name, $a[ $name ], $b[ $name ] );
				}
			}

			foreach ( array(
				'title'          => 'title',
				'description'    => 'description',
				'og_title'       => 'og:title',
				'og_description' => 'og:description',
			) as $name => $label ) {
				$variable = self::variable( $b[ $name ] );
				if ( null !== $variable ) {
					$lines[] = sprintf( '%s %s: unreplaced variable %s in "%s"', $path, $label, $variable, $b[ $name ] );
				}
			}

			if ( $this->compare_text ) {
				$tp_regions     = Renderer::visible_regions( (string) $tp['html'] );
				$pll_regions    = Renderer::visible_regions( (string) $pll['html'] );
				$main_differs   = $tp_regions['main'] !== $pll_regions['main'];
				$chrome_differs = $tp_regions['chrome'] !== $pll_regions['chrome'];
				if ( $main_differs ) {
					++$text_main_any;
					$lines[] = sprintf( '%s text: visible text differs: main content: %s', $path, self::text_difference( $tp_regions['main'], $pll_regions['main'] ) );
				}
				if ( $chrome_differs ) {
					$scope = $main_differs ? 'page chrome' : 'page chrome only';
					if ( ! $main_differs ) {
						++$text_chrome_only;
					}
					$lines[] = sprintf( '%s text: visible text differs: %s: %s', $path, $scope, self::text_difference( $tp_regions['chrome'], $pll_regions['chrome'] ) );
				}
			}

			if ( '' !== $a['canonical'] && ( $map[ $a['canonical'] ] ?? $a['canonical'] ) !== $b['canonical'] ) {
				$lines[] = sprintf( '%s canonical: TranslatePress "%s", Polylang "%s"', $path, $a['canonical'], $b['canonical'] );
			}

			$want = self::languages( $a['hreflang'], $map );
			$have = self::languages( $b['hreflang'], array() );
			if ( self::hreflang_difference( $a['hreflang'], $want, $have, $map ) ) {
				if ( isset( $pair['term'] ) && array() === $have && array() !== $want ) {
					$term = get_term( (int) $pair['translation'] );
					if ( $term instanceof \WP_Term && 0 === (int) $term->count ) {
						$this->expected[] = sprintf(
							'%s hreflang: empty term archive prints no Polylang hreflang links (TranslatePress %s)',
							$path,
							(string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES )
						);
						continue;
					}
				}
				$lines[] = sprintf( '%s hreflang: TranslatePress %s, Polylang %s', $path, (string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $have, JSON_UNESCAPED_SLASHES ) );
			}

			// TPI-52: the translated pagination word must reach page 2, by a 301 or a 200.
			if ( isset( $pair['page_url'], $pair['pll_page'] ) ) {
				$page = $renders[ 'page:' . $key ] ?? null;
				if ( ! is_array( $page ) ) {
					$lines[] = sprintf( '%s render: %s', (string) $pair['page_url'], __( 'the page could not be rendered', 'companion-for-polylang' ) );
				} elseif ( 200 !== (int) $page['status'] && ! $this->redirects_to( $page, (string) $pair['pll_page'] ) ) {
					$lines[] = sprintf( '%s status: %d, expected a 301 to %s or a 200', (string) $pair['page_url'], (int) $page['status'], (string) $pair['pll_page'] );
				}
			}
		}
		if ( $text_chrome_only > 0 || $text_main_any > 0 ) {
			$this->text_summary[] = sprintf(
				/* translators: 1: URLs differing in chrome only, 2: URLs differing in main content. */
				__( 'Visible text: %1$d URL(s) differ in chrome only; %2$d URL(s) differ in main content.', 'companion-for-polylang' ),
				$text_chrome_only,
				$text_main_any
			);
		}
		return $lines;
	}

	/**
	 * Compares the Polylang site with a baseline (TPI-54, TPI-55): each baseline URL is matched to its
	 * Polylang URL through the address map (or by path when the hosts differ) and rendered in-process.
	 * Every baseline hreflang target is also checked for a 200 on the Polylang site (issue #272).
	 * Returns the differences by section.
	 *
	 * @param array{home: string, pages: array<int, array<string, mixed>>} $baseline Baseline.
	 * @param bool                                                         $verbose  List every staging noise line instead of a summary.
	 * @return array{content: list<string>, expected: list<string>, non_goals: list<string>, planned: list<string>, text_summary: list<string>, matched: int}
	 */
	public function against( array $baseline, bool $verbose = false ): array {
		$out                      = array(
			'content'      => array(),
			'expected'     => array(),
			'non_goals'    => array(),
			'planned'      => array(),
			'text_summary' => array(),
			'matched'      => 0,
		);
		$text_main_any            = 0;
		$text_chrome_only         = 0;
		$text_unconfigured_chrome = 0;
		$text_legacy              = 0;
		$staging_noise            = array(
			'canonical' => 0,
			'robots'    => 0,
		);
		$map                      = $this->addresses();
		$term_contexts            = $this->term_contexts();
		$paths                    = array();
		$home                     = untrailingslashit( home_url() );
		$current_host             = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$baseline_home            = untrailingslashit( (string) ( $baseline['home'] ?? '' ) );
		if ( '' === $baseline_home ) {
			foreach ( $baseline['pages'] as $entry ) {
				$candidate = (string) ( $entry['url'] ?? '' );
				$parts     = wp_parse_url( $candidate );
				if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
					$baseline_home = strtolower( (string) ( $parts['scheme'] ?? 'http' ) ) . '://' . strtolower( (string) $parts['host'] );
					if ( ! empty( $parts['port'] ) ) {
						$baseline_home .= ':' . (int) $parts['port'];
					}
					break;
				}
			}
		}
		$baseline_origin = self::origin_of( $baseline_home );
		$current_origin  = self::origin_of( $home );
		if ( $baseline_origin === $current_origin ) {
			foreach ( $baseline['pages'] as $entry ) {
				$page_origin = self::origin_of( (string) ( $entry['url'] ?? '' ) );
				if ( '' !== $page_origin && $page_origin !== $current_origin ) {
					$baseline_origin = $page_origin;
					break;
				}
			}
		}
		$host_differs = '' !== $baseline_origin && $baseline_origin !== $current_origin;
		foreach ( $map as $from => $to ) {
			$paths[ self::path_key( (string) $from ) ] = $to;
		}
		$resolve = function ( string $url ) use ( $map, $paths, $home, $baseline_origin, $host_differs ): string {
			if ( isset( $map[ $url ] ) ) {
				return $map[ $url ];
			}
			$key = self::path_key( $url );
			if ( isset( $paths[ $key ] ) ) {
				return $paths[ $key ];
			}
			if ( $host_differs && '' !== $baseline_origin && self::origin_of( $url ) === $baseline_origin ) {
				return self::with_home( $url, $home );
			}
			return $url;
		};
		$jobs    = array();
		$match   = array();
		$entries = array();
		$planned = array();
		$seen    = array();
		foreach ( $baseline['pages'] as $page ) {
			$url = (string) ( $page['url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$key = self::origin_of( $url ) . '|' . self::path_key( $url );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$pll          = $resolve( $url );
			if ( ! self::is_absolute_url( $pll ) ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				$pll  = $home . ( '' === $path ? '/' : $path );
			}
			$entries[ $url ]        = $page;
			$match[ $url ]          = $pll;
			$jobs[ 'base:' . $url ] = $this->job( 'pll', $pll );
			$planned[ $url ]        = self::different_path( $url, $pll ) && $this->planned_change( $url, $pll );
		}
		$out['matched'] = count( $match );
		if ( array() === $match ) {
			return $out;
		}
		$targets = array();
		$checked = array();
		foreach ( $match as $pll ) {
			$checked[ $pll ] = true;
		}
		foreach ( $entries as $page ) {
			$hrefs = isset( $page['hreflang'] ) && is_array( $page['hreflang'] ) ? $page['hreflang'] : array();
			foreach ( $hrefs as $href ) {
				if ( ! is_scalar( $href ) ) {
					continue;
				}
				$href = trim( (string) $href );
				if ( '' === $href ) {
					continue;
				}
				$target = $resolve( $href );
				if ( ! self::is_absolute_url( $target ) ) {
					$target_path = (string) wp_parse_url( $href, PHP_URL_PATH );
					$target      = $home . ( '' === $target_path ? '/' : $target_path );
				}
				if ( isset( $checked[ $target ] ) ) {
					continue;
				}
				$checked[ $target ]        = true;
				$targets[ $target ]        = $href;
				$jobs[ 'href:' . $target ] = $this->job( 'pll', $target );
			}
		}
		if ( $this->http ) {
			$renders = $this->http_renders( $jobs );
		} else {
			$renders = Spawner::run( $jobs, $this->jobs, $this->cache, $this->workers );
		}
		foreach ( $match as $url => $pll ) {
			$page   = $entries[ $url ];
			$path   = (string) wp_parse_url( $pll, PHP_URL_PATH );
			$render = $renders[ 'base:' . $url ] ?? null;
			if ( ! is_array( $render ) ) {
				$out['content'][] = sprintf( '%s render: %s', $path, __( 'the page could not be rendered', 'companion-for-polylang' ) );
				continue;
			}
			$status = (int) ( $render['status'] ?? 0 );
			$head   = Renderer::head( (string) ( $render['html'] ?? '' ) );
			$wanted = (int) ( $page['status'] ?? 0 );
			if ( $status !== $wanted ) {
				if ( ! empty( $planned[ $url ] ) || $this->plan->matches_url_change( $url, $pll ) ) {
					$out['planned'][] = sprintf( '%s status: baseline %d, Polylang %d (a planned URL change)', $path, $wanted, $status );
				} else {
					$out['content'][] = sprintf( '%s status: baseline %d, Polylang %d', $path, $wanted, $status );
				}
				continue;
			}
			if ( ! empty( $planned[ $url ] ) ) {
				$out['planned'][] = sprintf( '%s -> %s (a planned URL change)', self::decoded_path( $url ), self::decoded_path( $pll ) );
			}
			$expected_location = trim( (string) ( $page['location'] ?? '' ) );
			$have_location     = trim( (string) ( $render['location'] ?? '' ) );
			if ( '' !== $expected_location && in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				$expected_target = $resolve( $expected_location );
				if ( '' === $have_location || self::path_key( $expected_target ) !== self::path_key( $have_location ) ) {
					$out['content'][] = sprintf( '%s location: baseline "%s", Polylang "%s"', $path, $expected_location, $have_location );
				}
			}
			$ctx                = $term_contexts[ self::path_key( $url ) ] ?? $term_contexts[ self::path_key( $pll ) ] ?? null;
			$expected_canonical = '' === (string) ( $page['canonical'] ?? '' ) ? '' : $resolve( (string) $page['canonical'] );
			$have_canonical     = (string) $head['canonical'];
			$have_noindex       = self::robots_noindex( (string) $head['robots'] );
			foreach ( array( 'lang', 'title', 'description', 'h1' ) as $name ) {
				$expected = (string) ( $page[ $name ] ?? '' );
				$have     = (string) $head[ $name ];
				if ( $have === $expected ) {
					continue;
				}
				if ( 'title' === $name && $this->url_has_date_variable_title( $pll ) ) {
					$out['non_goals'][] = sprintf( '%s %s: Rank Math variable title may change daily: baseline "%s", Polylang "%s"', $path, $name, $expected, $have );
					continue;
				}
				if ( self::typography( $have ) === self::typography( $expected ) ) {
					$out['non_goals'][] = sprintf( '%s %s: typography only: baseline "%s", Polylang "%s"', $path, $name, $expected, $have );
					continue;
				}
				if ( null !== $ctx ) {
					$term_note = $this->expected_term_text( $ctx['source'], $ctx['translation'], $ctx['locale'], $name, $expected, $have );
					if ( null !== $term_note ) {
						$out['expected'][] = sprintf( '%s %s: %s: baseline "%s", Polylang "%s"', $path, $name, $term_note, $expected, $have );
						continue;
					}
				}
				if ( $this->is_chrome( $expected, $have ) ) {
					$out['non_goals'][] = sprintf( '%s %s: page chrome not imported: baseline "%s", Polylang "%s"', $path, $name, $expected, $have );
					continue;
				}
				$out['content'][] = sprintf( '%s %s: baseline "%s", Polylang "%s"', $path, $name, $expected, $have );
			}
			if ( '' !== $expected_canonical && ! self::same_url( $expected_canonical, $have_canonical ) ) {
				if ( '' === $have_canonical && $host_differs && $have_noindex && self::same_url( $expected_canonical, $pll ) ) {
					++$staging_noise['canonical'];
					if ( $verbose ) {
						$out['non_goals'][] = sprintf( '%s canonical: staging noindex suppresses the canonical (baseline "%s")', $path, $expected_canonical );
					}
				} else {
					$out['content'][] = sprintf( '%s canonical: baseline "%s", Polylang "%s"', $path, $expected_canonical, $have_canonical );
				}
			} elseif ( '' === $expected_canonical && '' !== $have_canonical ) {
				$out['content'][] = sprintf( '%s canonical: baseline "", Polylang "%s"', $path, $have_canonical );
			}
			$expected_robots = (string) ( $page['robots'] ?? '' );
			$have_robots     = (string) $head['robots'];
			if ( $have_robots !== $expected_robots ) {
				if ( $host_differs && $have_noindex ) {
					++$staging_noise['robots'];
					if ( $verbose ) {
						$out['non_goals'][] = sprintf( '%s robots: staging noindex: baseline "%s", Polylang "%s"', $path, $expected_robots, $have_robots );
					}
				} else {
					$out['content'][] = sprintf( '%s robots: baseline "%s", Polylang "%s"', $path, $expected_robots, $have_robots );
				}
			}
			$want = self::languages( (array) ( $page['hreflang'] ?? array() ), array() );
			foreach ( $want as $code => $href ) {
				$want[ $code ] = $resolve( $href );
			}
			ksort( $want );
			$have = self::languages( $head['hreflang'], array() );
			if ( ! self::hreflang_same( $want, $have ) ) {
				$classified = false;
				if ( null !== $ctx && array() === $have && array() !== $want ) {
					$empty_term = get_term( (int) ( $ctx['translation'] ?? $ctx['source'] ) );
					if ( $empty_term instanceof \WP_Term && 0 === (int) $empty_term->count ) {
						$out['expected'][] = sprintf(
							'%s hreflang: empty term archive prints no Polylang hreflang links (baseline %s)',
							$path,
							(string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES )
						);
						$classified        = true;
					}
				}
				if ( ! $classified && ( $this->plan->lists_hreflang_change( $url ) || $this->plan->lists_hreflang_change( $pll ) ) ) {
					$out['planned'][] = sprintf( '%s hreflang: baseline %s, Polylang %s (a planned URL change)', $path, (string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $have, JSON_UNESCAPED_SLASHES ) );
					$classified       = true;
				}
				if ( ! $classified ) {
					$out['content'][] = sprintf( '%s hreflang: baseline %s, Polylang %s', $path, (string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $have, JSON_UNESCAPED_SLASHES ) );
				}
			}
			if ( $this->compare_text ) {
				$expected_main   = isset( $page['text_main_hash'] ) && is_string( $page['text_main_hash'] ) ? $page['text_main_hash'] : '';
				$expected_chrome = isset( $page['text_chrome_hash'] ) && is_string( $page['text_chrome_hash'] ) ? $page['text_chrome_hash'] : '';
				$have_html       = (string) ( $render['html'] ?? '' );
				if ( '' !== $expected_main && '' !== $expected_chrome ) {
					$regions     = Renderer::visible_regions( $have_html );
					$main_hash   = hash( 'sha256', $regions['main'] );
					$chrome_hash = hash( 'sha256', $regions['chrome'] );
					$main_diff   = ! hash_equals( $expected_main, $main_hash );
					$chrome_diff = ! hash_equals( $expected_chrome, $chrome_hash );
					if ( $main_diff || $chrome_diff ) {
						$locale     = isset( $ctx['locale'] ) ? (string) $ctx['locale'] : $this->locale_for_url( $pll );
						$configured = $this->chrome_configured_for_locale( $locale );
						if ( $main_diff ) {
							++$text_main_any;
							$out['content'][] = sprintf(
								'%s text: visible text differs from baseline in main content (Polylang hash %s)%s',
								$path,
								$main_hash,
								$verbose ? '; sample: "' . self::sample( $regions['main'] ) . '"' : ''
							);
						}
						if ( $chrome_diff ) {
							if ( ! $main_diff ) {
								++$text_chrome_only;
							}
							if ( ! $main_diff && ! $configured ) {
								++$text_unconfigured_chrome;
								if ( $verbose ) {
									$out['non_goals'][] = sprintf(
										'%s text: page chrome only (Chrome module not configured; Polylang sample: "%s")',
										$path,
										self::sample( $regions['chrome'] )
									);
								}
							} else {
								$out['content'][] = sprintf(
									'%s text: visible text differs from baseline in %s (Polylang hash %s)%s',
									$path,
									$main_diff ? 'page chrome' : 'page chrome only',
									$chrome_hash,
									$verbose ? '; sample: "' . self::sample( $regions['chrome'] ) . '"' : ''
								);
							}
						}
					}
				} else {
					$expected_hash = (string) ( $page['text_hash'] ?? '' );
					$have_text     = Renderer::visible_text( $have_html );
					if ( '' === $expected_hash ) {
						$out['content'][] = sprintf( '%s text: baseline has no text hash; take a fresh snapshot', $path );
					} elseif ( ! hash_equals( $expected_hash, hash( 'sha256', $have_text ) ) ) {
						++$text_legacy;
						$out['content'][] = sprintf( '%s text: visible text differs from baseline (Polylang hash %s)', $path, hash( 'sha256', $have_text ) );
					}
				}
			}
		}
		foreach ( $targets as $target => $href ) {
			$path   = (string) wp_parse_url( $target, PHP_URL_PATH );
			$render = $renders[ 'href:' . $target ] ?? null;
			if ( ! is_array( $render ) ) {
				$out['content'][] = sprintf( '%s hreflang target render: %s', $path, __( 'the page could not be rendered', 'companion-for-polylang' ) );
				continue;
			}
			$status = (int) ( $render['status'] ?? 0 );
			if ( 200 !== $status ) {
				$out['content'][] = sprintf( '%s hreflang target status: %d, expected 200 (baseline %s)', $path, $status, $href );
			}
		}
		if ( ! $verbose && ( $staging_noise['canonical'] > 0 || $staging_noise['robots'] > 0 ) ) {
			$out['non_goals'][] = sprintf(
				/* translators: 1: canonical difference count, 2: robots difference count. */
				__( 'Staging environment noise: %1$d canonical and %2$d robots differences caused by noindex (use --verbose to list every URL).', 'companion-for-polylang' ),
				$staging_noise['canonical'],
				$staging_noise['robots']
			);
		}
		if ( $text_chrome_only > 0 || $text_main_any > 0 ) {
			$out['text_summary'][] = sprintf(
				/* translators: 1: URLs differing in chrome only, 2: URLs differing in main content. */
				__( 'Visible text: %1$d URL(s) differ in chrome only; %2$d URL(s) differ in main content.', 'companion-for-polylang' ),
				$text_chrome_only,
				$text_main_any
			);
		}
		if ( $text_unconfigured_chrome > 0 ) {
			$out['non_goals'][] = sprintf(
				/* translators: 1: URL count, 2: warning text. */
				__( '%1$d URL(s) differ in page chrome only while page chrome is unconfigured; %2$s', 'companion-for-polylang' ),
				$text_unconfigured_chrome,
				ChromeSetup::warning()
			);
		}
		if ( $text_legacy > 0 ) {
			$out['text_summary'][] = sprintf(
				/* translators: %d: URL count. */
				__( '%d URL(s) use a full-page baseline text hash only; take a fresh snapshot to separate main content and page chrome.', 'companion-for-polylang' ),
				$text_legacy
			);
		}
		return $out;
	}

	/**
	 * Fetches baseline render jobs over HTTP, reusing the persistent render cache with the same job
	 * keys and result shape as Spawner.
	 *
	 * @param array<string, array<string, mixed>> $jobs Jobs keyed as built by against().
	 * @return array<string, array{status: int, location: string, html: string}|null>
	 */
	private function http_renders( array $jobs ): array {
		$renders = array();
		$pending = array();
		foreach ( $jobs as $key => $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			if ( null !== $this->cache ) {
				$hit = $this->cache->get( $job );
				if ( null !== $hit ) {
					$renders[ (string) $key ] = $hit;
					continue;
				}
			}
			$pending[ (string) $key ] = $job;
		}
		if ( array() === $pending ) {
			return $renders;
		}
		$urls = array();
		foreach ( $pending as $job ) {
			if ( isset( $job['url'] ) && is_string( $job['url'] ) && '' !== $job['url'] ) {
				$urls[ $job['url'] ] = true;
			}
		}
		$fetched = HttpFetcher::run( array_keys( $urls ), $this->http_jobs, home_url( '/' ) );
		foreach ( $pending as $key => $job ) {
			$url    = isset( $job['url'] ) && is_string( $job['url'] ) ? $job['url'] : '';
			$result = '' !== $url ? ( $fetched[ $url ] ?? null ) : null;
			if ( $result instanceof \WP_Error ) {
				$result = null;
			}
			$renders[ $key ] = is_array( $result ) ? $result : null;
			if ( null === $this->cache || ! is_array( $result ) ) {
				continue;
			}
			$status   = $result['status'] ?? null;
			$location = $result['location'] ?? null;
			$html     = $result['html'] ?? null;
			if ( is_numeric( $status ) && is_string( $location ) && is_string( $html ) ) {
				$this->cache->put(
					$job,
					array(
						'status'   => (int) $status,
						'location' => $location,
						'html'     => $html,
					)
				);
			}
		}
		return $renders;
	}

	/**
	 * Builds a render job for a URL with the language base URL used by persistent workers.
	 *
	 * @param string $context `tp` or `pll`.
	 * @param string $url     Target URL.
	 * @param string $source  TranslatePress source-slug URL, or ''.
	 * @return array{require: string, url: string, command: list<string>, worker: array{context: string, url: string, source: string, base: string}}
	 */
	private function job( string $context, string $url, string $source = '' ): array {
		return Command::render_job( $context, $url, $source, $this->worker_base( $url ) );
	}

	/**
	 * The language base URL (home or language-prefixed home) for a rendered URL, so a persistent
	 * worker boots the right Polylang/TranslatePress language context.
	 *
	 * @param string $url Target URL.
	 */
	private function worker_base( string $url ): string {
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$path      = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '' !== $home_path && str_starts_with( $path, $home_path ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}
		$bits  = array_values( array_filter( explode( '/', trim( $path, '/' ) ), static fn( string $bit ): bool => '' !== $bit ) );
		$first = (string) ( $bits[0] ?? '' );
		$slugs = array_values( array_unique( array_merge( array_values( $this->plan->locales ), array_values( $this->plan->tp_slugs ) ) ) );
		if ( '' !== $first && in_array( $first, $slugs, true ) ) {
			return home_url( '/' . $first . '/' );
		}
		return home_url( '/' );
	}

	/**
	 * Classifies expected term-archive wording differences, or null when a difference is real: the
	 * translated term name (TranslatePress printed the source name), archive-label wording from the
	 * language pack (`Schlagwort` vs `Etikett`), capitalization, or both together (TPI-50).
	 *
	 * @param array<string, mixed> $pair     Compared pair.
	 * @param string               $field    Field compared.
	 * @param string               $expected TranslatePress value.
	 * @param string               $have     Polylang value.
	 */
	private function expected_term_difference( array $pair, string $field, string $expected, string $have ): ?string {
		if ( ! isset( $pair['term'] ) ) {
			return null;
		}
		return $this->expected_term_text( (int) $pair['source'], (int) $pair['translation'], (string) $pair['locale'], $field, $expected, $have );
	}

	/**
	 * The shared term-archive text classifier for normal and baseline verify (TPI-50, TPI-55).
	 *
	 * It anchors archive-label wording and the source/translated term name at their structural position in
	 * a title or H1 (prefix/suffix label or colon label). Term variants match on word boundaries, short
	 * variants only as the whole field, and dictionary aliases come only from term-name rows or
	 * title-shaped rows around the term. Everything outside those parts stays counted as a real difference.
	 *
	 * @param int    $source_id      Source term ID.
	 * @param int    $translation_id Translation term ID (same as source for the default language).
	 * @param string $locale         Translation locale.
	 * @param string $field          Field compared.
	 * @param string $expected       TranslatePress or baseline value.
	 * @param string $have           Polylang value.
	 */
	private function expected_term_text( int $source_id, int $translation_id, string $locale, string $field, string $expected, string $have ): ?string {
		if ( ! in_array( $field, array( 'title', 'h1', 'description' ), true ) ) {
			return null;
		}
		$source      = get_term( $source_id );
		$translation = get_term( $translation_id );
		if ( ! $source instanceof \WP_Term || ! $translation instanceof \WP_Term ) {
			return null;
		}
		$plain_e = self::term_plain( $expected );
		$plain_h = self::term_plain( $have );
		$e_full  = self::term_fold( $plain_e );
		$h_full  = self::term_fold( $plain_h );
		if ( $e_full === $h_full ) {
			return __( 'term-archive capitalization', 'companion-for-polylang' );
		}

		$e_main = $e_full;
		$h_main = $h_full;
		if ( 'title' === $field ) {
			$parts_e = self::split_title_tail( $plain_e );
			$parts_h = self::split_title_tail( $plain_h );
			if ( '' !== $parts_e['tail'] || '' !== $parts_h['tail'] ) {
				if ( '' === $parts_e['tail'] || '' === $parts_h['tail'] ) {
					return null;
				}
				$tail_e = self::term_fold( $parts_e['tail'] );
				$tail_h = self::term_fold( $parts_h['tail'] );
				if ( $tail_e !== $tail_h && ! $this->chrome_equivalent( $parts_e['tail'], $parts_h['tail'], $locale ) ) {
					return null;
				}
				$e_main = self::term_fold( $parts_e['main'] );
				$h_main = self::term_fold( $parts_h['main'] );
			}
		}

		$source_variants      = $this->term_name_variants( $source );
		$translation_variants = $this->term_name_variants( $translation );
		$base                 = self::sorted_variants( array_merge( $source_variants, $translation_variants ) );
		if ( 'description' === $field ) {
			$replaced_e = self::replace_term_occurrence( $e_main, $base );
			$replaced_h = self::replace_term_occurrence( $h_main, $base );
			if ( null !== $replaced_e && null !== $replaced_h && $replaced_e === $replaced_h ) {
				return __( 'translated term name (TranslatePress printed the source term name)', 'companion-for-polylang' );
			}
			return null;
		}

		$shape_e = self::archive_shape( $e_main, $base );
		$shape_h = self::archive_shape( $h_main, $base );
		if ( null !== $shape_e && null !== $shape_h ) {
			return self::term_shape_note( $shape_e, $shape_h, $source_variants, $translation_variants, false );
		}

		$rows    = $this->term_dictionary_rows( $source, $translation, $locale, $base );
		$aliases = array();
		$all     = $base;
		if ( array() !== $rows ) {
			$aliases = $this->term_dictionary_aliases( $rows, $base );
			if ( array() !== $aliases ) {
				$all         = self::sorted_variants( array_merge( $base, $aliases ) );
				$shape_e_all = null !== $shape_e ? $shape_e : self::archive_shape( $e_main, $all );
				$shape_h_all = null !== $shape_h ? $shape_h : self::archive_shape( $h_main, $all );
				if ( null !== $shape_e_all && null !== $shape_h_all ) {
					return self::term_shape_note( $shape_e_all, $shape_h_all, $source_variants, $translation_variants, true );
				}
			}
		}

		// Whole-title dictionary translations, including compact compound labels (e.g. Rohstoffarchiv).
		$have_shape = $shape_h;
		if ( null === $have_shape && $all !== $base ) {
			$have_shape = self::archive_shape( $h_main, $all );
		}
		if ( null !== $have_shape ) {
			foreach ( $rows as $row ) {
				if ( self::term_fold( $row['translated'] ) !== $e_full ) {
					continue;
				}
				$row_parts = self::split_title_tail( self::term_plain( $row['original'] ) );
				$row_shape = self::archive_shape( self::term_fold( $row_parts['main'] ), $base );
				if ( null !== $row_shape && self::archive_label_has_words( $row_shape ) ) {
					return __( 'translated term name (TranslatePress wording)', 'companion-for-polylang' );
				}
			}
		}
		return null;
	}

	/**
	 * The expected-difference note for two structurally matched term-archive values, naming whether the
	 * term name, the archive label wording, one side's suffix or both changed.
	 *
	 * @param array{prefix: string, suffix: string, term: string} $shape_e             Expected shape.
	 * @param array{prefix: string, suffix: string, term: string} $shape_h             Polylang shape.
	 * @param string[]                                            $source_variants     Source term variants.
	 * @param string[]                                            $translation_variants Translation term variants.
	 * @param bool                                                $wording             Alias wording was needed.
	 */
	private static function term_shape_note( array $shape_e, array $shape_h, array $source_variants, array $translation_variants, bool $wording ): string {
		$labels_e = self::archive_label_signature( $shape_e );
		$labels_h = self::archive_label_signature( $shape_h );
		$has_e    = self::archive_label_has_words( $shape_e );
		$has_h    = self::archive_label_has_words( $shape_h );
		$names    = $shape_e['term'] !== $shape_h['term'];
		if ( ! $names ) {
			$e_source      = in_array( $shape_e['term'], $source_variants, true );
			$e_translation = in_array( $shape_e['term'], $translation_variants, true );
			$h_source      = in_array( $shape_h['term'], $source_variants, true );
			$h_translation = in_array( $shape_h['term'], $translation_variants, true );
			$names         = ( $e_source && ! $e_translation && $h_translation && ! $h_source )
				|| ( $e_translation && ! $e_source && $h_source && ! $h_translation );
		}
		if ( $wording ) {
			return $names
				? __( 'translated term name (TranslatePress wording)', 'companion-for-polylang' )
				: __( 'archive label wording (language pack)', 'companion-for-polylang' );
		}
		if ( $names ) {
			if ( ! $has_e || ! $has_h ) {
				return __( 'translated term name and archive suffix', 'companion-for-polylang' );
			}
			if ( $labels_e !== $labels_h ) {
				return __( 'archive label wording and translated term name', 'companion-for-polylang' );
			}
			return __( 'translated term name (TranslatePress printed the source term name)', 'companion-for-polylang' );
		}
		if ( $labels_e !== $labels_h ) {
			return __( 'archive label wording (language pack)', 'companion-for-polylang' );
		}
		return __( 'term-archive capitalization', 'companion-for-polylang' );
	}

	/**
	 * Normal text for a term-archive field comparison: typography made plain, whitespace collapsed.
	 *
	 * @param string $text Text.
	 */
	private static function term_plain( string $text ): string {
		$text = self::typography( ContentTranslator::visible( $text ) );
		return (string) preg_replace( '/\s+/u', ' ', trim( $text ) );
	}

	/**
	 * Case-folded text for a term-archive field comparison.
	 *
	 * @param string $text Text.
	 */
	private static function term_fold( string $text ): string {
		$text = self::term_plain( $text );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * The source and translated term names and slugs, case-folded, longest first for replacement.
	 *
	 * @param \WP_Term $term Term.
	 * @return list<string>
	 */
	private function term_name_variants( \WP_Term $term ): array {
		$slug = rawurldecode( $term->slug );
		$out  = array();
		foreach ( array( $term->name, $term->slug, $slug, str_replace( array( '-', '_' ), ' ', $slug ) ) as $name ) {
			$name = self::term_fold( wp_strip_all_tags( (string) $name ) );
			if ( '' !== $name ) {
				$out[ $name ] = true;
			}
		}
		return self::sorted_variants( array_keys( $out ) );
	}

	/**
	 * Unique variants, longest first, so longer names win over shorter variants they contain.
	 *
	 * @param string[] $variants Variants.
	 * @return list<string>
	 */
	private static function sorted_variants( array $variants ): array {
		$unique = array();
		foreach ( $variants as $variant ) {
			$variant = trim( (string) $variant );
			if ( '' !== $variant ) {
				$unique[ $variant ] = true;
			}
		}
		$out = array_keys( $unique );
		usort( $out, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $out;
	}

	/**
	 * Whether a variant is too short to match safely as a word inside a larger text.
	 *
	 * @param string $variant Folded variant.
	 */
	private static function is_short_variant( string $variant ): bool {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $variant, 'UTF-8' ) : strlen( $variant );
		if ( $length >= 3 ) {
			return false;
		}
		// Two-character CJK terms still need a standalone token, which the word boundary enforces.
		return 1 === preg_match( '/^[\x00-\x7F]*$/', $variant );
	}

	/**
	 * Replaces one whole-word term variant with a placeholder, or null when none matches.
	 *
	 * @param string   $text     Folded text.
	 * @param string[] $variants Folded variants, longest first.
	 */
	private static function replace_term_occurrence( string $text, array $variants ): ?string {
		foreach ( self::sorted_variants( $variants ) as $variant ) {
			if ( self::is_short_variant( $variant ) && $text !== $variant ) {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $variant, '/' ) . '(?![\p{L}\p{N}])/u';
			if ( 1 === preg_match( $pattern, $text ) ) {
				return (string) preg_replace( $pattern, "\x1f", $text, 1 );
			}
		}
		return null;
	}

	/**
	 * Parses a folded term-archive title/H1 into its label prefix, term placeholder and label suffix. Only
	 * anchored archive-label phrases (a label word, optionally with one connector, before or after the
	 * term) are accepted; any other text means the difference is real (TPI-50).
	 *
	 * @param string   $main     Folded main title/H1 (tail already removed).
	 * @param string[] $variants Folded term variants.
	 * @return array{prefix: string, suffix: string, term: string}|null
	 */
	private static function archive_shape( string $main, array $variants ): ?array {
		$main = trim( $main );
		if ( '' === $main ) {
			return null;
		}
		foreach ( self::sorted_variants( $variants ) as $variant ) {
			if ( self::is_short_variant( $variant ) && $main !== $variant ) {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $variant, '/' ) . '(?![\p{L}\p{N}])/u';
			if ( ! preg_match_all( $pattern, $main, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $matches[0] as $match ) {
				$offset = (int) $match[1];
				$text   = (string) $match[0];
				$prefix = trim( substr( $main, 0, $offset ) );
				$suffix = trim( substr( $main, $offset + strlen( $text ) ) );
				if ( self::is_archive_label_segment( $prefix ) && self::is_archive_label_segment( $suffix ) ) {
					return array(
						'prefix' => $prefix,
						'suffix' => $suffix,
						'term'   => $variant,
					);
				}
			}
		}
		return null;
	}

	/**
	 * Whether a folded text is only an archive label phrase (or punctuation around it).
	 *
	 * @param string $segment Folded text.
	 */
	private static function is_archive_label_segment( string $segment ): bool {
		$segment = trim( $segment );
		if ( '' === $segment ) {
			return true;
		}
		$tokens = self::archive_tokens( $segment );
		return array() === $tokens || self::is_archive_label_tokens( $tokens );
	}

	/**
	 * Word tokens of a folded archive-label segment.
	 *
	 * @param string $segment Folded text.
	 * @return list<string>
	 */
	private static function archive_tokens( string $segment ): array {
		preg_match_all( '/[\p{L}\p{N}]+/u', $segment, $matches );
		$out = array();
		foreach ( $matches[0] as $token ) {
			$out[] = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $token, 'UTF-8' ) : strtolower( (string) $token );
		}
		return $out;
	}

	/**
	 * Whether tokens form one allowed archive-label phrase: a label word, alone or with one connector.
	 *
	 * @param string[] $tokens Folded tokens.
	 */
	private static function is_archive_label_tokens( array $tokens ): bool {
		$labels     = array(
			'archives',
			'archive',
			'archiv',
			'archivi',
			'archivio',
			'archivo',
			'archivos',
			'arkisto',
			'arkistot',
			'archief',
			'archieven',
			'arkiv',
			'archiwum',
			'archiwa',
			'archivy',
			'tags',
			'tag',
			'labels',
			'label',
			'etikett',
			'etiketten',
			'etiketter',
			'schlagwort',
			'schlagwörter',
			'schlagworte',
			'etichetta',
			'etichette',
			'etiqueta',
			'etiquetas',
			'rótulo',
			'rotulo',
			'rótulos',
			'rotulos',
			'category',
			'categories',
			'kategorie',
			'kategorien',
			'categoria',
			'categorie',
			'categorias',
			'categorías',
			'catégories',
			'catégorie',
			'étiquette',
			'étiquettes',
			'rubrique',
			'rubriques',
			'tunniste',
			'tunnisteet',
			'kategoria',
			'kategoriat',
			'categorieën',
			'etykieta',
			'etykiety',
			'štítek',
			'štítky',
			'アーカイブ',
			'アーカイブス',
			'カテゴリー',
			'タグ',
			'档案',
			'存档',
			'归档',
			'分類',
			'分类',
			'标签',
			'標籤',
			'अभिलेख',
			'अभिलेखहरू',
			'श्रेणी',
			'वर्ग',
			'ट्याग',
		);
		$connectors = array( 'di', 'de', 'des', 'der', 'du', 'del', 'della', 'delle', 'degli', 'da', 'of', 'von', 'van', 'and', 'et', 'y', 'e' );
		if ( 1 === count( $tokens ) ) {
			return in_array( $tokens[0], $labels, true );
		}
		if ( 2 === count( $tokens ) ) {
			return in_array( $tokens[0], $labels, true ) && in_array( $tokens[1], $connectors, true );
		}
		return false;
	}

	/**
	 * Whether a parsed shape carries label words.
	 *
	 * @param array{prefix: string, suffix: string, term: string} $shape Shape.
	 */
	private static function archive_label_has_words( array $shape ): bool {
		return array() !== self::archive_tokens( $shape['prefix'] . ' ' . $shape['suffix'] );
	}

	/**
	 * Canonical label tokens of a parsed shape, unordered, for comparing label wording.
	 *
	 * @param array{prefix: string, suffix: string, term: string} $shape Shape.
	 */
	private static function archive_label_signature( array $shape ): string {
		$tokens = array_merge( self::archive_tokens( $shape['prefix'] ), self::archive_tokens( $shape['suffix'] ) );
		sort( $tokens );
		return implode( ' ', $tokens );
	}

	/**
	 * Dictionary rows relevant to a term pair and locale, fetched lazily and cached for this verify run
	 * (TPI-50, TPI-55). Only rows whose original contains a term variant, or exactly names one, are read.
	 *
	 * @param \WP_Term $source      Source term.
	 * @param \WP_Term $translation Translation term.
	 * @param string   $locale      Locale.
	 * @param string[] $base        Folded term variants.
	 * @return list<array{original: string, translated: string}>
	 */
	private function term_dictionary_rows( \WP_Term $source, \WP_Term $translation, string $locale, array $base ): array {
		$key = $source->term_id . ':' . $translation->term_id . ':' . $locale;
		if ( isset( $this->term_dictionary[ $key ] ) ) {
			return $this->term_dictionary[ $key ];
		}
		$exact    = $base;
		$contains = array();
		foreach ( array( $source, $translation ) as $term ) {
			$slug     = rawurldecode( $term->slug );
			$variants = array( $term->name, $term->slug, $slug, str_replace( array( '-', '_' ), ' ', $slug ), $this->term_fold( $term->name ) );
			foreach ( $variants as $variant ) {
				$variant = trim( (string) $variant );
				if ( '' === $variant ) {
					continue;
				}
				$exact[] = $variant;
				if ( ! self::is_short_variant( $this->term_fold( $variant ) ) ) {
					$contains[] = $variant;
				}
			}
		}
		$rows  = TranslatePress::dictionary_exact( $this->plan->default, $locale, self::sorted_variants( $exact ), array(), 300 );
		$rows  = array_merge( $rows, TranslatePress::dictionary_containing( $this->plan->default, $locale, self::sorted_variants( $contains ), 300 ) );
		$seen  = array();
		$clean = array();
		foreach ( $rows as $row ) {
			$id = $row['original'] . "\0" . $row['translated'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$clean[]     = $row;
		}
		$this->term_dictionary[ $key ] = $clean;
		return $clean;
	}

	/**
	 * Additional translated term-name/title variants from targeted dictionary rows for a locale: exact
	 * term-name rows and title-shaped rows around the term supply another translated spelling; other
	 * rows that merely mention the term are ignored (TPI-50).
	 *
	 * @param array<int, array{original: string, translated: string}> $rows Rows relevant to the term.
	 * @param string[]                                                $base Folded base variants.
	 * @return list<string>
	 */
	private function term_dictionary_aliases( array $rows, array $base ): array {
		$base_set = array_fill_keys( $base, true );
		$aliases  = array();
		foreach ( $rows as $row ) {
			$orig_plain  = self::term_plain( $row['original'] );
			$trans_plain = self::term_plain( $row['translated'] );
			$orig_full   = self::term_fold( $orig_plain );
			$trans_full  = self::term_fold( $trans_plain );
			if ( '' === $orig_full || '' === $trans_full ) {
				continue;
			}
			if ( isset( $base_set[ $orig_full ] ) ) {
				if ( self::is_short_alias( $trans_full ) ) {
					$aliases[] = $trans_full;
				}
				continue;
			}
			$orig_parts = self::split_title_tail( $orig_plain );
			$orig_shape = self::archive_shape( self::term_fold( $orig_parts['main'] ), $base );
			if ( null === $orig_shape || ! self::archive_label_has_words( $orig_shape ) ) {
				continue;
			}
			$trans_parts = self::split_title_tail( $trans_plain );
			foreach ( self::stripped_label_candidates( self::term_fold( $trans_parts['main'] ) ) as $candidate ) {
				if ( self::is_short_alias( $candidate ) ) {
					$aliases[] = $candidate;
				}
			}
		}
		return array_values( array_unique( $aliases ) );
	}

	/**
	 * Whether a candidate dictionary alias is short enough to use in a title comparison.
	 *
	 * @param string $candidate Folded candidate.
	 */
	private static function is_short_alias( string $candidate ): bool {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $candidate, 'UTF-8' ) : strlen( $candidate );
		return '' !== $candidate && $length <= 120;
	}

	/**
	 * Candidates left after removing one archive-label phrase from the start or end of a folded title
	 * part, so a dictionary title row can yield its translated term wording (TPI-50).
	 *
	 * @param string $main Folded title main part.
	 * @return list<string>
	 */
	private static function stripped_label_candidates( string $main ): array {
		$tokens = preg_split( '/\s+/u', trim( $main ) );
		$tokens = is_array( $tokens ) ? array_values( array_filter( $tokens, static fn( string $token ): bool => '' !== $token ) ) : array();
		$count  = count( $tokens );
		$out    = array();
		if ( $count < 2 ) {
			return $out;
		}
		$normal = array_map(
			static function ( string $token ): string {
				$token = (string) preg_replace( '/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $token );
				return function_exists( 'mb_strtolower' ) ? mb_strtolower( $token, 'UTF-8' ) : strtolower( $token );
			},
			$tokens
		);
		$max    = min( 2, $count - 1 );
		for ( $length = 1; $length <= $max; $length++ ) {
			$start = array_slice( $normal, 0, $length );
			if ( self::is_archive_label_tokens( $start ) ) {
				$rest = trim( implode( ' ', array_slice( $tokens, $length ) ) );
				if ( '' !== $rest && ! self::is_archive_label_segment( $rest ) ) {
					$out[] = self::term_fold( $rest );
				}
			}
			$end = array_slice( $normal, -$length );
			if ( self::is_archive_label_tokens( $end ) ) {
				$rest = trim( implode( ' ', array_slice( $tokens, 0, $count - $length ) ) );
				if ( '' !== $rest && ! self::is_archive_label_segment( $rest ) ) {
					$out[] = self::term_fold( $rest );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Splits a title at its site-name separator (`»` or `|`).
	 *
	 * @param string $title Plain title.
	 * @return array{main: string, tail: string}
	 */
	private static function split_title_tail( string $title ): array {
		if ( preg_match( '/^(.*?)\s*(?:»|\|)\s*(.+)$/u', $title, $m ) ) {
			return array(
				'main' => trim( $m[1] ),
				'tail' => trim( $m[2] ),
			);
		}
		return array(
			'main' => $title,
			'tail' => '',
		);
	}

	/**
	 * Raw and normalized candidates for a value stored in a dictionary/gettext row, so an exact targeted
	 * query still matches when entities or typography differ (TPI-50, TPI-55, TPI-58).
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	private static function dictionary_value_candidates( string $text ): array {
		$out = array( trim( $text ) );
		foreach ( array( $text, wptexturize( $text ), html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), html_entity_decode( wptexturize( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) as $value ) {
			$out[] = trim( (string) $value );
			$out[] = self::term_plain( (string) $value );
			$out[] = self::term_fold( (string) $value );
		}
		return self::sorted_variants( $out );
	}

	/**
	 * Whether two page-chrome strings are the same source and its TranslatePress translation (TPI-50,
	 * TPI-55), querying only dictionary/gettext rows that can match either value.
	 *
	 * @param string $expected Expected translation.
	 * @param string $have     Polylang source or translation.
	 * @param string $locale   Locale.
	 */
	private function chrome_equivalent( string $expected, string $have, string $locale ): bool {
		$e = self::term_fold( $expected );
		$h = self::term_fold( $have );
		if ( $e === $h ) {
			return true;
		}
		$key = $locale . "\0" . $e . "\0" . $h;
		if ( isset( $this->chrome_pairs[ $key ] ) ) {
			return $this->chrome_pairs[ $key ];
		}
		$e_candidates = self::dictionary_value_candidates( $expected );
		$h_candidates = self::dictionary_value_candidates( $have );
		$rows         = array_merge(
			TranslatePress::dictionary_exact( $this->plan->default, $locale, $h_candidates, $e_candidates, 300 ),
			TranslatePress::gettext_exact( $locale, $h_candidates, $e_candidates, 300 )
		);
		$h_contains   = array_values(
			array_filter(
				$h_candidates,
				static fn( string $candidate ): bool => ( function_exists( 'mb_strlen' ) ? mb_strlen( $candidate, 'UTF-8' ) : strlen( $candidate ) ) >= 4
			)
		);
		if ( array() !== $h_contains ) {
			$rows = array_merge( $rows, TranslatePress::dictionary_containing( $this->plan->default, $locale, $h_contains, 300 ) );
		}
		$result = false;
		foreach ( $rows as $row ) {
			$original   = self::term_fold( $row['original'] );
			$translated = self::term_fold( $row['translated'] );
			if ( ( $e === $translated && $h === $original ) || ( $e === $original && $h === $translated ) ) {
				$result = true;
				break;
			}
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $e, 'UTF-8' ) : strlen( $e ) ) >= 4 && ( function_exists( 'mb_strlen' ) ? mb_strlen( $h, 'UTF-8' ) : strlen( $h ) ) >= 4 ) {
				if (
					( str_contains( $translated, $e ) && str_contains( $original, $h ) )
					|| ( str_contains( $translated, $h ) && str_contains( $original, $e ) )
				) {
					$result = true;
					break;
				}
			}
		}
		$this->chrome_pairs[ $key ] = $result;
		return $result;
	}

	/**
	 * A URL's path without trailing slash, percent-decoded, for matching URLs across hosts.
	 *
	 * @param string $url URL.
	 */
	private static function path_key( string $url ): string {
		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$key  = '/' . ltrim( $path, '/' );
		return '/' === $key ? '' : untrailingslashit( $key );
	}

	/**
	 * A short description of where two visible texts first differ.
	 *
	 * @param string $expected TranslatePress or baseline text.
	 * @param string $have     Polylang text.
	 */
	private static function text_difference( string $expected, string $have ): string {
		$length = min( strlen( $expected ), strlen( $have ) );
		$at     = 0;
		while ( $at < $length && $expected[ $at ] === $have[ $at ] ) {
			++$at;
		}
		$start_a = max( 0, $at - 20 );
		$start_b = max( 0, $at - 20 );
		$part_a  = function_exists( 'mb_strcut' ) ? mb_strcut( $expected, $start_a, 90, 'UTF-8' ) : substr( $expected, $start_a, 90 );
		$part_b  = function_exists( 'mb_strcut' ) ? mb_strcut( $have, $start_b, 90, 'UTF-8' ) : substr( $have, $start_b, 90 );
		return sprintf( 'TranslatePress "…%s…", Polylang "…%s…"', $part_a, $part_b );
	}

	/**
	 * A short sample of a text region for `--verbose` baseline output.
	 *
	 * @param string $text Visible text.
	 */
	private static function sample( string $text ): string {
		$text = trim( $text );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, 160, 'UTF-8' );
		}
		return substr( $text, 0, 160 );
	}

	/**
	 * A URL's decoded path for reporting.
	 *
	 * @param string $url URL.
	 */
	private static function decoded_path( string $url ): string {
		return '/' . ltrim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
	}

	/**
	 * Whether two URLs have different decoded paths.
	 *
	 * @param string $from URL.
	 * @param string $to   URL.
	 */
	private static function different_path( string $from, string $to ): bool {
		return self::path_key( $from ) !== self::path_key( $to );
	}

	/**
	 * `scheme://host[:port]` of an absolute URL, lowercase, or ''.
	 *
	 * @param string $url URL.
	 */
	private static function origin_of( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$out = strtolower( (string) ( $parts['scheme'] ?? 'http' ) ) . '://' . strtolower( (string) $parts['host'] );
		return empty( $parts['port'] ) ? $out : $out . ':' . (int) $parts['port'];
	}

	/**
	 * Whether a URL is absolute with a host.
	 *
	 * @param string $url URL.
	 */
	private static function is_absolute_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && ! empty( $parts['host'] ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true );
	}

	/**
	 * The same URL's path and query on another home URL.
	 *
	 * @param string $url  URL.
	 * @param string $home Home URL.
	 */
	private static function with_home( string $url, string $home ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return $url;
		}
		$path  = (string) ( $parts['path'] ?? '/' );
		$query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		return $home . ( '' === $path ? '/' : $path ) . $query;
	}

	/**
	 * Whether a robots value asks search engines not to index.
	 *
	 * @param string $robots Robots value.
	 */
	private static function robots_noindex( string $robots ): bool {
		return false !== stripos( $robots, 'noindex' );
	}

	/**
	 * Whether two hreflang sets have the same language codes and URLs (encoding and trailing slash aside).
	 *
	 * @param array<string, string> $a Set.
	 * @param array<string, string> $b Set.
	 */
	private static function hreflang_same( array $a, array $b ): bool {
		$ka = array_keys( $a );
		$kb = array_keys( $b );
		sort( $ka );
		sort( $kb );
		if ( $ka !== $kb ) {
			return false;
		}
		foreach ( $a as $code => $url ) {
			if ( ! self::same_url( $url, (string) ( $b[ $code ] ?? '' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every TranslatePress address of the plan mapped to its Polylang address (TPI-20, TPI-44).
	 *
	 * @return array<string, string>
	 */
	private function addresses(): array {
		$map = array();
		foreach ( $this->plan->posts as $id ) {
			$map[ $this->plan->tp_url( $id, $this->plan->default ) ] = (string) get_permalink( $id );
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = (int) $this->plan->polylang_post( $id, $lang );
				if ( $translation <= 0 ) {
					continue;
				}
				$map[ $this->plan->tp_url( $id, $locale ) ]       = (string) get_permalink( $translation );
				$map[ $this->plan->tp_url( $id, $locale, true ) ] = (string) get_permalink( $translation );
			}
		}
		foreach ( $this->plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$source_link = get_term_link( $term );
			if ( is_string( $source_link ) ) {
				$tp_source = $this->plan->tp_term_path( $term, $this->plan->default );
				if ( self::path_key( $tp_source ) !== self::path_key( $source_link ) ) {
					// A source term whose local slug was renamed still has to answer at TranslatePress's
					// original archive path; do not map that production URL to the renamed staging link,
					// which would hide a 404 as a planned change (issue #272).
					$map[ $tp_source ] = $tp_source;
				} else {
					$map[ $tp_source ] = $source_link;
				}
			}
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = $this->plan->polylang_term( $term_id, $lang );
				$link        = null === $translation ? false : get_term_link( $translation );
				if ( ! is_string( $link ) ) {
					continue;
				}
				$map[ $this->plan->tp_term_path( $term, $locale ) ]       = $link;
				$map[ $this->plan->tp_term_path( $term, $locale, true ) ] = $link;
			}
		}
		return $map;
	}

	/**
	 * Baseline URL path => term archive context (source term, translation term, locale and the source
	 * term's current link), used to classify taxonomy archive differences (TPI-55).
	 *
	 * @return array<string, array{source: int, translation: int, locale: string, source_link: string}>
	 */
	private function term_contexts(): array {
		$out = array();
		foreach ( $this->plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$source_link = get_term_link( $term );
			$source_link = is_string( $source_link ) ? $source_link : '';
			$default     = array(
				'source'      => (int) $term_id,
				'translation' => (int) $term_id,
				'locale'      => $this->plan->default,
				'source_link' => $source_link,
			);
			foreach ( array( $source_link, $this->plan->tp_term_path( $term, $this->plan->default ) ) as $link ) {
				if ( '' !== $link ) {
					$out[ self::path_key( $link ) ] = $default;
				}
			}
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = $this->plan->polylang_term( $term_id, $lang );
				$link        = null === $translation ? false : get_term_link( $translation );
				if ( ! is_string( $link ) ) {
					continue;
				}
				$ctx = array(
					'source'      => (int) $term_id,
					'translation' => (int) $translation,
					'locale'      => (string) $locale,
					'source_link' => $source_link,
				);
				foreach ( array( $link, $this->plan->tp_term_path( $term, $locale ), $this->plan->tp_term_path( $term, $locale, true ) ) as $url ) {
					if ( '' !== $url ) {
						$out[ self::path_key( $url ) ] = $ctx;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Whether `plan` lists the move from a baseline URL to the current one as a URL change (TPI-55).
	 *
	 * @param string $from Baseline URL.
	 * @param string $to   Polylang URL.
	 */
	private function planned_change( string $from, string $to ): bool {
		return $this->plan->matches_url_change( $from, $to );
	}

	/**
	 * Whether a difference is unimported page chrome: the baseline printed TranslatePress's translation
	 * of a chrome string, and Polylang prints its source original (TPI-55).
	 *
	 * @param string $expected Baseline value.
	 * @param string $have     Polylang value.
	 * @param string $locale   Optional locale to limit the lookup to.
	 */
	private function is_chrome( string $expected, string $have, string $locale = '' ): bool {
		$key = "is_chrome\\0" . $locale . "\\0" . $expected . "\\0" . $have;
		if ( isset( $this->chrome_pairs[ $key ] ) ) {
			return $this->chrome_pairs[ $key ];
		}
		$original_candidates   = self::dictionary_value_candidates( $have );
		$translated_candidates = self::dictionary_value_candidates( $expected );
		$locales               = '' !== $locale ? array( $locale ) : array_map( 'strval', array_keys( $this->plan->locales ) );
		foreach ( $locales as $current ) {
			foreach ( TranslatePress::dictionary_exact( $this->plan->default, $current, $original_candidates, $translated_candidates, 300 ) as $row ) {
				if ( $expected === $row['translated'] && $have === $row['original'] && ! $this->plan->is_content_text( $row['original'] ) ) {
					$this->chrome_pairs[ $key ] = true;
					return true;
				}
			}
			foreach ( TranslatePress::gettext_exact( $current, $original_candidates, $translated_candidates, 300 ) as $row ) {
				if ( $expected === $row['translated'] && $have === $row['original'] ) {
					$this->chrome_pairs[ $key ] = true;
					return true;
				}
			}
		}
		$this->chrome_pairs[ $key ] = false;
		return false;
	}

	/**
	 * The verification locale of a URL: the matching Polylang language-prefix locale, else the
	 * default locale.
	 *
	 * @param string $url URL.
	 */
	private function locale_for_url( string $url ): string {
		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		foreach ( $this->plan->locales as $locale => $lang ) {
			$slug = (string) ( $this->plan->tp_slugs[ $locale ] ?? $lang );
			if ( '' !== $slug && str_starts_with( $path, '/' . $slug . '/' ) ) {
				return (string) $locale;
			}
		}
		return $this->plan->default;
	}

	/**
	 * Whether Chrome is configured for a verification locale (issue #279).
	 *
	 * @param string $locale Verification locale.
	 */
	private function chrome_configured_for_locale( string $locale ): bool {
		$lang         = (string) ( $this->plan->locales[ $locale ] ?? ( $locale === $this->plan->default ? $this->plan->polylang->default_language() : $locale ) );
		$default_lang = (string) $this->plan->polylang->default_language();
		return ChromeSetup::configured_for_language( $lang, $default_lang );
	}

	/**
	 * The difference line for a TranslatePress address that Polylang no longer leads to the translation:
	 * neither a 200 showing it nor one 301 to its permalink (TPI-44). Null when it does.
	 *
	 * @param array<string, mixed>      $pair   The compared pair.
	 * @param int                       $status TranslatePress's status.
	 * @param array<string, mixed>|null $old    Polylang's render of the TranslatePress address.
	 * @param array<string, mixed>      $pll    Polylang's render of the permalink.
	 */
	private function lost( array $pair, int $status, ?array $old, array $pll ): ?string {
		$path = (string) wp_parse_url( (string) $pair['tp_url'], PHP_URL_PATH );
		if ( null === $old ) {
			return sprintf( '%s render: %s', $path, __( 'the page could not be rendered', 'companion-for-polylang' ) );
		}
		$permalink = untrailingslashit( (string) $pair['pll_url'] );
		if ( $this->redirects_to( $old, $permalink ) ) {
			return null;
		}
		$suffix = '';
		if ( 200 === (int) $old['status'] ) {
			$there = Renderer::head( (string) $old['html'] );
			$here  = Renderer::head( (string) $pll['html'] );
			$shows = '' === $there['canonical']
				? $there === $here
				: untrailingslashit( $there['canonical'] ) === ( '' === $here['canonical'] ? $permalink : untrailingslashit( $here['canonical'] ) );
			if ( $shows ) {
				return null;
			}
			$suffix = ', ' . __( 'another page', 'companion-for-polylang' );
		}
		return sprintf( '%s status: TranslatePress %d, Polylang %d%s', $path, $status, (int) $old['status'], $suffix );
	}

	/**
	 * Whether a render is a 301 to the given address, allowing encoding and trailing-slash differences.
	 *
	 * @param array<string, mixed>|null $render  Polylang's render of the old address.
	 * @param string                    $address Target address.
	 */
	private function redirects_to( ?array $render, string $address ): bool {
		if ( null === $render || 301 !== (int) ( $render['status'] ?? 0 ) ) {
			return false;
		}
		$location = trim( (string) ( $render['location'] ?? '' ) );
		return '' !== $location && ( self::same_url( $location, $address ) || self::path_key( $location ) === self::path_key( $address ) );
	}

	/**
	 * Whether the hreflang sets differ (TPI-20, TPI-57): the languages must be the same, and the URL of
	 * a language whose TranslatePress URL TranslatePress could have served (it is in the address map)
	 * must match. Free TranslatePress builds its URLs from the path it renders, so a URL that is not in
	 * the map is not one it served: that language is compared by language code only.
	 *
	 * @param array<string, string> $tp   TranslatePress's set, as printed.
	 * @param array<string, string> $want Its languages, URLs mapped.
	 * @param array<string, string> $have Polylang's languages, URLs as printed.
	 * @param array<string, string> $map  Address map.
	 */
	private static function hreflang_difference( array $tp, array $want, array $have, array $map ): bool {
		if ( array_keys( $want ) !== array_keys( $have ) ) {
			return true;
		}
		foreach ( $want as $lang => $url ) {
			if ( isset( $map[ $tp[ $lang ] ?? '' ] ) && $url !== $have[ $lang ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The same address, after decoding percent-escapes and dropping a trailing slash.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 */
	private static function same_url( string $a, string $b ): bool {
		return untrailingslashit( html_entity_decode( rawurldecode( trim( $a ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) )
			=== untrailingslashit( html_entity_decode( rawurldecode( trim( $b ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Whether a printed value is itself a dictionary translation in a language (TPI-58): another row
	 * translates some original to this value, so TranslatePress already printed a translation rather
	 * than the source language, and a row that translates this value again (TPI-46) must not count.
	 *
	 * @param string $locale Locale.
	 * @param string $value  Printed value.
	 */
	private function is_translation( string $locale, string $value ): bool {
		$key = self::text_key( $value );
		if ( ! isset( $this->translations[ $locale ][ $key ] ) ) {
			$this->translations[ $locale ][ $key ] = false;
			if ( '' !== $key ) {
				$candidates = self::dictionary_value_candidates( $value );
				foreach ( TranslatePress::dictionary_exact( $this->plan->default, $locale, array(), $candidates ) as $row ) {
					if ( $row['original'] === $row['translated'] ) {
						continue;
					}
					if ( self::text_key( $row['translated'] ) === $key ) {
						$this->translations[ $locale ][ $key ] = true;
						break;
					}
				}
			}
		}
		return $this->translations[ $locale ][ $key ];
	}

	/**
	 * Text for comparing a printed value with a dictionary translation: entities decoded, whitespace
	 * collapsed and typography made plain.
	 *
	 * @param string $text Text.
	 */
	private static function text_key( string $text ): string {
		return self::typography( ContentTranslator::visible( $text ) );
	}

	/**
	 * A title as the page prints it, entities decoded.
	 *
	 * @param string $title Stored title.
	 */
	private static function printed( string $title ): string {
		return html_entity_decode( wptexturize( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Whether a post pair's source or translation has a variable SEO title (such as
	 * `%currentdate% - %title%`), whose rendered date/title can drift between production and Polylang.
	 *
	 * @param array<string, mixed> $pair Pair.
	 */
	private function post_has_date_variable( array $pair ): bool {
		$ids = array();
		if ( isset( $pair['source'] ) ) {
			$ids[] = (int) $pair['source'];
		}
		if ( isset( $pair['translation'] ) ) {
			$ids[] = (int) $pair['translation'];
		}
		return $this->ids_have_seo_variable( $ids );
	}

	/**
	 * Whether the post serving a URL (or any of its translations) has a variable SEO title.
	 *
	 * @param string $url URL.
	 */
	private function url_has_date_variable_title( string $url ): bool {
		$id = url_to_postid( $url );
		if ( $id > 0 ) {
			$ids = array( $id );
			if ( function_exists( 'pll_get_post_translations' ) ) {
				$ids = array_merge( $ids, array_map( 'intval', (array) pll_get_post_translations( $id ) ) );
			}
			if ( $this->ids_have_seo_variable( $ids ) ) {
				return true;
			}
		}
		foreach ( $this->plan->posts as $source_id ) {
			$group = array( (int) $source_id );
			$match = self::same_url( (string) get_permalink( (int) $source_id ), $url );
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = $this->plan->polylang_post( (int) $source_id, $lang );
				if ( null === $translation ) {
					continue;
				}
				$group[] = $translation;
				if ( self::same_url( (string) get_permalink( $translation ), $url ) ) {
					$match = true;
				}
			}
			if ( $match && $this->ids_have_seo_variable( $group ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any of the posts has a variable Rank Math or Yoast SEO title.
	 *
	 * @param int[] $ids Post IDs.
	 */
	private function ids_have_seo_variable( array $ids ): bool {
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			foreach ( array( 'rank_math_title', '_yoast_wpseo_title' ) as $key ) {
				$value = get_post_meta( $id, $key, true );
				if ( is_string( $value ) && null !== self::variable( $value ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * An SEO variable left unreplaced in a value (TPI-38): Rank Math's `%date%` and `%sep%`, Yoast's
	 * `%%sitename%%`. A percent sign alone, as in `5% mérinos`, is not one.
	 *
	 * @param string $value Value.
	 */
	private static function variable( string $value ): ?string {
		return preg_match( '/%%[a-z][a-z0-9_]*%%|%[a-z][a-z0-9_]*%/i', $value, $m ) ? $m[0] : null;
	}

	/**
	 * Text with typographic quotes, dashes, ellipses and spaces made plain.
	 *
	 * @param string $text Text.
	 */
	private static function typography( string $text ): string {
		return strtr(
			$text,
			array(
				'‘'        => "'",
				'’'        => "'",
				'“'        => '"',
				'”'        => '"',
				'–'        => '-',
				'—'        => '-',
				'″'        => '"',
				'′'        => "'",
				'…'        => '...',
				'„'        => '"',
				"\u{00A0}" => ' ',
			)
		);
	}

	/**
	 * An hreflang set by language code, without region variants and `x-default`, URLs mapped.
	 *
	 * @param array<string, string> $set Set.
	 * @param array<string, string> $map TranslatePress URL => Polylang URL.
	 * @return array<string, string>
	 */
	private static function languages( array $set, array $map ): array {
		$out = array();
		foreach ( $set as $code => $url ) {
			if ( 'x-default' === $code || str_contains( $code, '-' ) ) {
				continue;
			}
			$out[ $code ] = $map[ $url ] ?? $url;
		}
		ksort( $out );
		return $out;
	}
}
