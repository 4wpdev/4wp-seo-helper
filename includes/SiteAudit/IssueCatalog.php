<?php
/**
 * Provider-neutral audit groups and issue codes (docs/site-audit/PARAMETERS.md).
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class IssueCatalog {
	public const TITLE_MAX       = 60;
	public const DESCRIPTION_MAX = 160;

	/**
	 * @return array<string, string> prefix => label
	 */
	public static function groups(): array {
		return [
			'http'     => __( 'HTTP status', '4wp-seo-helper' ),
			'link'     => __( 'Links', '4wp-seo-helper' ),
			'meta'     => __( 'Meta data', '4wp-seo-helper' ),
			'index'    => __( 'Indexability', '4wp-seo-helper' ),
			'redirect' => __( 'Redirects', '4wp-seo-helper' ),
			'dup'      => __( 'Duplicates', '4wp-seo-helper' ),
			'perf'     => __( 'Performance', '4wp-seo-helper' ),
			'img'      => __( 'Images', '4wp-seo-helper' ),
			'social'   => __( 'Social tags', '4wp-seo-helper' ),
			'hreflang' => __( 'Localization', '4wp-seo-helper' ),
			'ai'       => __( 'AI discoverability', '4wp-seo-helper' ),
			'other'    => __( 'Other', '4wp-seo-helper' ),
		];
	}

	/**
	 * Map a vendor issue name to our code by keywords. Unknown → other.<slug>.
	 *
	 * @return array{code: string, group: string}
	 */
	public static function map( string $raw ): array {
		$name  = strtolower( $raw );
		$rules = [
			'link'     => [ 'broken', 'link', 'anchor', 'orphan', 'mixed content' ],
			'redirect' => [ 'redirect' ],
			'meta'     => [ 'title', 'meta description', 'h1', 'description' ],
			'index'    => [ 'noindex', 'canonical', 'robots', 'indexnow', 'sitemap', 'nofollow' ],
			'dup'      => [ 'duplicate' ],
			'perf'     => [ 'slow', 'compress', 'too large', 'ttfb', 'size' ],
			'img'      => [ 'image', 'alt ' ],
			'social'   => [ 'open graph', 'twitter', 'og ' ],
			'hreflang' => [ 'hreflang', 'lang' ],
			'http'     => [ '4xx', '5xx', '3xx', '404', 'error page', 'timed out', 'no response' ],
			'ai'       => [ 'ai ', 'llms', 'bot' ],
		];

		$group = 'other';
		foreach ( $rules as $candidate => $words ) {
			foreach ( $words as $word ) {
				if ( str_contains( $name, $word ) ) {
					$group = $candidate;
					break 2;
				}
			}
		}

		return [
			'code'  => $group . '.' . substr( sanitize_title( $raw ), 0, 50 ),
			'group' => $group,
		];
	}

	public static function severity( string $raw ): string {
		$name = strtolower( $raw );
		foreach ( [ 'error', 'warning', 'notice' ] as $level ) {
			if ( str_contains( $name, $level ) ) {
				return $level;
			}
		}
		return 'unknown';
	}
}
