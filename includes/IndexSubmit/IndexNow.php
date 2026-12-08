<?php
/**
 * IndexNow: one ping that every participating engine shares (Bing, Yandex, Seznam,
 * Naver, Yep…). Google does not take part.
 *
 * The key is generated once and served as a plain-text file at /{key}.txt from the
 * site root, which proves the site owns it. No account or API key from an engine.
 */

namespace Forwp\SeoHelper\IndexSubmit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IndexNow {
	public const OPTION_KEY = 'forwp_seo_indexnow_key';

	private const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/** Site key (8–128 chars a-z A-Z 0-9 -), created on first use. */
	public static function key(): string {
		$key = (string) get_option( self::OPTION_KEY, '' );
		if ( ! preg_match( '/^[A-Za-z0-9-]{8,128}$/', $key ) ) {
			$key = bin2hex( random_bytes( 16 ) );
			update_option( self::OPTION_KEY, $key, false );
		}
		return $key;
	}

	public static function key_url(): string {
		return home_url( '/' . self::key() . '.txt' );
	}

	/** Serve /{key}.txt (hooked on init, before WordPress routes the request). */
	public static function maybe_serve_key(): void {
		$key = (string) get_option( self::OPTION_KEY, '' );
		if ( '' === $key || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$path = (string) wp_parse_url( wp_unslash( (string) $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
		$want = (string) wp_parse_url( self::key_url(), PHP_URL_PATH );
		if ( $path !== $want ) {
			return;
		}

		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo esc_html( $key );
		exit;
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	public static function submit( string $url ): array {
		$response = wp_remote_post(
			self::ENDPOINT,
			[
				'timeout' => 15,
				'headers' => [ 'Content-Type' => 'application/json; charset=utf-8' ],
				'body'    => wp_json_encode(
					[
						'host'        => (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ),
						'key'         => self::key(),
						'keyLocation' => self::key_url(),
						'urlList'     => [ $url ],
					]
				),
			]
		);

		if ( is_wp_error( $response ) ) {
			return self::result( false, 'IndexNow: ' . $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code || 202 === $code ) {
			return self::result( true, __( 'Sent to IndexNow.', '4wp-seo-helper' ) );
		}

		$reasons = [
			400 => __( 'bad request', '4wp-seo-helper' ),
			403 => __( 'key not valid (key file not reachable?)', '4wp-seo-helper' ),
			422 => __( 'URL does not belong to the host or key mismatch', '4wp-seo-helper' ),
			429 => __( 'too many requests', '4wp-seo-helper' ),
		];

		return self::result( false, 'IndexNow: HTTP ' . $code . ( isset( $reasons[ $code ] ) ? ' — ' . $reasons[ $code ] : '' ) );
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	private static function result( bool $ok, string $message ): array {
		return [
			'ok'      => $ok,
			'message' => $message,
		];
	}
}
