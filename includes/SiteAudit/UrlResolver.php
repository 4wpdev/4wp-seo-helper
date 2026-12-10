<?php
/**
 * Audit URL → WordPress object (post / term).
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UrlResolver {
	/** @var array<string, array{id: int, kind: string}> */
	private static $cache = [];

	/** @var array<string, true> Hosts treated as this site (home + crawled host of the export). */
	private static $hosts = [];

	private static function host( string $url ): string {
		return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	/**
	 * Crawled pages of an export belong to the audited site (e.g. prod 4wp.dev on a local copy).
	 */
	public static function add_site_url( string $url ): void {
		$host = self::host( $url );
		if ( '' !== $host ) {
			self::$hosts[ $host ] = true;
		}
	}

	public static function is_internal( string $url ): bool {
		$host = self::host( $url );
		if ( '' === $host ) {
			return true;
		}
		self::add_site_url( home_url() );
		return isset( self::$hosts[ $host ] );
	}

	/**
	 * Rewrite the URL onto this site's host so a prod export resolves on any copy of the site.
	 */
	public static function to_local( string $url ): string {
		$parts = wp_parse_url( $url );
		$path  = (string) ( $parts['path'] ?? '/' );
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		return home_url( $path . $query );
	}

	/**
	 * @return array{id: int, kind: string}
	 */
	public static function resolve( string $url ): array {
		$key = md5( $url );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}

		$found = [ 'id' => 0, 'kind' => '' ];
		if ( self::is_internal( $url ) ) {
			$local   = self::to_local( $url );
			$post_id = url_to_postid( $local );
			if ( $post_id <= 0 && untrailingslashit( $local ) === untrailingslashit( home_url() ) ) {
				$post_id = (int) get_option( 'page_on_front' );
			}
			if ( $post_id > 0 ) {
				$found = [ 'id' => $post_id, 'kind' => 'post' ];
			} else {
				$term = self::resolve_term( $local );
				if ( null !== $term ) {
					$found = [ 'id' => (int) $term->term_id, 'kind' => 'term' ];
				}
			}
		}

		if ( count( self::$cache ) > 5000 ) {
			self::$cache = [];
		}
		self::$cache[ $key ] = $found;

		return $found;
	}

	/**
	 * Term archive by rewrite rules (handles custom taxonomies and /page/N/).
	 */
	private static function resolve_term( string $url ): ?\WP_Term {
		$vars = self::query_vars( $url );
		foreach ( get_taxonomies( [ 'public' => true ], 'objects' ) as $taxonomy ) {
			$qv   = 'category' === $taxonomy->name ? 'category_name' : ( 'post_tag' === $taxonomy->name ? 'tag' : (string) $taxonomy->query_var );
			$slug = '' !== $qv ? (string) ( $vars[ $qv ] ?? '' ) : '';
			if ( '' === $slug ) {
				continue;
			}
			$term = get_term_by( 'slug', basename( $slug ), $taxonomy->name );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}
		return null;
	}

	/**
	 * @return array<string, string> Query vars of the first matching rewrite rule.
	 */
	private static function query_vars( string $url ): array {
		global $wp_rewrite;
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$home = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home && str_starts_with( $path, $home ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		if ( '' === $path || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return [];
		}
		foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $regex => $query ) {
			if ( preg_match( '#^' . $regex . '#', $path, $matches ) || preg_match( '#^' . $regex . '#', $path . '/', $matches ) ) {
				$query = preg_replace( '/^index\.php\?/', '', (string) $query );
				$query = (string) preg_replace_callback(
					'/\$matches\[(\d+)\]/',
					static fn( $m ) => rawurlencode( (string) ( $matches[ (int) $m[1] ] ?? '' ) ),
					$query
				);
				parse_str( $query, $vars );
				return array_filter( array_map( 'strval', $vars ) );
			}
		}
		return [];
	}

	/**
	 * Human label for a URL that is not a post/term: archive, paginated page or not found.
	 */
	public static function describe_url( string $url ): string {
		$vars = self::query_vars( $url );
		$page = (int) ( $vars['paged'] ?? 0 );
		if ( ! empty( $vars['post_type'] ) && count( array_diff_key( $vars, [ 'post_type' => 1, 'paged' => 1, 'feed' => 1 ] ) ) === 0 ) {
			$type  = get_post_type_object( (string) $vars['post_type'] );
			$label = sprintf( /* translators: %s: post type */ __( 'Archive: %s', '4wp-seo-helper' ), $type ? $type->labels->name : $vars['post_type'] );
			/* translators: %d: page number */
			return $page > 1 ? $label . ' · ' . sprintf( __( 'page %d', '4wp-seo-helper' ), $page ) : $label;
		}
		return __( 'Not found in this WordPress', '4wp-seo-helper' );
	}

	public static function page_number( string $url ): int {
		return preg_match( '#/page/(\d+)/?$#', (string) wp_parse_url( $url, PHP_URL_PATH ), $m ) ? (int) $m[1] : 0;
	}

	/**
	 * @return array{label: string, edit: string, view: string}
	 */
	public static function describe( int $id, string $kind ): array {
		if ( 'post' === $kind && $id > 0 ) {
			return [
				'label' => (string) get_the_title( $id ),
				'edit'  => (string) get_edit_post_link( $id, 'raw' ),
				'view'  => (string) get_permalink( $id ),
			];
		}
		if ( 'term' === $kind && $id > 0 ) {
			$term = get_term( $id );
			if ( $term instanceof \WP_Term ) {
				$link = get_term_link( $term );
				return [
					'label' => $term->name,
					'edit'  => (string) get_edit_term_link( $term ),
					'view'  => is_string( $link ) ? $link : '',
				];
			}
		}
		return [ 'label' => '', 'edit' => '', 'view' => '' ];
	}
}
