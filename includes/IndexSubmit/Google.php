<?php
/**
 * Google Indexing API: URL_UPDATED notification with the Search Console OAuth token.
 *
 * Needs the https://www.googleapis.com/auth/indexing scope (reconnect Google once after
 * the update) and the connected account must be an owner of the Search Console property.
 */

namespace Forwp\SeoHelper\IndexSubmit;

use Forwp\SeoHelper\Gsc\Admin as GscAdmin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Google {
	public const SCOPE    = 'https://www.googleapis.com/auth/indexing';
	private const ENDPOINT = 'https://indexing.googleapis.com/v3/urlNotifications:publish';

	public static function is_ready(): bool {
		return class_exists( GscAdmin::class ) && GscAdmin::get_instance()->is_connected();
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	public static function submit( string $url ): array {
		if ( ! self::is_ready() ) {
			return self::result( false, __( 'Google is not connected (Search Console settings).', '4wp-seo-helper' ) );
		}

		$token = GscAdmin::get_instance()->get_access_token_for_sync();
		if ( '' === $token ) {
			return self::result( false, __( 'No Google access token. Reconnect Google.', '4wp-seo-helper' ) );
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			[
				'timeout' => 15,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode(
					[
						'url'  => $url,
						'type' => 'URL_UPDATED',
					]
				),
			]
		);

		if ( is_wp_error( $response ) ) {
			return self::result( false, $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return self::result( true, __( 'Sent to Google Indexing API.', '4wp-seo-helper' ) );
		}

		$body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$message = is_array( $body ) && ! empty( $body['error']['message'] ) ? (string) $body['error']['message'] : 'HTTP ' . $code;
		if ( 403 === $code && false !== stripos( $message, 'scope' ) ) {
			$message = __( 'Missing indexing permission: reconnect Google in Search Console settings.', '4wp-seo-helper' );
		}

		return self::result( false, 'Google: ' . $message );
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
