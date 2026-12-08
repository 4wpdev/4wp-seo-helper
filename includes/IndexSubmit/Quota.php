<?php
/**
 * Daily submission limits and counters per provider.
 *
 * The limit is set in settings (default 30) and can never exceed 75% of the provider's
 * own daily quota (Google Indexing API: 200; Bing: read from its API, 100 until known;
 * IndexNow: no published quota, 10000 a day is used as the ceiling).
 */

namespace Forwp\SeoHelper\IndexSubmit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Quota {
	public const DEFAULT_LIMIT = 30;
	public const SAFETY_SHARE  = 0.75;

	private const OPTION_COUNTS = 'forwp_seo_index_submit_counts';

	/** Provider's own daily quota. */
	public static function provider_quota( string $provider ): int {
		if ( Settings::PROVIDER_GOOGLE === $provider ) {
			return 200;
		}
		if ( Settings::PROVIDER_INDEXNOW === $provider ) {
			return 10000;
		}
		$bing = (int) get_option( Settings::OPTION_BING_QUOTA, 0 );
		return $bing > 0 ? $bing : 100;
	}

	/** Highest limit the settings accept: provider quota minus 25%. */
	public static function max_limit( string $provider ): int {
		return max( 1, (int) floor( self::provider_quota( $provider ) * self::SAFETY_SHARE ) );
	}

	public static function limit( string $provider ): int {
		$saved = (int) get_option( Settings::limit_option( $provider ), self::DEFAULT_LIMIT );
		return max( 0, min( $saved > 0 ? $saved : self::DEFAULT_LIMIT, self::max_limit( $provider ) ) );
	}

	public static function used( string $provider ): int {
		$counts = get_option( self::OPTION_COUNTS, [] );
		$row    = is_array( $counts ) && isset( $counts[ $provider ] ) && is_array( $counts[ $provider ] ) ? $counts[ $provider ] : [];
		return ( $row['date'] ?? '' ) === self::today() ? (int) ( $row['count'] ?? 0 ) : 0;
	}

	public static function remaining( string $provider ): int {
		return max( 0, self::limit( $provider ) - self::used( $provider ) );
	}

	public static function add( string $provider, int $count = 1 ): void {
		$counts = get_option( self::OPTION_COUNTS, [] );
		$counts = is_array( $counts ) ? $counts : [];

		$counts[ $provider ] = [
			'date'  => self::today(),
			'count' => self::used( $provider ) + $count,
		];
		update_option( self::OPTION_COUNTS, $counts, false );
	}

	/** Quota day in UTC (Google resets at Pacific midnight, Bing at UTC midnight; UTC keeps us on the safe side of both with the 25% margin). */
	private static function today(): string {
		return gmdate( 'Y-m-d' );
	}
}
