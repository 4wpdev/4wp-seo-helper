<?php
/**
 * Bing Webmaster Tools URL Submission API (direct to Bing; Yahoo, DuckDuckGo and
 * ChatGPT search use the Bing index). Not IndexNow: IndexNow shares URLs with every
 * participating engine, Bing's own API sends them to Bing only.
 */

namespace Forwp\SeoHelper\IndexSubmit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bing {
	private const API = 'https://ssl.bing.com/webmaster/api.svc/json/';

	public static function is_ready(): bool {
		return '' !== self::api_key();
	}

	public static function site_url(): string {
		$saved = (string) get_option( Settings::OPTION_BING_SITE, '' );
		return '' !== $saved ? $saved : untrailingslashit( home_url( '/' ) );
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	public static function submit( string $url ): array {
		if ( ! self::is_ready() ) {
			return self::result( false, __( 'Bing API key is not set.', '4wp-seo-helper' ) );
		}

		$response = wp_remote_post(
			self::API . 'SubmitUrlBatch?apikey=' . rawurlencode( self::api_key() ),
			[
				'timeout' => 15,
				'headers' => [ 'Content-Type' => 'application/json; charset=utf-8' ],
				'body'    => wp_json_encode(
					[
						'siteUrl' => self::site_url(),
						'urlList' => [ $url ],
					]
				),
			]
		);

		if ( is_wp_error( $response ) ) {
			return self::result( false, $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return self::result( true, __( 'Sent to Bing.', '4wp-seo-helper' ) );
		}

		$body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$message = is_array( $body ) && ! empty( $body['Message'] ) ? (string) $body['Message'] : 'HTTP ' . $code;

		return self::result( false, 'Bing: ' . $message );
	}

	/**
	 * Read the site's daily quota from Bing and store it (the settings cap follows it).
	 *
	 * @return array{ok: bool, message: string, daily?: int, monthly?: int}
	 */
	public static function refresh_quota(): array {
		if ( ! self::is_ready() ) {
			return self::result( false, __( 'Bing API key is not set.', '4wp-seo-helper' ) );
		}

		$response = wp_remote_get(
			self::API . 'GetUrlSubmissionQuota?siteUrl=' . rawurlencode( self::site_url() ) . '&apikey=' . rawurlencode( self::api_key() ),
			[ 'timeout' => 15 ]
		);

		if ( is_wp_error( $response ) ) {
			return self::result( false, $response->get_error_message() );
		}

		$body  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$daily = is_array( $body ) && isset( $body['d']['DailyQuota'] ) ? (int) $body['d']['DailyQuota'] : -1;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || $daily < 0 ) {
			$message = is_array( $body ) && ! empty( $body['Message'] ) ? (string) $body['Message'] : 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
			return self::result( false, 'Bing: ' . $message );
		}

		$monthly = (int) ( $body['d']['MonthlyQuota'] ?? 0 );
		// The API returns what is left today; the highest value seen is the site's daily quota.
		update_option( Settings::OPTION_BING_QUOTA, max( $daily, (int) get_option( Settings::OPTION_BING_QUOTA, 0 ) ), false );
		update_option( Settings::OPTION_BING_QUOTA_AT, time(), false );

		$result            = self::result(
			true,
			/* translators: 1: daily quota, 2: monthly quota */
			sprintf( __( 'Bing quota left: %1$d today, %2$d this month.', '4wp-seo-helper' ), $daily, $monthly )
		);
		$result['daily']   = $daily;
		$result['monthly'] = $monthly;

		return $result;
	}

	/**
	 * Bing crawl data for one URL (GetUrlInfo). Bing's API has no "indexed" verdict:
	 * no crawl means not in the index; a crawl with HTTP 200 means it can be.
	 *
	 * @return array{ok: bool, message: string, crawled?: int, discovered?: int, http?: int}
	 */
	public static function url_info( string $url ): array {
		if ( ! self::is_ready() ) {
			return self::result( false, __( 'Bing API key is not set.', '4wp-seo-helper' ) );
		}

		$response = wp_remote_get(
			self::API . 'GetUrlInfo?siteUrl=' . rawurlencode( self::site_url() ) . '&url=' . rawurlencode( $url ) . '&apikey=' . rawurlencode( self::api_key() ),
			[ 'timeout' => 15 ]
		);
		if ( is_wp_error( $response ) ) {
			return self::result( false, $response->get_error_message() );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $body ) || ! isset( $body['d'] ) ) {
			$message = is_array( $body ) && ! empty( $body['Message'] ) ? (string) $body['Message'] : 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
			return self::result( false, 'Bing: ' . $message );
		}

		$info               = is_array( $body['d'] ) ? $body['d'] : [];
		$result             = self::result( true, '' );
		$result['crawled']    = self::ms_date( (string) ( $info['LastCrawledDate'] ?? '' ) );
		$result['discovered'] = self::ms_date( (string) ( $info['DiscoveryDate'] ?? '' ) );
		$result['http']       = (int) ( $info['HttpStatus'] ?? 0 );

		return $result;
	}

	/** "/Date(1700000000000)/" or "/Date(1700000000000+0000)/" → unix seconds; empty/min date → 0. */
	private static function ms_date( string $value ): int {
		if ( ! preg_match( '#\(\s*(-?\d+)#', $value, $m ) ) {
			return 0;
		}
		$seconds = (int) floor( (int) $m[1] / 1000 );
		return $seconds > 946684800 ? $seconds : 0; // Before 2000 = DateTime.MinValue: never.
	}

	private static function api_key(): string {
		return trim( (string) get_option( Settings::OPTION_BING_KEY, '' ) );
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
