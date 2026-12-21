<?php
/**
 * Google Cloud Translation and Gemini HTTP calls (docs/specs/machine-translation.md, MT-04, MT-05, MT-08).
 *
 * @package CompanionForPolylang
 */

namespace CompanionForPolylang\Modules\Mt;

defined( 'ABSPATH' ) || exit;

/**
 * Sends post title, content and excerpt to the selected provider and validates its response.
 */
final class MtProvider {

	/**
	 * HTTP timeout in seconds per provider request. Long enough for slower Gemini models to answer
	 * without timing out a save-time translation.
	 */
	private const TIMEOUT = 60;

	/**
	 * Translates the non-empty fields into the target language.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields      Source fields.
	 * @param string                                                 $source_code Source language code.
	 * @param string                                                 $target_code Target language code.
	 * @param array<string, mixed>                                   $settings    Provider settings.
	 * @param string                                                 $key         API key.
	 * @return array{title: string, content: string, excerpt: string}|\WP_Error
	 */
	public function translate( array $fields, string $source_code, string $target_code, array $settings, string $key ): array|\WP_Error {
		$provider = isset( $settings['provider'] ) && is_string( $settings['provider'] ) ? $settings['provider'] : 'google';
		if ( 'gemini' === $provider ) {
			$model = isset( $settings['model'] ) && is_string( $settings['model'] ) && '' !== $settings['model'] ? $settings['model'] : 'gemini-4-helium';
			return $this->gemini( $fields, $source_code, $target_code, $model, $key );
		}
		return $this->google( $fields, $source_code, $target_code, $key );
	}

	/**
	 * Google Cloud Translation v2.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields      Fields.
	 * @param string                                                 $source_code Source code.
	 * @param string                                                 $target_code Target code.
	 * @param string                                                 $key         API key.
	 * @return array{title: string, content: string, excerpt: string}|\WP_Error
	 */
	private function google( array $fields, string $source_code, string $target_code, string $key ): array|\WP_Error {
		$sent = $this->non_empty( $fields );
		if ( array() === $sent ) {
			return array(
				'title'   => '',
				'content' => '',
				'excerpt' => '',
			);
		}
		$body     = wp_json_encode(
			array(
				'key'    => $key,
				'q'      => array_values( $sent ),
				'source' => $source_code,
				'target' => $target_code,
				'format' => 'html',
			)
		);
		$response = $this->post(
			'https://translation.googleapis.com/language/translate/v2',
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => (string) $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code > 299 ) {
			return new \WP_Error( 'mt_http', __( 'The machine translation provider failed.', 'companion-for-polylang' ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$rows    = is_array( $decoded ) && isset( $decoded['data']['translations'] ) && is_array( $decoded['data']['translations'] ) ? $decoded['data']['translations'] : null;
		if ( null === $rows || count( $rows ) !== count( $sent ) ) {
			return new \WP_Error( 'mt_response', __( 'The machine translation provider returned an invalid response.', 'companion-for-polylang' ) );
		}
		$out = array(
			'title'   => '',
			'content' => '',
			'excerpt' => '',
		);
		$i   = 0;
		foreach ( array_keys( $sent ) as $field ) {
			$row = $rows[ $i ] ?? null;
			if ( ! is_array( $row ) || ! isset( $row['translatedText'] ) || ! is_string( $row['translatedText'] ) || '' === $row['translatedText'] ) {
				return new \WP_Error( 'mt_response', __( 'The machine translation provider returned an invalid response.', 'companion-for-polylang' ) );
			}
			$out[ $field ] = $row['translatedText'];
			++$i;
		}
		return array(
			'title'   => (string) $out['title'],
			'content' => (string) $out['content'],
			'excerpt' => (string) $out['excerpt'],
		);
	}

	/**
	 * Gemini generateContent.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields      Fields.
	 * @param string                                                 $source_code Source code.
	 * @param string                                                 $target_code Target code.
	 * @param string                                                 $model       Model.
	 * @param string                                                 $key         API key.
	 * @return array{title: string, content: string, excerpt: string}|\WP_Error
	 */
	private function gemini( array $fields, string $source_code, string $target_code, string $model, string $key ): array|\WP_Error {
		$sent = $this->non_empty( $fields );
		if ( array() === $sent ) {
			return array(
				'title'   => '',
				'content' => '',
				'excerpt' => '',
			);
		}
		$prompt   = sprintf(
			'Translate the following WordPress post fields from %1$s to %2$s. Return only a JSON object with string keys title, content and excerpt; keep HTML markup in content. Fields: %3$s',
			$source_code,
			$target_code,
			(string) wp_json_encode( $sent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
		);
		$body     = wp_json_encode(
			array(
				'contents'         => array(
					array(
						'parts' => array(
							array( 'text' => $prompt ),
						),
					),
				),
				'generationConfig' => array( 'responseMimeType' => 'application/json' ),
			)
		);
		$response = $this->post(
			'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent', // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- WordPress AI Client requires WP 7.0; this plugin supports WP 6.8 and the spec uses the site's own key.
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $key,
				),
				'body'        => (string) $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code > 299 ) {
			return new \WP_Error( 'mt_http', __( 'The machine translation provider failed.', 'companion-for-polylang' ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$text    = is_array( $decoded ) && isset( $decoded['candidates'][0]['content']['parts'][0]['text'] ) ? $decoded['candidates'][0]['content']['parts'][0]['text'] : null;
		$parsed  = is_string( $text ) ? json_decode( trim( $text ), true ) : null;
		if ( ! is_array( $parsed ) ) {
			return new \WP_Error( 'mt_response', __( 'The machine translation provider returned an invalid response.', 'companion-for-polylang' ) );
		}
		$out = array(
			'title'   => '',
			'content' => '',
			'excerpt' => '',
		);
		foreach ( array_keys( $fields ) as $field ) {
			if ( ! isset( $sent[ $field ] ) ) {
				continue;
			}
			if ( ! isset( $parsed[ $field ] ) || ! is_string( $parsed[ $field ] ) || '' === $parsed[ $field ] ) {
				return new \WP_Error( 'mt_response', __( 'The machine translation provider returned an invalid response.', 'companion-for-polylang' ) );
			}
			$out[ $field ] = $parsed[ $field ];
		}
		return array(
			'title'   => (string) $out['title'],
			'content' => (string) $out['content'],
			'excerpt' => (string) $out['excerpt'],
		);
	}

	/**
	 * Sends one HTTPS POST, retrying rate-limit responses once with a short backoff.
	 *
	 * @param string               $url  Fixed provider endpoint.
	 * @param array<string, mixed> $args Request arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function post( string $url, array $args ): array|\WP_Error {
		$response = wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'mt_http', __( 'The machine translation provider failed.', 'companion-for-polylang' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $code, array( 429, 503 ), true ) ) {
			return $response;
		}
		$delay = (int) apply_filters( 'cfpll_mt_retry_delay', 500, 0, $code );
		if ( $delay > 0 ) {
			usleep( min( 5000, $delay ) * 1000 );
		}
		$response = wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'mt_http', __( 'The machine translation provider failed.', 'companion-for-polylang' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 429, 503 ), true ) ) {
			return new \WP_Error( 'mt_rate_limited', __( 'The machine translation provider rate-limited the request. Wait a little and run the action again.', 'companion-for-polylang' ) );
		}
		return $response;
	}

	/**
	 * The non-empty fields in fixed order title, content, excerpt.
	 *
	 * @param array{title: string, content: string, excerpt: string} $fields Fields.
	 * @return array<string, string>
	 */
	private function non_empty( array $fields ): array {
		$out = array();
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			$value = isset( $fields[ $field ] ) ? (string) $fields[ $field ] : '';
			if ( '' !== $value ) {
				$out[ $field ] = $value;
			}
		}
		return $out;
	}
}
