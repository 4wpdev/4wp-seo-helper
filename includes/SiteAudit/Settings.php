<?php
/**
 * Site Audit provider settings.
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {
	public const OPTION_PROVIDERS  = 'forwp_seo_site_audit_providers';
	public const OPTION_AHREFS_KEY = 'forwp_seo_site_audit_ahrefs_key';

	/**
	 * @return array{enabled: bool, mode: string}
	 */
	public static function provider( string $id ): array {
		$all  = (array) get_option( self::OPTION_PROVIDERS, [] );
		$item = (array) ( $all[ $id ] ?? [] );
		return [
			'enabled' => (bool) ( $item['enabled'] ?? in_array( $id, [ 'ahrefs', 'gsc' ], true ) ),
			'mode'    => (string) ( $item['mode'] ?? ( 'gsc' === $id ? 'api' : 'manual' ) ),
		];
	}

	/**
	 * @param array<string, array{enabled: bool, mode: string}> $providers
	 */
	public static function save_providers( array $providers ): void {
		update_option( self::OPTION_PROVIDERS, $providers, false );
	}

	public static function ahrefs_key(): string {
		return (string) get_option( self::OPTION_AHREFS_KEY, '' );
	}

	public static function save_ahrefs_key( string $key ): void {
		update_option( self::OPTION_AHREFS_KEY, trim( $key ), false );
	}
}
