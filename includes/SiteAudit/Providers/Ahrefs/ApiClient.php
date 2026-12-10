<?php
/**
 * Ahrefs API v3 — Site Audit (https://docs.ahrefs.com/api/reference/site-audit).
 * Bearer key; projects must have verified ownership. Requests consume API units.
 */

namespace Forwp\SeoHelper\SiteAudit\Providers\Ahrefs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiClient {
	public const BASE = 'https://api.ahrefs.com/v3/site-audit';

	public function __construct( private string $key ) {}

	/**
	 * GET /projects — project health scores; used as the connection test.
	 *
	 * @return array{ok: bool, code: int, data: mixed, error: string}
	 */
	public function projects(): array {
		return $this->get( '/projects' );
	}

	/**
	 * @param array<string, scalar> $query
	 * @return array{ok: bool, code: int, data: mixed, error: string}
	 */
	public function get( string $path, array $query = [] ): array {
		if ( '' === $this->key ) {
			return [ 'ok' => false, 'code' => 0, 'data' => null, 'error' => __( 'API key is empty.', '4wp-seo-helper' ) ];
		}

		$response = wp_remote_get(
			add_query_arg( $query, self::BASE . $path ),
			[
				'headers' => [
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
				],
				'timeout' => 30,
			]
		);

		if ( is_wp_error( $response ) ) {
			return [ 'ok' => false, 'code' => 0, 'data' => null, 'error' => $response->get_error_message() ];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$ok   = $code >= 200 && $code < 300;

		return [
			'ok'    => $ok,
			'code'  => $code,
			'data'  => $data,
			'error' => $ok ? '' : (string) ( is_array( $data ) ? ( $data['error'] ?? wp_json_encode( $data ) ) : wp_remote_retrieve_response_message( $response ) ),
		];
	}
}
