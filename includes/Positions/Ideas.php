<?php
/**
 * People also ask + related searches collected from SERP checks.
 */

namespace Forwp\SeoHelper\Positions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Ideas {
	public const KIND_PAA     = 'paa';
	public const KIND_RELATED = 'related';

	/**
	 * @param array<string, mixed> $check
	 */
	public static function ingest( int $query_id, array $check ): void {
		$query_id = absint( $query_id );
		if ( $query_id < 1 ) {
			return;
		}

		$paa     = isset( $check['people_also_ask'] ) && is_array( $check['people_also_ask'] ) ? $check['people_also_ask'] : [];
		$related = isset( $check['related_searches'] ) && is_array( $check['related_searches'] ) ? $check['related_searches'] : [];

		if ( [] === $paa && [] === $related ) {
			$from_payload = Client::ideas_from_payload( (string) ( $check['payload'] ?? '' ) );
			$paa          = $from_payload['people_also_ask'];
			$related      = $from_payload['related_searches'];
		}

		$done = [];
		foreach ( $paa as $row ) {
			$phrase = Repository::normalize_query( is_array( $row ) ? (string) ( $row['question'] ?? '' ) : (string) $row );
			if ( '' !== $phrase && ! isset( $done[ 'p' . $phrase ] ) ) {
				$done[ 'p' . $phrase ] = true;
				self::upsert( self::KIND_PAA, $phrase, $query_id );
			}
		}

		foreach ( $related as $row ) {
			$phrase = Repository::normalize_query( is_array( $row ) ? (string) ( $row['query'] ?? '' ) : (string) $row );
			if ( '' !== $phrase && ! isset( $done[ 'r' . $phrase ] ) ) {
				$done[ 'r' . $phrase ] = true;
				self::upsert( self::KIND_RELATED, $phrase, $query_id );
			}
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function list_kind( string $kind ): array {
		if ( ! Schema::ideas_table_exists() ) {
			Schema::install();
		}

		$kind = self::KIND_PAA === $kind ? self::KIND_PAA : self::KIND_RELATED;
		global $wpdb;
		$table = Schema::ideas_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE kind = %s ORDER BY last_seen_at DESC, id DESC",
				$kind
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return [];
		}

		foreach ( $rows as &$row ) {
			$row['source_ids'] = self::decode_ids( (string) ( $row['source_query_ids'] ?? '' ) );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * All ideas (both kinds), newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function list_all(): array {
		if ( ! Schema::ideas_table_exists() ) {
			Schema::install();
		}

		global $wpdb;
		$table = Schema::ideas_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY last_seen_at DESC, seen_count DESC, id DESC", ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return [];
		}

		foreach ( $rows as &$row ) {
			$row['source_ids'] = self::decode_ids( (string) ( $row['source_query_ids'] ?? '' ) );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$table = Schema::ideas_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['source_ids'] = self::decode_ids( (string) ( $row['source_query_ids'] ?? '' ) );

		return $row;
	}

	/**
	 * 1.5.0 backfill: seen_count = number of successful checks whose SERP had the phrase.
	 */
	public static function recount(): void {
		global $wpdb;
		$checks = Schema::checks_table();
		$table  = Schema::ideas_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( "SELECT id FROM {$checks} WHERE error = '' AND payload IS NOT NULL AND payload <> ''" );
		$tally = [];
		foreach ( (array) $ids as $check_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$payload = (string) $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$checks} WHERE id = %d", (int) $check_id ) );
			$ideas   = Client::ideas_from_payload( $payload );
			$seen    = [];
			foreach ( (array) $ideas['people_also_ask'] as $row ) {
				$seen[ self::KIND_PAA . "\n" . Repository::normalize_query( is_array( $row ) ? (string) ( $row['question'] ?? '' ) : (string) $row ) ] = true;
			}
			foreach ( (array) $ideas['related_searches'] as $row ) {
				$seen[ self::KIND_RELATED . "\n" . Repository::normalize_query( is_array( $row ) ? (string) ( $row['query'] ?? '' ) : (string) $row ) ] = true;
			}
			foreach ( array_keys( $seen ) as $key ) {
				$tally[ $key ] = ( $tally[ $key ] ?? 0 ) + 1;
			}
		}

		foreach ( $tally as $key => $count ) {
			list( $kind, $phrase ) = explode( "\n", $key, 2 );
			if ( '' === $phrase ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, [ 'seen_count' => max( 1, (int) $count ) ], [ 'kind' => $kind, 'phrase' => $phrase ], [ '%d' ], [ '%s', '%s' ] );
		}
	}

	public static function set_hidden( int $id, bool $hidden ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->update( Schema::ideas_table(), [ 'hidden' => $hidden ? 1 : 0 ], [ 'id' => $id ], [ '%d' ], [ '%d' ] );
	}

	/**
	 * @return array<int, list<string>>
	 */
	public static function phrases_by_query( string $kind ): array {
		$out = [];
		foreach ( self::list_kind( $kind ) as $row ) {
			$phrase = (string) ( $row['phrase'] ?? '' );
			if ( '' === $phrase ) {
				continue;
			}
			$ids = isset( $row['source_ids'] ) && is_array( $row['source_ids'] ) ? $row['source_ids'] : [];
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( $id < 1 ) {
					continue;
				}
				if ( ! isset( $out[ $id ] ) ) {
					$out[ $id ] = [];
				}
				$out[ $id ][] = $phrase;
			}
		}

		return $out;
	}

	public static function detach_query( int $query_id ): void {
		$query_id = absint( $query_id );
		if ( $query_id < 1 ) {
			return;
		}

		global $wpdb;
		$table = Schema::ideas_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT id, source_query_ids FROM {$table}", ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$ids = self::decode_ids( (string) ( $row['source_query_ids'] ?? '' ) );
			if ( ! in_array( $query_id, $ids, true ) ) {
				continue;
			}
			$ids = array_values(
				array_filter(
					$ids,
					static function ( $id ) use ( $query_id ) {
						return (int) $id !== $query_id;
					}
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				[ 'source_query_ids' => wp_json_encode( $ids ) ],
				[ 'id' => (int) $row['id'] ],
				[ '%s' ],
				[ '%d' ]
			);
		}
	}

	private static function upsert( string $kind, string $phrase, int $query_id ): void {
		$phrase = Repository::normalize_query( $phrase );
		if ( '' === $phrase ) {
			return;
		}

		global $wpdb;
		$table = Schema::ideas_table();
		$now   = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, source_query_ids, seen_count FROM {$table} WHERE kind = %s AND phrase = %s LIMIT 1",
				$kind,
				$phrase
			),
			ARRAY_A
		);

		if ( is_array( $existing ) ) {
			$ids = self::decode_ids( (string) ( $existing['source_query_ids'] ?? '' ) );
			if ( ! in_array( $query_id, $ids, true ) ) {
				$ids[] = $query_id;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				[
					'source_query_ids' => wp_json_encode( array_values( $ids ) ),
					'last_seen_at'     => $now,
					'seen_count'       => (int) $existing['seen_count'] + 1,
				],
				[ 'id' => (int) $existing['id'] ],
				[ '%s', '%s', '%d' ],
				[ '%d' ]
			);
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			[
				'kind'             => $kind,
				'phrase'           => $phrase,
				'source_query_ids' => wp_json_encode( [ $query_id ] ),
				'last_seen_at'     => $now,
				'created_at'       => $now,
			],
			[ '%s', '%s', '%s', '%s', '%s' ]
		);
	}

	/**
	 * @return list<int>
	 */
	private static function decode_ids( string $json ): array {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		$ids = [];
		foreach ( $decoded as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
