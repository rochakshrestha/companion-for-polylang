<?php
/**
 * Provider response validation and rate-limit retry branches (docs/specs/machine-translation.md,
 * MT-04, MT-05, MT-08).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Tests\Unit;

use CompanionForPolylang\Modules\Mt\MtProvider;
use WP_Error;
use WP_UnitTestCase;

/**
 * Google and Gemini responses, malformed payloads and retry failures.
 */
class MtProviderTest extends WP_UnitTestCase {

	/**
	 * Removes HTTP and retry filters.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'cfpll_mt_retry_delay' );
		parent::tear_down();
	}

	/**
	 * Mocks wp_remote_post with a list of responses: WP_Error or [code, body].
	 *
	 * @param array<int, mixed> $queue Responses.
	 * @param int               $calls Number of captured requests, by reference.
	 */
	private function mock_http( array $queue, int &$calls ): void {
		$calls = 0;
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $queue, &$calls ) {
				unset( $args, $url );
				$next = $queue[ $calls ] ?? end( $queue );
				++$calls;
				if ( $next instanceof WP_Error ) {
					return $next;
				}
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => (string) ( $next[1] ?? '' ),
					'response' => array(
						'code'    => (int) ( $next[0] ?? 200 ),
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * Empty fields return empty strings without calling the provider, for Google and Gemini.
	 *
	 * @spec MT-04
	 */
	public function test_empty_fields_skip_http_for_both_providers(): void {
		$provider = new MtProvider();
		$fields   = array(
			'title'   => '',
			'content' => '',
			'excerpt' => '',
		);
		$calls    = 0;
		$this->mock_http( array( array( 500, '{}' ) ), $calls );
		$this->assertSame( $fields, $provider->translate( $fields, 'en', 'fr', array(), 'key' ) );
		$this->assertSame( $fields, $provider->translate( $fields, 'en', 'fr', array( 'provider' => 'gemini' ), 'key' ) );
		$this->assertSame( 0, $calls );
	}

	/**
	 * Google rejects a matching row count whose translatedText is missing, non-string or empty.
	 *
	 * @spec MT-04
	 */
	public function test_google_rejects_invalid_translation_row(): void {
		$provider = new MtProvider();
		$fields   = array(
			'title'   => 'Wool',
			'content' => '',
			'excerpt' => '',
		);
		foreach ( array(
			'{"data":{"translations":[{}]}}',
			'{"data":{"translations":[{"translatedText":5}]}}',
			'{"data":{"translations":[{"translatedText":""}]}}',
		) as $body ) {
			$calls = 0;
			$this->mock_http( array( array( 200, $body ) ), $calls );
			$out = $provider->translate( $fields, 'en', 'fr', array(), 'key' );
			$this->assertInstanceOf( WP_Error::class, $out, $body );
			$this->assertSame( 'mt_response', $out->get_error_code() );
		}
	}

	/**
	 * Gemini surfaces transport and HTTP errors, rejects non-JSON text, skips fields that were not
	 * sent, and rejects a missing or empty field in a partial answer.
	 *
	 * @spec MT-05
	 */
	public function test_gemini_error_and_partial_answer_branches(): void {
		$provider = new MtProvider();
		$settings = array( 'provider' => 'gemini' );
		$fields   = array(
			'title'   => 'Wool',
			'content' => '',
			'excerpt' => '',
		);

		$calls = 0;
		$this->mock_http( array( new WP_Error( 'http_request_failed', 'offline' ) ), $calls );
		$out = $provider->translate( $fields, 'en', 'fr', $settings, 'key' );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'mt_http', $out->get_error_code() );

		$calls = 0;
		$this->mock_http( array( array( 500, '{"error":"no"}' ) ), $calls );
		$out = $provider->translate( $fields, 'en', 'fr', $settings, 'key' );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'mt_http', $out->get_error_code() );

		$calls = 0;
		$this->mock_http( array( array( 200, '{"candidates":[]}' ) ), $calls );
		$out = $provider->translate( $fields, 'en', 'fr', $settings, 'key' );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'mt_response', $out->get_error_code() );

		// Only title is sent; the empty content/excerpt are skipped from the parsed answer.
		$calls = 0;
		$this->mock_http( array( array( 200, wp_json_encode( array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => '{"title":"Laine"}' ) ) ) ) ) ) ) ) ), $calls );
		$this->assertSame(
			array(
				'title'   => 'Laine',
				'content' => '',
				'excerpt' => '',
			),
			$provider->translate( $fields, 'en', 'fr', $settings, 'key' )
		);

		// A partial answer that omits or empties a sent field is rejected.
		foreach ( array( '{}', '{"title":""}', '{"title":5}' ) as $text ) {
			$calls = 0;
			$this->mock_http( array( array( 200, wp_json_encode( array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => $text ) ) ) ) ) ) ) ) ), $calls );
			$out = $provider->translate( $fields, 'en', 'fr', $settings, 'key' );
			$this->assertInstanceOf( WP_Error::class, $out, $text );
			$this->assertSame( 'mt_response', $out->get_error_code() );
		}
	}

	/**
	 * A positive retry delay sleeps and retries; a second transport error is reported as mt_http.
	 *
	 * @spec MT-08
	 */
	public function test_retry_delay_and_second_transport_error(): void {
		$provider = new MtProvider();
		$fields   = array(
			'title'   => 'Wool',
			'content' => '',
			'excerpt' => '',
		);
		add_filter( 'cfpll_mt_retry_delay', static fn(): int => 1 );
		$calls = 0;
		$body  = wp_json_encode( array( 'data' => array( 'translations' => array( array( 'translatedText' => 'Laine' ) ) ) ) );
		$this->mock_http( array( array( 429, '{}' ), array( 200, $body ) ), $calls );
		$this->assertSame(
			array(
				'title'   => 'Laine',
				'content' => '',
				'excerpt' => '',
			),
			$provider->translate( $fields, 'en', 'fr', array(), 'key' )
		);
		$this->assertSame( 2, $calls );

		$calls = 0;
		$this->mock_http( array( array( 503, '{}' ), new WP_Error( 'http_request_failed', 'offline' ) ), $calls );
		$out = $provider->translate( $fields, 'en', 'fr', array(), 'key' );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'mt_http', $out->get_error_code() );
	}
}
