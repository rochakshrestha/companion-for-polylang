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
	 * Command, for its extraction and URL helpers.
	 *
	 * @var Command
	 */
	private Command $command;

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
	 * The plan's page chrome, read on first use in baseline mode.
	 *
	 * @var array<string, array{dictionary: array<string, string>, gettext: array<string, string>}>|null
	 */
	private ?array $chrome = null;

	/**
	 * Dictionary translations per locale, read once per locale: translated values keyed by normalized
	 * text, to tell a printed translation from a printed source value (TPI-58).
	 *
	 * @var array<string, array<string, true>>
	 */
	private array $translations = array();

	/**
	 * Dictionary rows per locale, cached for term-archive wording checks (TPI-50, TPI-55).
	 *
	 * @var array<string, list<array{original: string, translated: string}>>
	 */
	private array $dictionary = array();

	/**
	 * Child processes to run at once.
	 *
	 * @var int
	 */
	private int $jobs = 1;

	/**
	 * Whether to compare the full visible page text of both renders (TPI-20).
	 *
	 * @var bool
	 */
	private bool $compare_text = false;

	/**
	 * Constructor.
	 *
	 * @param Plan    $plan         Plan.
	 * @param Command $command      Command.
	 * @param int     $jobs         Child processes to run at once.
	 * @param bool    $compare_text Compare full visible page text.
	 */
	public function __construct( Plan $plan, Command $command, int $jobs = 1, bool $compare_text = false ) {
		$this->plan         = $plan;
		$this->command      = $command;
		$this->jobs         = max( 1, min( 32, $jobs ) );
		$this->compare_text = $compare_text;
	}

	/**
	 * Compares every translated URL; returns one line per difference.
	 *
	 * @return list<string>
	 */
	public function run(): array {
		$pairs = array();
		$map   = array();
		$jobs  = array();
		foreach ( $this->plan->posts as $id ) {
			$map[ $this->command->tp_url( $this->plan, $id, $this->plan->default ) ] = (string) get_permalink( $id );
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = (int) $this->plan->polylang_post( $id, $lang );
				if ( $translation <= 0 ) {
					continue;
				}
				$tp_url                = $this->command->tp_url( $this->plan, $id, $locale );
				$source_url            = $this->command->tp_url( $this->plan, $id, $locale, true );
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
				$jobs[ 'tp:' . $key ]  = Command::render_job( 'tp', $tp_url, $source_url );
				$jobs[ 'pll:' . $key ] = Command::render_job( 'pll', $pll_url );
				// The TranslatePress address, asked of Polylang: it must still reach the translation (TPI-44).
				if ( untrailingslashit( $tp_url ) !== untrailingslashit( $pll_url ) && ! $this->plan->uses_listed_base( (string) wp_parse_url( $tp_url, PHP_URL_PATH ), $lang ) ) {
					$jobs[ 'old:' . $key ]   = Command::render_job( 'pll', $tp_url );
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
				$jobs[ 'tp:' . $key ]  = Command::render_job( 'tp', $tp_url, $source_url );
				$jobs[ 'pll:' . $key ] = Command::render_job( 'pll', $link );
				if ( untrailingslashit( $tp_url ) !== untrailingslashit( $link ) && ! $this->plan->uses_listed_base( (string) wp_parse_url( $tp_url, PHP_URL_PATH ), $lang ) && ! $this->plan->lists_url_change( $tp_url, $link ) ) {
					$jobs[ 'old:' . $key ]   = Command::render_job( 'pll', $tp_url );
					$pairs[ $key ]['tp_url'] = $tp_url;
				}
				$word = $this->plan->pagination[ $lang ] ?? '';
				if ( $term->count > $per_page && '' !== $word ) {
					$pairs[ $key ]['page_url'] = trailingslashit( $tp_url ) . $word . '/2/';
					$pairs[ $key ]['pll_page'] = trailingslashit( $link ) . 'page/2/';
					$jobs[ 'page:' . $key ]    = Command::render_job( 'pll', $pairs[ $key ]['page_url'] );
				}
			}
		}
		if ( array() === $pairs ) {
			return array();
		}

		$renders = Spawner::run( $jobs, $this->jobs );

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
		$extracted = $this->command->extract( $this->plan, '', true, true, $printed );
		$extracted = is_array( $extracted ) ? $extracted : array(
			'posts'   => array(),
			'printed' => array(),
		);

		$lines = array();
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
				$text_expected = Renderer::visible_text( (string) $tp['html'] );
				$text_have     = Renderer::visible_text( (string) $pll['html'] );
				if ( $text_expected !== $text_have ) {
					$lines[] = sprintf( '%s text: visible text differs: %s', $path, self::text_difference( $text_expected, $text_have ) );
				}
			}

			if ( '' !== $a['canonical'] && ( $map[ $a['canonical'] ] ?? $a['canonical'] ) !== $b['canonical'] ) {
				$lines[] = sprintf( '%s canonical: TranslatePress "%s", Polylang "%s"', $path, $a['canonical'], $b['canonical'] );
			}

			$want = self::languages( $a['hreflang'], $map );
			$have = self::languages( $b['hreflang'], array() );
			if ( self::hreflang_difference( $a['hreflang'], $want, $have, $map ) ) {
				if ( isset( $pair['term'] ) && array() === $have && array() !== $want ) {
					$term = get_term( (int) $pair['source'] );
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
		return $lines;
	}

	/**
	 * Compares the Polylang site with a baseline (TPI-54, TPI-55): each baseline URL is matched to its
	 * Polylang URL through the address map (or by path when the hosts differ) and rendered in-process.
	 * Returns the differences by section.
	 *
	 * @param array{home: string, pages: array<int, array<string, mixed>>} $baseline Baseline.
	 * @param bool                                                         $verbose  List every staging noise line instead of a summary.
	 * @return array{content: list<string>, expected: list<string>, non_goals: list<string>, planned: list<string>, matched: int}
	 */
	public function against( array $baseline, bool $verbose = false ): array {
		$out           = array(
			'content'   => array(),
			'expected'  => array(),
			'non_goals' => array(),
			'planned'   => array(),
			'matched'   => 0,
		);
		$staging_noise = array(
			'canonical' => 0,
			'robots'    => 0,
		);
		$map           = $this->addresses();
		$term_contexts = $this->term_contexts();
		$paths         = array();
		$home          = untrailingslashit( home_url() );
		$current_host  = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$baseline_home = untrailingslashit( (string) ( $baseline['home'] ?? '' ) );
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
		foreach ( $baseline['pages'] as $page ) {
			$url = (string) ( $page['url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$pll = $resolve( $url );
			if ( ! self::is_absolute_url( $pll ) ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				$pll  = $home . ( '' === $path ? '/' : $path );
			}
			$entries[ $url ]        = $page;
			$match[ $url ]          = $pll;
			$jobs[ 'base:' . $url ] = Command::render_job( 'pll', $pll );
			$planned[ $url ]        = self::different_path( $url, $pll ) && $this->planned_change( $url, $pll );
		}
		$out['matched'] = count( $match );
		if ( array() === $match ) {
			return $out;
		}
		$renders = Spawner::run( $jobs, $this->jobs );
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
				$term_redirect = 301 === $wanted && 200 === $status && $this->is_term_archive_url( $pll );
				if ( ! empty( $planned[ $url ] ) || $this->plan->matches_url_change( $url, $pll ) || $term_redirect ) {
					$out['planned'][] = sprintf( '%s status: baseline %d, Polylang %d (a planned URL change)', $path, $wanted, $status );
				} else {
					$out['content'][] = sprintf( '%s status: baseline %d, Polylang %d', $path, $wanted, $status );
				}
				continue;
			}
			if ( ! empty( $planned[ $url ] ) ) {
				$out['planned'][] = sprintf( '%s -> %s (a planned URL change)', self::decoded_path( $url ), self::decoded_path( $pll ) );
			}
			$ctx                = $term_contexts[ self::path_key( $url ) ] ?? $term_contexts[ self::path_key( $pll ) ] ?? null;
			$expected_canonical = '' === (string) ( $page['canonical'] ?? '' ) ? '' : $resolve( (string) $page['canonical'] );
			$have_canonical     = (string) $head['canonical'];
			$is_source_baseline = null !== $ctx && $ctx['source'] !== $ctx['translation']
				&& '' !== $expected_canonical && '' !== $ctx['source_link']
				&& self::same_url( $expected_canonical, $ctx['source_link'] )
				&& ! self::same_url( $pll, $ctx['source_link'] );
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
				if ( $is_source_baseline && 'lang' === $name ) {
					$out['expected'][] = sprintf( '%s %s: baseline captured the source term archive (default language): baseline "%s", Polylang "%s"', $path, $name, $expected, $have );
					continue;
				}
				if ( $is_source_baseline && 'description' === $name && $this->term_description_matches_source( (int) $ctx['source'], (int) $ctx['translation'], $expected, $have ) ) {
					$out['expected'][] = sprintf( '%s %s: baseline captured the source term archive (description): baseline "%s", Polylang "%s"', $path, $name, $expected, $have );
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
			if ( $is_source_baseline && '' !== $expected_canonical && self::same_url( $expected_canonical, $ctx['source_link'] ) && ( '' === $have_canonical || self::same_url( $have_canonical, $pll ) ) ) {
				$out['expected'][] = sprintf( '%s canonical: baseline captured the source term archive (baseline "%s", Polylang "%s")', $path, $expected_canonical, $have_canonical );
			} elseif ( '' !== $expected_canonical && ! self::same_url( $expected_canonical, $have_canonical ) ) {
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
				$term_hreflang = null;
				if ( null !== $ctx ) {
					if ( array() === $want && array() !== $have ) {
						$term_hreflang = __( 'baseline term archive has no hreflang links', 'companion-for-polylang' );
					} elseif ( array() !== $want && array_keys( $want ) === array_keys( $have ) ) {
						$term_hreflang = __( 'term archive hreflang URLs changed with translated term slugs', 'companion-for-polylang' );
					}
				}
				if ( null !== $term_hreflang ) {
					$out['expected'][] = sprintf( '%s hreflang: %s: baseline %s, Polylang %s', $path, $term_hreflang, (string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $have, JSON_UNESCAPED_SLASHES ) );
				} else {
					$out['content'][] = sprintf( '%s hreflang: baseline %s, Polylang %s', $path, (string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $have, JSON_UNESCAPED_SLASHES ) );
				}
			}
			if ( $this->compare_text ) {
				$expected_hash = (string) ( $page['text_hash'] ?? '' );
				$have_text     = Renderer::visible_text( (string) ( $render['html'] ?? '' ) );
				if ( '' === $expected_hash ) {
					$out['content'][] = sprintf( '%s text: baseline has no text hash; take a fresh snapshot', $path );
				} elseif ( ! hash_equals( $expected_hash, hash( 'sha256', $have_text ) ) ) {
					$out['content'][] = sprintf( '%s text: visible text differs from baseline (Polylang hash %s)', $path, hash( 'sha256', $have_text ) );
				}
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
		return $out;
	}

	/**
	 * Whether a URL is the address of a translated term archive in the plan.
	 *
	 * @param string $url URL.
	 */
	private function is_term_archive_url( string $url ): bool {
		foreach ( $this->plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$links = array( get_term_link( $term ) );
			foreach ( array_keys( $this->plan->locales ) as $locale ) {
				$links[] = $this->plan->tp_term_path( $term, $locale );
			}
			foreach ( $links as $link ) {
				if ( is_string( $link ) && '' !== $link && self::same_url( $link, $url ) ) {
					return true;
				}
			}
		}
		return false;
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
	 * It compares names case-insensitively and replaces the source and translated term names (including
	 * their URL-decoded slugs) with one placeholder, so capitalization and translated names cannot
	 * produce a false difference. Remaining text must match after removing the localized archive label
	 * vocabulary; a difference outside those parts stays counted. TranslatePress dictionary rows can
	 * supply another wording for the term name or translated archive title on real sites.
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
		$e       = self::term_fold( $plain_e );
		$h       = self::term_fold( $plain_h );
		if ( $e === $h ) {
			return __( 'term-archive capitalization', 'companion-for-polylang' );
		}

		$e_main = $e;
		$h_main = $h;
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

		$source_name     = self::term_fold( wp_strip_all_tags( $source->name ) );
		$translated_name = self::term_fold( wp_strip_all_tags( $translation->name ) );
		$e_has_source    = '' !== $source_name && str_contains( $e_main, $source_name );
		$h_has_source    = '' !== $source_name && str_contains( $h_main, $source_name );
		$e_has_trans     = '' !== $translated_name && str_contains( $e_main, $translated_name );
		$h_has_trans     = '' !== $translated_name && str_contains( $h_main, $translated_name );
		$names_differ    = ( $e_has_source && $h_has_trans && ! $h_has_source ) || ( $e_has_trans && $h_has_source && ! $e_has_source );
		$base            = $this->term_name_variants( $source, $translation );

		$ce = self::replace_term_names( $e_main, $base );
		$ch = self::replace_term_names( $h_main, $base );
		if ( $ce === $ch ) {
			return $names_differ
				? __( 'translated term name (TranslatePress printed the source term name)', 'companion-for-polylang' )
				: __( 'term-archive capitalization', 'companion-for-polylang' );
		}
		if ( $names_differ && ( "\x1f" === $ce || "\x1f" === $ch ) ) {
			$other = "\x1f" === $ce ? $ch : $ce;
			if ( self::strip_archive_labels( $other ) === "\x1f" ) {
				return __( 'translated term name and archive suffix', 'companion-for-polylang' );
			}
		}
		$se = self::strip_archive_labels( $ce );
		$sh = self::strip_archive_labels( $ch );
		if ( '' !== $se && $se === $sh ) {
			return $names_differ
				? __( 'archive label wording and translated term name', 'companion-for-polylang' )
				: __( 'archive label wording (language pack)', 'companion-for-polylang' );
		}

		$aliases = $this->term_dictionary_aliases( $base, $locale );
		if ( array() !== $aliases ) {
			$all = array_values( array_unique( array_merge( $base, $aliases ) ) );
			$ce  = self::replace_term_names( $e_main, $all );
			$ch  = self::replace_term_names( $h_main, $all );
			$se  = self::strip_archive_labels( $ce );
			$sh  = self::strip_archive_labels( $ch );
			if ( '' !== $se && $se === $sh ) {
				return __( 'translated term name (TranslatePress wording)', 'companion-for-polylang' );
			}
		}
		return null;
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
	 * @param \WP_Term $source      Source term.
	 * @param \WP_Term $translation Translation term.
	 * @return list<string>
	 */
	private function term_name_variants( \WP_Term $source, \WP_Term $translation ): array {
		$source_slug      = rawurldecode( $source->slug );
		$translation_slug = rawurldecode( $translation->slug );
		$names            = array(
			$source->name,
			$translation->name,
			$source_slug,
			$translation_slug,
			str_replace( array( '-', '_' ), ' ', $source_slug ),
			str_replace( array( '-', '_' ), ' ', $translation_slug ),
		);
		$out              = array();
		foreach ( $names as $name ) {
			$name = self::term_fold( wp_strip_all_tags( (string) $name ) );
			if ( '' !== $name ) {
				$out[ $name ] = true;
			}
		}
		$out = array_keys( $out );
		usort( $out, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $out;
	}

	/**
	 * Replaces case-folded term names with a placeholder so a difference in translation or
	 * capitalization does not count as content (TPI-50).
	 *
	 * @param string   $text  Folded text.
	 * @param string[] $names Folded names, longest first.
	 */
	private static function replace_term_names( string $text, array $names ): string {
		$names = array_values( array_unique( $names ) );
		usort( $names, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $names as $name ) {
			if ( '' === $name ) {
				continue;
			}
			$text = (string) preg_replace( '/' . preg_quote( $name, '/' ) . '/u', "\x1f", $text );
		}
		return $text;
	}

	/**
	 * Removes localized archive label words from folded term-archive title/H1 text and punctuation, so
	 * `Archiv` vs `Archives`, `Archivi di` vs `Archives`, and colon labels compare equal around the
	 * term placeholder (TPI-50).
	 *
	 * @param string $text Folded text with term placeholder.
	 */
	private static function strip_archive_labels( string $text ): string {
		$latin = array(
			'archives',
			'archive',
			'archiv',
			'archivi',
			'archivio',
			'archivo',
			'archivos',
			'archivio',
			'arkisto',
			'arkistot',
			'archief',
			'archieven',
			'arkiv',
			'archiwum',
			'archiwa',
			'archivy',
			'tag',
			'label',
			'etikett',
			'schlagwort',
			'etichetta',
			'etiqueta',
			'rótulo',
			'rotulo',
			'category',
			'kategorie',
			'categoria',
			'categorie',
			'categorias',
			'di',
			'de',
			'des',
			'der',
			'du',
			'del',
			'della',
			'delle',
			'degli',
			'da',
			'of',
			'and',
		);
		$text  = (string) preg_replace_callback(
			'/[a-z0-9]+/',
			static fn( array $m ): string => in_array( $m[0], $latin, true ) ? ' ' : $m[0],
			$text
		);
		foreach ( array( 'アーカイブ', 'アーカイブス', '档案', '存档', '归档', '分類', '分类', '标签', '標籤', 'अभिलेख', 'अभिलेखहरू', 'श्रेणी', 'वर्ग', 'ट्याग' ) as $label ) {
			$text = str_replace( $label, ' ', $text );
		}
		return (string) preg_replace( '/[^\p{L}\p{N}\x1f]+/u', '', $text );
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
	 * Dictionary rows for a locale, read once (TPI-58).
	 *
	 * @param string $locale Locale.
	 * @return list<array{original: string, translated: string}>
	 */
	private function dictionary_rows( string $locale ): array {
		if ( ! isset( $this->dictionary[ $locale ] ) ) {
			$this->dictionary[ $locale ] = TranslatePress::dictionary_rows( $this->plan->default, $locale );
		}
		return $this->dictionary[ $locale ];
	}

	/**
	 * Additional translated term-name/title variants from TranslatePress's dictionary for a locale:
	 * a row whose original contains one of the term's names/slugs supplies another translated spelling.
	 *
	 * @param string[] $base   Base folded names.
	 * @param string   $locale Locale.
	 * @return string[]
	 */
	private function term_dictionary_aliases( array $base, string $locale ): array {
		$aliases = array();
		foreach ( $this->dictionary_rows( $locale ) as $row ) {
			if ( strlen( $row['original'] ) > 120 || strlen( $row['translated'] ) > 120 ) {
				continue;
			}
			$original   = self::term_fold( $row['original'] );
			$translated = self::term_fold( $row['translated'] );
			if ( '' === $original || '' === $translated ) {
				continue;
			}
			foreach ( $base as $name ) {
				if ( '' !== $name && ( str_contains( $original, $name ) || str_contains( $name, $original ) ) ) {
					$aliases[] = $translated;
					$parts     = self::split_title_tail( $row['translated'] );
					if ( '' !== $parts['tail'] ) {
						$aliases[] = self::term_fold( $parts['main'] );
					}
					break;
				}
			}
		}
		return array_values( array_unique( $aliases ) );
	}

	/**
	 * Whether two page-chrome strings are the same source and its TranslatePress translation (TPI-50,
	 * TPI-55), comparing dictionary/gettext rows for the locale.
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
		$rows = array();
		foreach ( $this->dictionary_rows( $locale ) as $row ) {
			$rows[] = $row;
		}
		$chrome = $this->chrome_rows();
		if ( isset( $chrome[ $locale ] ) ) {
			foreach ( array_merge( $chrome[ $locale ]['dictionary'], $chrome[ $locale ]['gettext'] ) as $original => $translated ) {
				$rows[] = array(
					'original'   => (string) $original,
					'translated' => (string) $translated,
				);
			}
		}
		foreach ( $rows as $row ) {
			$original   = self::term_fold( $row['original'] );
			$translated = self::term_fold( $row['translated'] );
			if ( ( $e === $translated && $h === $original ) || ( $e === $original && $h === $translated ) ) {
				return true;
			}
		}
		// A full rendered title row can carry the translated site name without a separate site-name row.
		if ( strlen( $e ) >= 4 && strlen( $h ) >= 4 ) {
			foreach ( $rows as $row ) {
				$original   = self::term_fold( $row['original'] );
				$translated = self::term_fold( $row['translated'] );
				if (
					( str_contains( $translated, $e ) && str_contains( $original, $h ) )
					|| ( str_contains( $translated, $h ) && str_contains( $original, $e ) )
				) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The plan's page chrome rows, cached.
	 *
	 * @return array<string, array{dictionary: array<string, string>, gettext: array<string, string>}>
	 */
	private function chrome_rows(): array {
		if ( null === $this->chrome ) {
			$this->chrome = $this->plan->chrome();
		}
		return $this->chrome;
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
			$map[ $this->command->tp_url( $this->plan, $id, $this->plan->default ) ] = (string) get_permalink( $id );
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = (int) $this->plan->polylang_post( $id, $lang );
				if ( $translation <= 0 ) {
					continue;
				}
				$map[ $this->command->tp_url( $this->plan, $id, $locale ) ]       = (string) get_permalink( $translation );
				$map[ $this->command->tp_url( $this->plan, $id, $locale, true ) ] = (string) get_permalink( $translation );
			}
		}
		foreach ( $this->plan->terms as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$source_link = get_term_link( $term );
			if ( is_string( $source_link ) ) {
				$map[ $this->plan->tp_term_path( $term, $this->plan->default ) ] = $source_link;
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
	 * Whether a baseline description is the source term's description and Polylang prints the translated
	 * term's description, as when production redirected the translated archive to the source archive
	 * (TPI-55).
	 *
	 * @param int    $source_id      Source term ID.
	 * @param int    $translation_id Translation term ID.
	 * @param string $expected       Baseline description.
	 * @param string $have           Polylang description.
	 */
	private function term_description_matches_source( int $source_id, int $translation_id, string $expected, string $have ): bool {
		$source      = get_term( $source_id );
		$translation = get_term( $translation_id );
		if ( ! $source instanceof \WP_Term || ! $translation instanceof \WP_Term ) {
			return false;
		}
		$expected_key = self::term_fold( wp_strip_all_tags( $expected ) );
		$have_key     = self::term_fold( wp_strip_all_tags( $have ) );
		$source_key   = self::term_fold( wp_strip_all_tags( $source->description ) );
		$trans_key    = self::term_fold( wp_strip_all_tags( $translation->description ) );
		if ( '' === $expected_key || '' === $source_key || $expected_key !== $source_key || '' === $have_key ) {
			return false;
		}
		return $have_key === $trans_key || $have_key === $source_key;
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
	 */
	private function is_chrome( string $expected, string $have ): bool {
		foreach ( $this->chrome_rows() as $rows ) {
			foreach ( array_merge( $rows['dictionary'], $rows['gettext'] ) as $original => $translated ) {
				if ( $expected === (string) $translated && $have === (string) $original ) {
					return true;
				}
			}
		}
		return false;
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
		if ( ! isset( $this->translations[ $locale ] ) ) {
			$this->translations[ $locale ] = array();
			foreach ( $this->dictionary_rows( $locale ) as $row ) {
				if ( $row['original'] === $row['translated'] ) {
					continue;
				}
				$key = self::text_key( $row['translated'] );
				if ( '' !== $key ) {
					$this->translations[ $locale ][ $key ] = true;
				}
			}
		}
		return isset( $this->translations[ $locale ][ self::text_key( $value ) ] );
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
