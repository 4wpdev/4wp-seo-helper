<?php
/**
 * Ahrefs: manual Bulk export import (CSV / ZIP) + API v3 settings.
 */

namespace Forwp\SeoHelper\SiteAudit\Providers\Ahrefs;

use Forwp\SeoHelper\SiteAudit\CsvReader;
use Forwp\SeoHelper\SiteAudit\IssueCatalog;
use Forwp\SeoHelper\SiteAudit\LinkState;
use Forwp\SeoHelper\SiteAudit\Providers\ProviderInterface;
use Forwp\SeoHelper\SiteAudit\Repository;
use Forwp\SeoHelper\SiteAudit\Schema;
use Forwp\SeoHelper\SiteAudit\UrlResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Provider implements ProviderInterface {
	public const ID = 'ahrefs';

	/** Header candidates: exact names first, then "contains". Confirmed against a real export later. */
	private const COLS_URL    = [ 'url', 'page url', 'address', 'page' ];
	private const COLS_FROM   = [ 'source url', 'source page', 'referring page url', 'from url', 'source', 'from', 'referring page' ];
	private const COLS_TO     = [ 'target url', 'destination url', 'to url', 'link url', 'target', 'destination', 'to', 'url' ];
	private const COLS_STATUS = [ 'target http status code', 'http status code', 'status code', 'http code', 'status', 'code' ];
	private const COLS_ANCHOR = [ 'anchor', 'anchor text', 'link text' ];
	private const COLS_FOLLOW = [ 'nofollow', 'is nofollow', 'rel', 'follow' ];
	private const COLS_TITLE  = [ 'title', 'page title', 'title tag' ];
	private const COLS_DESC   = [ 'meta description', 'description' ];
	private const COLS_H1     = [ 'h1', 'h1 tag' ];
	private const COLS_CANON  = [ 'canonical url', 'canonical' ];
	private const COLS_INDEX  = [ 'is indexable', 'indexable', 'indexability' ];

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Ahrefs';
	}

	public function modes(): array {
		return [ 'manual', 'api' ];
	}

	public function is_available(): bool {
		return true;
	}

	public function description(): string {
		return __( 'Site Audit → Bulk export: CSV files or the "All issues" ZIP. API v3 needs a key and a verified project.', '4wp-seo-helper' );
	}

	/**
	 * @return array{ok: bool, snapshot_id?: int, rows?: int, message: string, columns?: array<string, string>, headers?: list<string>}
	 */
	public function import_file( string $path, string $name, string $kind ): array {
		if ( Repository::KIND_ISSUES === $kind && str_ends_with( strtolower( $name ), '.zip' ) ) {
			return $this->import_issues_zip( $path, $name );
		}

		$csv = new CsvReader( $path );
		if ( ! $csv->is_ok() ) {
			return [ 'ok' => false, 'message' => __( 'Could not read the CSV file.', '4wp-seo-helper' ) ];
		}

		if ( Repository::KIND_LINKS === $kind ) {
			return $this->import_links( $csv, $name );
		}
		if ( Repository::KIND_URLS === $kind ) {
			return $this->import_urls( $csv, $name );
		}
		if ( Repository::KIND_ISSUES === $kind ) {
			$snapshot = Repository::create_snapshot( self::ID, 'manual', Repository::KIND_ISSUES, $name );
			$rows     = $this->import_issue_csv( $csv, $snapshot, pathinfo( $name, PATHINFO_FILENAME ) );
			Repository::finish_snapshot( $snapshot, $rows, [ 'url' => $csv->find_column( self::COLS_URL ) ] );
			return $this->result( $snapshot, $rows, [], $csv->headers() );
		}

		return [ 'ok' => false, 'message' => __( 'Unknown import type.', '4wp-seo-helper' ) ];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function import_links( CsvReader $csv, string $name ): array {
		$map         = [];
		$map['from'] = $csv->find_column( self::COLS_FROM );
		$map['to']   = $csv->find_column( self::COLS_TO, [ $map['from'] ] );
		$taken       = [ $map['from'], $map['to'] ];
		foreach ( [ 'status' => self::COLS_STATUS, 'anchor' => self::COLS_ANCHOR, 'nofollow' => self::COLS_FOLLOW ] as $key => $candidates ) {
			$map[ $key ] = $csv->find_column( $candidates, $taken );
			$taken[]     = $map[ $key ];
		}

		if ( '' === $map['from'] || '' === $map['to'] ) {
			return [
				'ok'      => false,
				'message' => __( 'Source / target URL columns not found.', '4wp-seo-helper' ),
				'headers' => $csv->headers(),
			];
		}

		$snapshot = Repository::create_snapshot( self::ID, 'manual', Repository::KIND_LINKS, $name );
		$count    = 0;
		foreach ( $csv->rows() as $row ) {
			$from = trim( $row[ $map['from'] ] );
			$to   = trim( $row[ $map['to'] ] );
			if ( '' === $from || '' === $to ) {
				continue;
			}
			UrlResolver::add_site_url( $from );
			$object = UrlResolver::resolve( $from );
			Repository::add_row(
				Schema::links_table(),
				[
					'snapshot_id'      => $snapshot,
					'from_url'         => substr( $from, 0, 2048 ),
					'to_url'           => substr( $to, 0, 2048 ),
					'pair_hash'        => md5( $from . '|' . $to ),
					'to_status'        => '' !== $map['status'] ? (int) $row[ $map['status'] ] : 0,
					'anchor'           => '' !== $map['anchor'] ? $row[ $map['anchor'] ] : '',
					'nofollow'         => '' !== $map['nofollow'] ? (int) self::truthy( $row[ $map['nofollow'] ], 'nofollow' ) : 0,
					'is_internal'      => (int) UrlResolver::is_internal( $to ),
					'from_object_id'   => $object['id'],
					'from_object_kind' => $object['kind'],
				]
			);
			++$count;
		}

		Repository::finish_snapshot( $snapshot, $count, $map );
		$sync   = LinkState::sync( $snapshot );
		$result = $this->result( $snapshot, $count, $map, $csv->headers() );
		/* translators: 1: rows, 2: new, 3: fixed */
		$result['message'] = sprintf( __( 'Imported %1$d links: %2$d new, %3$d fixed since last import.', '4wp-seo-helper' ), $count, $sync['new'], $sync['fixed'] );
		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function import_urls( CsvReader $csv, string $name ): array {
		$map        = [];
		$map['url'] = $csv->find_column( self::COLS_URL );
		$taken      = [ $map['url'] ];
		$fields     = [
			'status'      => self::COLS_STATUS,
			'title'       => self::COLS_TITLE,
			'description' => self::COLS_DESC,
			'h1'          => self::COLS_H1,
			'canonical'   => self::COLS_CANON,
			'indexable'   => self::COLS_INDEX,
		];
		foreach ( $fields as $key => $candidates ) {
			$map[ $key ] = $csv->find_column( $candidates, $taken );
			$taken[]     = $map[ $key ];
		}

		if ( '' === $map['url'] ) {
			return [ 'ok' => false, 'message' => __( 'URL column not found.', '4wp-seo-helper' ), 'headers' => $csv->headers() ];
		}

		$snapshot = Repository::create_snapshot( self::ID, 'manual', Repository::KIND_URLS, $name );
		$count    = 0;
		foreach ( $csv->rows() as $row ) {
			$url = trim( $row[ $map['url'] ] );
			if ( '' === $url ) {
				continue;
			}
			UrlResolver::add_site_url( $url );
			$object = UrlResolver::resolve( $url );
			$get    = static fn( string $key ): string => '' !== $map[ $key ] ? trim( $row[ $map[ $key ] ] ) : '';
			Repository::add_row(
				Schema::urls_table(),
				[
					'snapshot_id' => $snapshot,
					'url'         => substr( $url, 0, 2048 ),
					'url_hash'    => md5( $url ),
					'http_status' => (int) $get( 'status' ),
					'indexable'   => '' === $map['indexable'] ? -1 : (int) self::truthy( $get( 'indexable' ), 'indexable' ),
					'canonical'   => substr( $get( 'canonical' ), 0, 2048 ),
					'title'       => $get( 'title' ),
					'description' => $get( 'description' ),
					'h1'          => $get( 'h1' ),
					'object_id'   => $object['id'],
					'object_kind' => $object['kind'],
				]
			);
			++$count;
		}

		Repository::finish_snapshot( $snapshot, $count, $map );
		return $this->result( $snapshot, $count, $map, $csv->headers() );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function import_issues_zip( string $path, string $name ): array {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return [ 'ok' => false, 'message' => __( 'PHP ZipArchive is not available.', '4wp-seo-helper' ) ];
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return [ 'ok' => false, 'message' => __( 'Could not open the ZIP file.', '4wp-seo-helper' ) ];
		}

		$snapshot = Repository::create_snapshot( self::ID, 'manual', Repository::KIND_ISSUES, $name );
		$count    = 0;
		$files    = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = (string) $zip->getNameIndex( $i );
			if ( ! str_ends_with( strtolower( $entry ), '.csv' ) || str_starts_with( basename( $entry ), '.' ) ) {
				continue;
			}
			$tmp = wp_tempnam( 'forwp-audit-issue' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $tmp, (string) $zip->getFromIndex( $i ) );
			$csv = new CsvReader( $tmp );
			if ( $csv->is_ok() ) {
				$count += $this->import_issue_csv( $csv, $snapshot, pathinfo( $entry, PATHINFO_FILENAME ) );
				++$files;
			}
			unset( $csv );
			wp_delete_file( $tmp );
		}
		$zip->close();

		Repository::finish_snapshot( $snapshot, $count, [ 'files' => (string) $files ] );
		return $this->result( $snapshot, $count, [ 'files' => (string) $files ], [] );
	}

	private function import_issue_csv( CsvReader $csv, int $snapshot, string $issue_name ): int {
		$url_col = $csv->find_column( self::COLS_URL );
		if ( '' === $url_col ) {
			return 0;
		}
		$mapped   = IssueCatalog::map( $issue_name );
		$severity = IssueCatalog::severity( $issue_name );
		$count    = 0;
		foreach ( $csv->rows() as $row ) {
			$url = trim( $row[ $url_col ] );
			if ( '' === $url ) {
				continue;
			}
			UrlResolver::add_site_url( $url );
			$object = UrlResolver::resolve( $url );
			Repository::add_row(
				Schema::issues_table(),
				[
					'snapshot_id' => $snapshot,
					'url'         => substr( $url, 0, 2048 ),
					'url_hash'    => md5( $url ),
					'issue_code'  => $mapped['code'],
					'severity'    => $severity,
					'raw_code'    => substr( $issue_name, 0, 255 ),
					'object_id'   => $object['id'],
					'object_kind' => $object['kind'],
				]
			);
			++$count;
		}
		return $count;
	}

	private static function truthy( string $value, string $word ): bool {
		$value = strtolower( trim( $value ) );
		return in_array( $value, [ '1', 'true', 'yes', $word ], true );
	}

	/**
	 * @param array<string, string> $map
	 * @param list<string>          $headers
	 * @return array<string, mixed>
	 */
	private function result( int $snapshot, int $rows, array $map, array $headers ): array {
		return [
			'ok'          => true,
			'snapshot_id' => $snapshot,
			'rows'        => $rows,
			/* translators: %d: imported rows */
			'message'     => sprintf( __( 'Imported %d rows.', '4wp-seo-helper' ), $rows ),
			'columns'     => $map,
			'headers'     => $headers,
		];
	}
}
