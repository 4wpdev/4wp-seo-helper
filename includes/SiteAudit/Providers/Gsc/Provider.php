<?php
/**
 * Google Search Console: confirms audit URLs via URL Inspection (existing Gsc module connection).
 * GSC does not crawl links, so it enriches rows found by crawl providers.
 */

namespace Forwp\SeoHelper\SiteAudit\Providers\Gsc;

use Forwp\SeoHelper\Gsc\Admin as GscAdmin;
use Forwp\SeoHelper\Gsc\Client;
use Forwp\SeoHelper\Gsc\Module as GscModule;
use Forwp\SeoHelper\Gsc\PropertyResolver;
use Forwp\SeoHelper\SiteAudit\Providers\ProviderInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Provider implements ProviderInterface {
	public const ID = 'gsc';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Google Search Console';
	}

	public function modes(): array {
		return [ 'api' ];
	}

	public function is_available(): bool {
		return true;
	}

	public function description(): string {
		return __( 'Uses the Search Console connection from Settings. Confirms broken internal targets with URL Inspection.', '4wp-seo-helper' );
	}

	public function is_connected(): bool {
		return GscModule::get_instance()->is_enabled()
			&& GscAdmin::get_instance()->is_connected()
			&& '' !== GscAdmin::get_site_property();
	}

	/**
	 * @return array{ok: bool, coverage: string, error: string}
	 */
	public function inspect( string $url ): array {
		if ( ! $this->is_connected() ) {
			return [ 'ok' => false, 'coverage' => '', 'error' => __( 'Search Console is not connected.', '4wp-seo-helper' ) ];
		}
		$site  = GscAdmin::get_site_property();
		$token = GscAdmin::get_instance()->get_access_token_for_sync();
		if ( '' === $token ) {
			return [ 'ok' => false, 'coverage' => '', 'error' => __( 'Missing Google access token.', '4wp-seo-helper' ) ];
		}

		$result = ( new Client() )->inspect_url( $token, $site, PropertyResolver::rewrite_url_for_property( $url, $site ) );
		if ( isset( $result['error'] ) ) {
			return [ 'ok' => false, 'coverage' => '', 'error' => (string) $result['error'] ];
		}

		$index    = $result['inspectionResult']['indexStatusResult'] ?? [];
		$coverage = trim(
			sanitize_text_field( (string) ( $index['coverageState'] ?? '' ) ) . ' · ' . sanitize_text_field( (string) ( $index['pageFetchState'] ?? '' ) ),
			' ·'
		);

		return [ 'ok' => true, 'coverage' => $coverage, 'error' => '' ];
	}
}
