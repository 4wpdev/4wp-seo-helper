<?php
/**
 * Live check of a URL from this server (HEAD, GET fallback).
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Checker {
	/**
	 * @return array{code: int, error: string}
	 */
	public static function status( string $url ): array {
		$args = [
			'timeout'     => 15,
			'redirection' => 0,
			'user-agent'  => 'Mozilla/5.0 (compatible; 4WP-SEO-Helper site audit)',
		];
		$response = wp_remote_head( $url, $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 0 === $code || 405 === $code || 403 === $code ) {
			$response = wp_remote_get( $url, $args + [ 'limit_response_size' => 1024 ] );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		}

		$error = '';
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
			if ( str_contains( $error, 'blocked requests' ) ) {
				$error = __( 'Blocked on this server (WP_HTTP_BLOCK_EXTERNAL). Allow the host in WP_ACCESSIBLE_HOSTS or check on production.', '4wp-seo-helper' );
			}
		}

		return [ 'code' => $code, 'error' => $error ];
	}
}
