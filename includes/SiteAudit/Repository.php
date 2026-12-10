<?php
/**
 * Site Audit storage access.
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

final class Repository {
	public const KIND_LINKS  = 'links';
	public const KIND_URLS   = 'urls';
	public const KIND_ISSUES = 'issues';

	private const BATCH = 300;

	/** @var array<string, list<array<string, mixed>>> */
	private static array $buffer = [];

	public static function create_snapshot( string $provider, string $mode, string $kind, string $source_name ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::snapshots_table(),
			[
				'provider'    => $provider,
				'mode'        => $mode,
				'kind'        => $kind,
				'source_name' => substr( $source_name, 0, 255 ),
				'created_at'  => current_time( 'mysql', true ),
			]
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array<string, string> $columns_map
	 */
	public static function finish_snapshot( int $id, int $rows, array $columns_map ): void {
		global $wpdb;
		self::flush_all();
		$wpdb->update(
			Schema::snapshots_table(),
			[
				'row_count'   => $rows,
				'columns_map' => wp_json_encode( $columns_map ),
			],
			[ 'id' => $id ]
		);
	}

	public static function delete_snapshot( int $id ): void {
		global $wpdb;
		foreach ( [ Schema::urls_table(), Schema::issues_table(), Schema::links_table() ] as $table ) {
			$wpdb->delete( $table, [ 'snapshot_id' => $id ] );
		}
		$wpdb->delete( Schema::snapshots_table(), [ 'id' => $id ] );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function add_row( string $table, array $row ): void {
		self::$buffer[ $table ][] = $row;
		if ( count( self::$buffer[ $table ] ) >= self::BATCH ) {
			self::flush( $table );
		}
	}

	private static function flush_all(): void {
		foreach ( array_keys( self::$buffer ) as $table ) {
			self::flush( $table );
		}
	}

	private static function flush( string $table ): void {
		global $wpdb;
		$rows = self::$buffer[ $table ] ?? [];
		self::$buffer[ $table ] = [];
		if ( empty( $rows ) ) {
			return;
		}
		$columns      = array_keys( $rows[0] );
		$placeholders = [];
		$values       = [];
		foreach ( $rows as $row ) {
			$cells = [];
			foreach ( $columns as $column ) {
				$value    = $row[ $column ];
				$cells[]  = is_int( $value ) ? '%d' : '%s';
				$values[] = $value;
			}
			$placeholders[] = '(' . implode( ',', $cells ) . ')';
		}
		$sql = "INSERT INTO {$table} (" . implode( ',', $columns ) . ') VALUES ' . implode( ',', $placeholders );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$wpdb->query( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function snapshots( int $limit = 30 ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::snapshots_table() . ' ORDER BY id DESC LIMIT %d', $limit ),
			ARRAY_A
		);
	}

	/**
	 * Latest snapshot of a kind (any provider unless given).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function latest( string $kind, string $provider = '', int $before_id = 0 ): ?array {
		global $wpdb;
		$where  = 'kind = %s';
		$params = [ $kind ];
		if ( '' !== $provider ) {
			$where   .= ' AND provider = %s';
			$params[] = $provider;
		}
		if ( $before_id > 0 ) {
			$where   .= ' AND id < %d';
			$params[] = $before_id;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::snapshots_table() . " WHERE {$where} ORDER BY id DESC LIMIT 1", $params ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function snapshot( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::snapshots_table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array{internal?: string, status?: string, search?: string} $filters
	 * @return list<array<string, mixed>>
	 */
	public static function links( int $snapshot_id, array $filters = [] ): array {
		global $wpdb;
		$where  = 'snapshot_id = %d';
		$params = [ $snapshot_id ];

		$internal = (string) ( $filters['internal'] ?? '' );
		if ( 'internal' === $internal || 'external' === $internal ) {
			$where   .= ' AND is_internal = %d';
			$params[] = 'internal' === $internal ? 1 : 0;
		}
		$status = (string) ( $filters['status'] ?? '' );
		if ( '4xx' === $status ) {
			$where .= ' AND to_status BETWEEN 400 AND 499';
		} elseif ( '5xx' === $status ) {
			$where .= ' AND to_status >= 500';
		}
		$search = (string) ( $filters['search'] ?? '' );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where   .= ' AND ( from_url LIKE %s OR to_url LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::links_table() . " WHERE {$where} ORDER BY from_object_id = 0, from_url, to_url LIMIT 5000",
				$params
			),
			ARRAY_A
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function link( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::links_table() . ' WHERE id = %d', $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function update_link( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( Schema::links_table(), $data, [ 'id' => $id ] );
	}

	/**
	 * @return array{total: int, posts: int, internal: int, external: int}
	 */
	public static function link_stats( int $snapshot_id ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) total, COUNT(DISTINCT NULLIF(from_object_id, 0)) posts, SUM(is_internal) internal FROM ' . Schema::links_table() . ' WHERE snapshot_id = %d',
				$snapshot_id
			),
			ARRAY_A
		);
		$total = (int) ( $row['total'] ?? 0 );
		$int   = (int) ( $row['internal'] ?? 0 );
		return [
			'total'    => $total,
			'posts'    => (int) ( $row['posts'] ?? 0 ),
			'internal' => $int,
			'external' => $total - $int,
		];
	}

	/**
	 * Pairs present in $a but not in $b.
	 */
	public static function link_pairs_diff( int $a, int $b ): int {
		global $wpdb;
		$t = Schema::links_table();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$t} x WHERE x.snapshot_id = %d AND NOT EXISTS ( SELECT 1 FROM {$t} y WHERE y.snapshot_id = %d AND y.pair_hash = x.pair_hash )",
				$a,
				$b
			)
		);
	}

	/**
	 * Meta problems from the latest URL snapshot.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function meta_problems( int $snapshot_id, string $problem = '' ): array {
		global $wpdb;
		$conditions = [
			'title_missing'       => "( title IS NULL OR title = '' )",
			'title_long'          => 'CHAR_LENGTH(title) > ' . (int) IssueCatalog::TITLE_MAX,
			'description_missing' => "( description IS NULL OR description = '' )",
			'description_long'    => 'CHAR_LENGTH(description) > ' . (int) IssueCatalog::DESCRIPTION_MAX,
			'h1_missing'          => "( h1 IS NULL OR h1 = '' )",
		];
		$where = isset( $conditions[ $problem ] ) ? $conditions[ $problem ] : '( ' . implode( ' OR ', $conditions ) . ' )';

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::urls_table() . " WHERE snapshot_id = %d AND http_status BETWEEN 200 AND 299 AND {$where} ORDER BY object_id = 0, url LIMIT 5000",
				$snapshot_id
			),
			ARRAY_A
		);
	}

	/**
	 * @return array<string, int>
	 */
	public static function meta_counts( int $snapshot_id ): array {
		global $wpdb;
		$t   = Schema::urls_table();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( title IS NULL OR title = '' ) title_missing,
					SUM( CHAR_LENGTH(title) > %d ) title_long,
					SUM( description IS NULL OR description = '' ) description_missing,
					SUM( CHAR_LENGTH(description) > %d ) description_long,
					SUM( h1 IS NULL OR h1 = '' ) h1_missing,
					COUNT(*) total
				FROM {$t} WHERE snapshot_id = %d AND http_status BETWEEN 200 AND 299",
				IssueCatalog::TITLE_MAX,
				IssueCatalog::DESCRIPTION_MAX,
				$snapshot_id
			),
			ARRAY_A
		);
		return array_map( 'intval', is_array( $row ) ? $row : [] );
	}

	/**
	 * @return array<string, int> status class => count
	 */
	public static function http_distribution( int $snapshot_id ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT FLOOR(http_status / 100) cls, COUNT(*) n FROM ' . Schema::urls_table() . ' WHERE snapshot_id = %d GROUP BY cls',
				$snapshot_id
			),
			ARRAY_A
		);
		$out = [];
		foreach ( $rows as $row ) {
			$cls         = (int) $row['cls'];
			$out[ $cls > 0 ? $cls . 'xx' : 'none' ] = (int) $row['n'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * @return list<array{issue_code: string, raw_code: string, severity: string, n: int}>
	 */
	public static function issue_summary( int $snapshot_id ): array {
		global $wpdb;
		return array_map(
			static function ( $row ) {
				$row['n'] = (int) $row['n'];
				return $row;
			},
			(array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT issue_code, raw_code, severity, COUNT(*) n FROM ' . Schema::issues_table() . ' WHERE snapshot_id = %d GROUP BY issue_code, raw_code, severity ORDER BY n DESC',
					$snapshot_id
				),
				ARRAY_A
			)
		);
	}
}
