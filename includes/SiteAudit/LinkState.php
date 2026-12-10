<?php
/**
 * Broken-link registry across imports.
 *
 * Every import of a "Links to 4xx/5xx" export:
 *  - new pair       → open, first_seen = import time
 *  - pair seen again → last_seen updated (re-opened if it was fixed)
 *  - open pair missing from the import (same status class) → fixed, resolved_by = import
 * Live re-check with 2xx/3xx → fixed, resolved_by = live.
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

final class LinkState {
	public const PER_PAGE = 50;

	/**
	 * @return array{new: int, fixed: int, seen: int}
	 */
	public static function sync( int $snapshot_id ): array {
		global $wpdb;
		$snapshot = Repository::snapshot( $snapshot_id );
		if ( null === $snapshot || Repository::KIND_LINKS !== $snapshot['kind'] ) {
			return [ 'new' => 0, 'fixed' => 0, 'seen' => 0 ];
		}
		$links    = Schema::links_table();
		$state    = Schema::link_state_table();
		$time     = (string) $snapshot['created_at'];
		$provider = (string) $snapshot['provider'];

		self::resolve_missing_objects( $snapshot_id );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$state}
					( pair_hash, provider, from_url, to_url, to_status, anchor, nofollow, is_internal, from_object_id, from_object_kind, first_seen, last_seen, first_snapshot_id, last_snapshot_id )
				SELECT pair_hash, %s, from_url, to_url, to_status, anchor, nofollow, is_internal, from_object_id, from_object_kind, %s, %s, %d, %d
				FROM {$links} WHERE snapshot_id = %d
				ON DUPLICATE KEY UPDATE
					last_seen = VALUES(last_seen),
					last_snapshot_id = VALUES(last_snapshot_id),
					to_status = VALUES(to_status),
					anchor = VALUES(anchor),
					is_internal = VALUES(is_internal),
					from_object_id = VALUES(from_object_id),
					from_object_kind = VALUES(from_object_kind),
					marked_done_at = IF(resolved_at IS NULL, marked_done_at, NULL),
					marked_done_by = IF(resolved_at IS NULL, marked_done_by, 0),
					resolved_at = NULL,
					resolved_by = ''",
				$provider,
				$time,
				$time,
				$snapshot_id,
				$snapshot_id,
				$snapshot_id
			)
		);

		$classes = array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT FLOOR(to_status / 100) FROM {$links} WHERE snapshot_id = %d", $snapshot_id ) )
		);
		$fixed = 0;
		if ( ! empty( $classes ) ) {
			$in    = implode( ',', $classes );
			$fixed = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$state} SET resolved_at = %s, resolved_by = 'import'
					WHERE resolved_at IS NULL AND provider = %s AND last_snapshot_id <> %d AND FLOOR(to_status / 100) IN ({$in})",
					$time,
					$provider,
					$snapshot_id
				)
			);
		}

		$new = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$state} WHERE first_snapshot_id = %d", $snapshot_id ) );
		$seen = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$state} WHERE last_snapshot_id = %d", $snapshot_id ) );

		return [ 'new' => $new, 'fixed' => $fixed, 'seen' => $seen ];
	}

	/**
	 * Replay all link snapshots in order (migration / repair).
	 */
	public static function rebuild(): void {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . Schema::link_state_table() );
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM ' . Schema::snapshots_table() . ' WHERE kind = %s ORDER BY id ASC', Repository::KIND_LINKS )
		);
		foreach ( $ids as $id ) {
			self::sync( (int) $id );
		}
	}

	private static function resolve_missing_objects( int $snapshot_id ): void {
		global $wpdb;
		$links = Schema::links_table();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT DISTINCT from_url FROM {$links} WHERE snapshot_id = %d AND from_object_id = 0", $snapshot_id ),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			UrlResolver::add_site_url( (string) $row['from_url'] );
			$object = UrlResolver::resolve( (string) $row['from_url'] );
			if ( $object['id'] > 0 ) {
				$wpdb->update(
					$links,
					[ 'from_object_id' => $object['id'], 'from_object_kind' => $object['kind'] ],
					[ 'snapshot_id' => $snapshot_id, 'from_url' => $row['from_url'], 'from_object_id' => 0 ]
				);
			}
		}
	}

	/**
	 * Last link import id (any provider) — "new" means first seen in it.
	 */
	public static function last_import_id(): int {
		$latest = Repository::latest( Repository::KIND_LINKS );
		return null !== $latest ? (int) $latest['id'] : 0;
	}

	/**
	 * @param array{view?: string, type?: string, code?: string, s?: string, page_url?: string} $f
	 * @return array{0: string, 1: list<mixed>}
	 */
	private static function where( array $f ): array {
		global $wpdb;
		$where  = [ '1=1' ];
		$params = [];

		switch ( (string) ( $f['view'] ?? 'open' ) ) {
			case 'new':
				$where[]  = 'resolved_at IS NULL AND first_snapshot_id = %d';
				$params[] = self::last_import_id();
				break;
			case 'fixed':
				$where[] = 'resolved_at IS NOT NULL';
				break;
			case 'done':
				$where[] = 'resolved_at IS NULL AND marked_done_at IS NOT NULL';
				break;
			case 'todo':
				$where[] = 'resolved_at IS NULL AND marked_done_at IS NULL';
				break;
			case 'all':
				break;
			default:
				$where[] = 'resolved_at IS NULL';
		}

		$type = (string) ( $f['type'] ?? '' );
		if ( 'internal' === $type || 'external' === $type ) {
			$where[]  = 'is_internal = %d';
			$params[] = 'internal' === $type ? 1 : 0;
		}

		$code = (string) ( $f['code'] ?? '' );
		if ( '4xx' === $code ) {
			$where[] = 'to_status BETWEEN 400 AND 499';
		} elseif ( '5xx' === $code ) {
			$where[] = 'to_status >= 500';
		}

		$search = (string) ( $f['s'] ?? '' );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( from_url LIKE %s OR to_url LIKE %s OR anchor LIKE %s )';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$page_url = (string) ( $f['page_url'] ?? '' );
		if ( '' !== $page_url ) {
			$where[]  = 'from_url = %s';
			$params[] = $page_url;
		}

		return [ implode( ' AND ', $where ), $params ];
	}

	/**
	 * @param array<string, string> $f
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public static function query( array $f, string $orderby = 'first_seen', string $order = 'desc', int $paged = 1 ): array {
		global $wpdb;
		$table = Schema::link_state_table();
		[ $where, $params ] = self::where( $f );

		$columns = [
			'first_seen' => 'first_seen',
			'code'       => 'to_status',
			'target'     => 'to_url',
			'page'       => 'from_url',
			'live'       => 'live_status',
			'fixed'      => 'resolved_at',
		];
		$col = $columns[ $orderby ] ?? 'first_seen';
		$dir = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';

		$sql_count = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $sql_count, $params ) : $sql_count );

		$offset = max( 0, ( $paged - 1 ) * self::PER_PAGE );
		$sql    = "SELECT * FROM {$table} WHERE {$where} ORDER BY {$col} {$dir}, to_url ASC LIMIT %d OFFSET %d";
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, [ self::PER_PAGE, $offset ] ) ), ARRAY_A );

		return [ 'rows' => $rows, 'total' => $total ];
	}

	/**
	 * Ids for bulk actions (same filters), capped.
	 *
	 * @param array<string, string> $f
	 * @return list<array<string, mixed>>
	 */
	public static function rows_for_bulk( array $f, string $extra_where, int $limit ): array {
		global $wpdb;
		[ $where, $params ] = self::where( $f );
		$params[] = $limit;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::link_state_table() . " WHERE {$where} AND {$extra_where} ORDER BY id ASC LIMIT %d", $params ),
			ARRAY_A
		);
	}

	/**
	 * @return array<string, int>
	 */
	public static function counts(): array {
		global $wpdb;
		$t   = Schema::link_state_table();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( resolved_at IS NULL ) `open`,
					SUM( resolved_at IS NULL AND first_snapshot_id = %d ) `new`,
					SUM( resolved_at IS NOT NULL ) `fixed`,
					SUM( resolved_at IS NULL AND marked_done_at IS NOT NULL ) `done`,
					SUM( resolved_at IS NULL AND marked_done_at IS NULL ) `todo`,
					COUNT(*) `all_rows`,
					SUM( resolved_at IS NULL AND is_internal = 1 ) `internal`,
					SUM( resolved_at IS NULL AND is_internal = 0 ) `external`,
					SUM( resolved_at IS NULL AND to_status BETWEEN 400 AND 499 ) `c4xx`,
					SUM( resolved_at IS NULL AND to_status >= 500 ) `c5xx`,
					COUNT( DISTINCT CASE WHEN resolved_at IS NULL THEN from_url END ) `pages`,
					COUNT( DISTINCT CASE WHEN resolved_at IS NULL THEN to_url END ) `open_urls`,
					COUNT( DISTINCT CASE WHEN resolved_at IS NULL AND marked_done_at IS NOT NULL THEN to_url END ) `done_urls`
				FROM {$t}",
				self::last_import_id()
			),
			ARRAY_A
		);
		return array_map( 'intval', is_array( $row ) ? $row : [] );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::link_state_table() . ' WHERE id = %d', $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Live check of a broken URL; result applies to every link pointing to it.
	 *
	 * @return array<string, mixed>|null Updated row.
	 */
	public static function check_live( int $id ): ?array {
		global $wpdb;
		$row = self::get( $id );
		if ( null === $row ) {
			return null;
		}
		$t   = Schema::link_state_table();
		$to  = (string) $row['to_url'];
		$res = Checker::status( $to );
		$now = current_time( 'mysql', true );

		$wpdb->update( $t, [ 'live_status' => $res['code'], 'live_error' => substr( $res['error'], 0, 255 ), 'live_at' => $now ], [ 'to_url' => $to ] );
		if ( $res['code'] >= 200 && $res['code'] < 400 ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET resolved_at = %s, resolved_by = 'live' WHERE to_url = %s AND resolved_at IS NULL", $now, $to ) );
		} elseif ( $res['code'] >= 400 ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET resolved_at = NULL, resolved_by = '' WHERE to_url = %s AND resolved_by = 'live'", $to ) );
		}
		return self::get( $id );
	}

	/**
	 * Admin's own "done" mark for a broken URL (all links to it). The next import confirms it
	 * (link gone → Fixed) or shows it as still found.
	 *
	 * @return array<string, mixed>|null Updated row.
	 */
	public static function set_done( int $id, bool $done ): ?array {
		global $wpdb;
		$row = self::get( $id );
		if ( null === $row ) {
			return null;
		}
		$wpdb->update(
			Schema::link_state_table(),
			$done
				? [ 'marked_done_at' => current_time( 'mysql', true ), 'marked_done_by' => get_current_user_id() ]
				: [ 'marked_done_at' => null, 'marked_done_by' => 0 ],
			[ 'to_url' => (string) $row['to_url'] ]
		);
		return self::get( $id );
	}

	/**
	 * @return array<string, mixed>|null Updated row.
	 */
	public static function set_gsc( int $id, string $state ): ?array {
		global $wpdb;
		$row = self::get( $id );
		if ( null === $row ) {
			return null;
		}
		$wpdb->update(
			Schema::link_state_table(),
			[ 'gsc_state' => substr( $state, 0, 255 ), 'gsc_at' => current_time( 'mysql', true ) ],
			[ 'to_url' => (string) $row['to_url'] ]
		);
		return self::get( $id );
	}

	/**
	 * One row per broken URL (same filters as query()).
	 *
	 * @param array<string, string> $f
	 * @return array{rows: list<array<string, mixed>>, total: int, links: array<string, list<array<string, mixed>>>}
	 */
	public static function query_targets( array $f, string $orderby = 'pages', string $order = 'desc', int $paged = 1 ): array {
		global $wpdb;
		$table = Schema::link_state_table();
		[ $where, $params ] = self::where( $f );

		$columns = [
			'pages'      => 'pages',
			'first_seen' => 'first_seen',
			'code'       => 'to_status',
			'target'     => 'to_url',
			'live'       => 'live_status',
		];
		$col = $columns[ $orderby ] ?? 'pages';
		$dir = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';

		$sql_count = "SELECT COUNT(DISTINCT to_url) FROM {$table} WHERE {$where}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $sql_count, $params ) : $sql_count );

		$offset = max( 0, ( $paged - 1 ) * self::PER_PAGE );
		$sql    = "SELECT MIN(id) id, to_url, MAX(to_status) to_status, MAX(is_internal) is_internal,
				COUNT(*) links, COUNT(DISTINCT from_url) pages,
				MIN(first_seen) first_seen, MIN(first_snapshot_id) first_snapshot_id,
				MAX(resolved_at) resolved_at, MAX(resolved_by) resolved_by, SUM(resolved_at IS NULL) open_links,
				MAX(live_status) live_status, MAX(live_error) live_error, MAX(live_at) live_at,
				MAX(gsc_state) gsc_state, MAX(gsc_at) gsc_at,
				MIN(marked_done_at) marked_done_at, MAX(marked_done_by) marked_done_by, SUM(marked_done_at IS NULL) not_done,
				MAX(CASE WHEN marked_done_at IS NOT NULL AND last_seen > marked_done_at THEN last_seen END) seen_after_done,
				GROUP_CONCAT(DISTINCT NULLIF(anchor, '') ORDER BY anchor SEPARATOR ' | ') anchors
			FROM {$table} WHERE {$where}
			GROUP BY to_url
			ORDER BY {$col} {$dir}, to_url ASC
			LIMIT %d OFFSET %d";
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, [ self::PER_PAGE, $offset ] ) ), ARRAY_A );

		$links = [];
		if ( ! empty( $rows ) ) {
			$urls = array_column( $rows, 'to_url' );
			$in   = implode( ',', array_fill( 0, count( $urls ), '%s' ) );
			$list = (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} AND to_url IN ({$in}) ORDER BY from_url ASC", array_merge( $params, $urls ) ),
				ARRAY_A
			);
			foreach ( $list as $link ) {
				$links[ (string) $link['to_url'] ][] = $link;
			}
		}

		return [ 'rows' => $rows, 'total' => $total, 'links' => $links ];
	}
}
