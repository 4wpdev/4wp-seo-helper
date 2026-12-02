<?php
/**
 * Positions query storage.
 */

namespace Forwp\SeoHelper\Positions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Repository {
	/**
	 * @return int|\WP_Error
	 */
	public static function add_query( string $query, string $gl, string $hl, string $tbs = '' ) {
		$query = self::normalize_query( $query );
		$gl    = SerperLocales::normalize_gl( $gl );
		$hl    = SerperLocales::normalize_hl( $hl );
		$tbs   = self::normalize_tbs( $tbs );

		if ( '' === $query ) {
			return new \WP_Error( 'forwp_positions_query', __( 'Enter a search query.', '4wp-seo-helper' ) );
		}

		$existing = self::find( $query, $gl, $hl );
		if ( $existing ) {
			return new \WP_Error( 'forwp_positions_exists', __( 'That query is already tracked for this country and language.', '4wp-seo-helper' ) );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			Schema::queries_table(),
			[
				'query_text' => $query,
				'gl'         => $gl,
				'hl'         => $hl,
				'tbs'        => $tbs,
				'created_at' => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $ok ) {
			return new \WP_Error( 'forwp_positions_db', __( 'Could not save the query.', '4wp-seo-helper' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;

		$table = Schema::queries_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find( string $query, string $gl, string $hl ): ?array {
		global $wpdb;

		$table = Schema::queries_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE query_text = %s AND gl = %s AND hl = %s",
				self::normalize_query( $query ),
				SerperLocales::normalize_gl( $gl ),
				SerperLocales::normalize_hl( $hl )
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function list_queries(): array {
		global $wpdb;

		$queries = Schema::queries_table();
		$checks  = Schema::checks_table();

		$sql = "SELECT q.*, c.checked_at AS check_date, c.site_position, c.organic_count, c.error AS check_error, c.target_property, c.target_host, c.payload AS check_payload
			FROM {$queries} q
			LEFT JOIN {$checks} c ON c.id = q.last_check_id
			ORDER BY q.created_at DESC, q.id DESC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Light list of tracked queries with the last site position (no payloads).
	 *
	 * @return list<array{id: int, query_text: string, gl: string, hl: string, site_position: ?int, checked_at: string}>
	 */
	public static function list_tracked(): array {
		global $wpdb;

		$queries = Schema::queries_table();
		$checks  = Schema::checks_table();

		$sql = "SELECT q.id, q.query_text, q.gl, q.hl, c.site_position, c.checked_at
			FROM {$queries} q
			LEFT JOIN {$checks} c ON c.id = q.last_check_id
			ORDER BY q.gl ASC, q.hl ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return [];
		}

		$out = [];
		foreach ( $rows as $row ) {
			$out[] = [
				'id'            => (int) $row['id'],
				'query_text'    => (string) $row['query_text'],
				'gl'            => (string) $row['gl'],
				'hl'            => (string) $row['hl'],
				'site_position' => null !== $row['site_position'] ? (int) $row['site_position'] : null,
				'checked_at'    => (string) ( $row['checked_at'] ?? '' ),
			];
		}

		return $out;
	}

	/**
	 * One stored check with its query text (for the SERP popover).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get_check( int $check_id ): ?array {
		global $wpdb;

		$queries = Schema::queries_table();
		$checks  = Schema::checks_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT c.id, c.checked_at, c.payload, q.query_text FROM {$checks} c INNER JOIN {$queries} q ON q.id = c.query_id WHERE c.id = %d", $check_id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Daily slices per query, newest first: the last successful check of each day.
	 * A day with only failed checks is a slice too, with `error` set (the check ran, nothing was measured).
	 *
	 * @param int $query_id 0 = all queries.
	 * @param int $limit    Max slices per query (0 = all).
	 * @param bool $with_payload Include the SERP payload (heavy; use for one query).
	 * @return array<int, list<array{check_id: int, date: string, checked_at: string, position: ?int, depth: int, error: string, payload?: string}>>
	 */
	public static function daily_slices( int $query_id = 0, int $limit = 0, bool $with_payload = false ): array {
		global $wpdb;

		$checks = Schema::checks_table();
		$cols   = 'id, query_id, checked_at, site_position, organic_count, error' . ( $with_payload ? ', payload' : '' );
		$where  = '1 = 1';
		if ( $query_id > 0 ) {
			$where .= $wpdb->prepare( ' AND query_id = %d', $query_id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT {$cols} FROM {$checks} WHERE {$where} ORDER BY checked_at DESC, id DESC", ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return [];
		}

		$by = []; // query_id => date => slice (insertion order = newest date first).
		foreach ( $rows as $row ) {
			$qid   = (int) $row['query_id'];
			$date  = substr( (string) $row['checked_at'], 0, 10 );
			$error = (string) $row['error'];
			$have  = $by[ $qid ][ $date ] ?? null;
			if ( $have && ( '' === $have['error'] || '' !== $error ) ) {
				continue; // Keep the newest check of the day; a success beats a failure.
			}
			if ( ! $have && $limit > 0 && count( $by[ $qid ] ?? [] ) >= $limit ) {
				continue;
			}

			$position = (int) $row['site_position'];
			$slice    = [
				'check_id'   => (int) $row['id'],
				'date'       => $date,
				'checked_at' => (string) $row['checked_at'],
				'position'   => $position > 0 ? $position : null,
				'depth'      => (int) $row['organic_count'],
				'error'      => $error,
			];
			if ( $with_payload ) {
				$slice['payload'] = (string) ( $row['payload'] ?? '' );
			}
			$by[ $qid ][ $date ] = $slice;
		}

		$out = [];
		foreach ( $by as $qid => $days ) {
			$out[ $qid ] = array_values( $days );
		}

		return $out;
	}

	/**
	 * Dated check snapshots for all queries (oldest first).
	 *
	 * @return list<array{query_text: string, checked_at: string, payload: string}>
	 */
	public static function list_check_snapshots(): array {
		global $wpdb;

		$queries = Schema::queries_table();
		$checks  = Schema::checks_table();

		$sql = "SELECT q.query_text, c.checked_at, c.payload
			FROM {$checks} c
			INNER JOIN {$queries} q ON q.id = c.query_id
			WHERE c.payload IS NOT NULL AND c.payload <> ''
			ORDER BY c.checked_at ASC, c.id ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * @param array<string, mixed> $check
	 */
	public static function save_check( int $query_id, array $check ): int {
		global $wpdb;

		$now = (string) ( $check['checked_at'] ?? current_time( 'mysql' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			Schema::checks_table(),
			[
				'query_id'      => $query_id,
				'provider'      => (string) ( $check['provider'] ?? Settings::PROVIDER_SERPER ),
				'gl'            => (string) ( $check['gl'] ?? '' ),
				'hl'            => (string) ( $check['hl'] ?? '' ),
				'checked_at'      => $now,
				'target_property' => (string) ( $check['target_property'] ?? '' ),
				'target_host'     => (string) ( $check['target_host'] ?? '' ),
				'organic_count'   => (int) ( $check['organic_count'] ?? 0 ),
				'site_position'   => (int) ( $check['site_position'] ?? 0 ),
				'http_code'       => (int) ( $check['http_code'] ?? 0 ),
				'error'           => (string) ( $check['error'] ?? '' ),
				'payload'         => (string) ( $check['payload'] ?? '' ),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ]
		);

		$check_id = (int) $wpdb->insert_id;

		if ( $check_id > 0 ) {
			Ideas::ingest( $query_id, $check );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::queries_table(),
			[
				'last_checked_at' => $now,
				'last_check_id'   => $check_id,
			],
			[ 'id' => $query_id ],
			[ '%s', '%d' ],
			[ '%d' ]
		);

		return $check_id;
	}

	public static function delete_query( int $query_id ): bool {
		$query_id = absint( $query_id );
		if ( $query_id < 1 ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Schema::checks_table(), [ 'query_id' => $query_id ], [ '%d' ] );
		Ideas::detach_query( $query_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( Schema::queries_table(), [ 'id' => $query_id ], [ '%d' ] );

		return false !== $deleted && $deleted > 0;
	}

	public static function normalize_query( string $query ): string {
		$query = trim( preg_replace( '/\s+/u', ' ', $query ) ?? '' );

		return function_exists( 'mb_substr' ) ? mb_substr( $query, 0, 512 ) : substr( $query, 0, 512 );
	}

	public static function normalize_tbs( string $tbs ): string {
		return Client::normalize_tbs( $tbs );
	}
}
