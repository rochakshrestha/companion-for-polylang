<?php
/**
 * `wp cfpll tp-import verify` (TPI-20).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Tpi;

defined( 'ABSPATH' ) || exit;

/**
 * Renders every translated URL twice, as TranslatePress served it (TranslatePress context) and as Polylang
 * serves it now (Polylang's front-end context), each in-process in a WP-CLI child, and compares status,
 * `<html lang>`, `<title>`, meta description, the first H1, canonical and the hreflang set.
 *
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
	 * Constructor.
	 *
	 * @param Plan    $plan    Plan.
	 * @param Command $command Command.
	 */
	public function __construct( Plan $plan, Command $command ) {
		$this->plan    = $plan;
		$this->command = $command;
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
			$translations = $this->plan->polylang->post_translations( $id );
			$map[ $this->command->tp_url( $this->plan, $id, $this->plan->default ) ] = (string) get_permalink( $id );
			foreach ( $this->plan->locales as $locale => $lang ) {
				$translation = (int) ( $translations[ $lang ] ?? 0 );
				if ( $translation <= 0 ) {
					continue;
				}
				$tp_url                = $this->command->tp_url( $this->plan, $id, $locale );
				$pll_url               = (string) get_permalink( $translation );
				$map[ $tp_url ]        = $pll_url;
				$key                   = $id . ':' . $locale;
				$pairs[ $key ]         = array(
					'source'      => $id,
					'translation' => $translation,
					'locale'      => $locale,
					'pll_url'     => $pll_url,
				);
				$jobs[ 'tp:' . $key ]  = Command::render_job( 'tp', $tp_url );
				$jobs[ 'pll:' . $key ] = Command::render_job( 'pll', $pll_url );
			}
		}
		if ( array() === $pairs ) {
			return array();
		}

		$titles  = $this->command->extract( $this->plan, '', true, true );
		$renders = Spawner::run( $jobs );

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
			if ( (int) $tp['status'] !== (int) $pll['status'] ) {
				$lines[] = sprintf( '%s status: TranslatePress %d, Polylang %d', $path, (int) $tp['status'], (int) $pll['status'] );
				continue;
			}
			$a = Renderer::head( (string) $tp['html'] );
			$b = Renderer::head( (string) $pll['html'] );

			$source     = (string) get_post_field( 'post_title', $pair['source'] );
			$field      = $titles['posts'][ (string) $pair['source'] ][ $pair['locale'] ]['post_title'] ?? null;
			$translated = is_array( $field ) && ! empty( $field['translated'] ) ? (string) $field['value'] : $source;

			foreach ( array( 'lang', 'title', 'description', 'h1' ) as $name ) {
				$expected = array( $a[ $name ] );
				if ( in_array( $name, array( 'title', 'h1' ), true ) && $translated !== $source ) {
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
				$lines[] = sprintf( '%s %s: TranslatePress "%s", Polylang "%s"', $path, $name, $a[ $name ], $b[ $name ] );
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

			if ( '' !== $a['canonical'] && ( $map[ $a['canonical'] ] ?? $a['canonical'] ) !== $b['canonical'] ) {
				$lines[] = sprintf( '%s canonical: TranslatePress "%s", Polylang "%s"', $path, $a['canonical'], $b['canonical'] );
			}

			$want = self::languages( $a['hreflang'], $map );
			$have = self::languages( $b['hreflang'], array() );
			if ( $want !== $have ) {
				$lines[] = sprintf( '%s hreflang: TranslatePress %s, Polylang %s', $path, (string) wp_json_encode( $want, JSON_UNESCAPED_SLASHES ), (string) wp_json_encode( $have, JSON_UNESCAPED_SLASHES ) );
			}
		}
		return $lines;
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
