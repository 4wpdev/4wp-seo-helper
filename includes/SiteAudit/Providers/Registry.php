<?php
/**
 * Registered Site Audit providers.
 */

namespace Forwp\SeoHelper\SiteAudit\Providers;

use Forwp\SeoHelper\SiteAudit\Providers\Ahrefs\Provider as AhrefsProvider;
use Forwp\SeoHelper\SiteAudit\Providers\Gsc\Provider as GscProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Registry {
	/**
	 * @return array<string, ProviderInterface>
	 */
	public static function all(): array {
		$providers = [
			new AhrefsProvider(),
			new GscProvider(),
			new Placeholder( 'semrush', 'Semrush' ),
			new Placeholder( 'serpstat', 'Serpstat' ),
			new Placeholder( 'se-ranking', 'SE Ranking' ),
		];

		/**
		 * @param list<ProviderInterface> $providers
		 */
		$providers = (array) apply_filters( 'forwp_seo_site_audit_providers', $providers );

		$out = [];
		foreach ( $providers as $provider ) {
			if ( $provider instanceof ProviderInterface ) {
				$out[ $provider->id() ] = $provider;
			}
		}
		return $out;
	}

	public static function get( string $id ): ?ProviderInterface {
		return self::all()[ $id ] ?? null;
	}
}
