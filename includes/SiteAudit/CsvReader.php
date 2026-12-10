<?php
/**
 * Streams vendor CSV exports: detects encoding (UTF-8 / UTF-16 BOM) and delimiter.
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CsvReader {
	/** @var resource|null */
	private $handle = null;

	private string $delimiter = ',';

	/** @var list<string> */
	private array $headers = [];

	private string $tmp = '';

	public function __construct( string $path ) {
		$path = $this->ensure_utf8( $path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return;
		}
		$this->handle = $handle;

		$first = (string) fgets( $handle );
		$first = preg_replace( '/^\xEF\xBB\xBF/', '', $first );

		$counts = [
			"\t" => substr_count( $first, "\t" ),
			','  => substr_count( $first, ',' ),
			';'  => substr_count( $first, ';' ),
		];
		arsort( $counts );
		$this->delimiter = (string) array_key_first( $counts );

		$this->headers = array_map(
			static fn( $h ) => trim( (string) $h, " \t\n\r\0\x0B\"" ),
			str_getcsv( $first, $this->delimiter, '"', '\\' )
		);
	}

	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $this->handle );
		}
		if ( '' !== $this->tmp && file_exists( $this->tmp ) ) {
			wp_delete_file( $this->tmp );
		}
	}

	public function is_ok(): bool {
		return is_resource( $this->handle ) && count( $this->headers ) > 0;
	}

	/**
	 * @return list<string>
	 */
	public function headers(): array {
		return $this->headers;
	}

	/**
	 * @return \Generator<int, array<string, string>>
	 */
	public function rows(): \Generator {
		if ( ! is_resource( $this->handle ) ) {
			return;
		}
		$count = count( $this->headers );
		while ( false !== ( $row = fgetcsv( $this->handle, 0, $this->delimiter, '"', '\\' ) ) ) {
			if ( [ null ] === $row ) {
				continue;
			}
			$row = array_slice( array_pad( $row, $count, '' ), 0, $count );
			yield array_combine( $this->headers, array_map( 'strval', $row ) );
		}
	}

	/**
	 * Find a header by candidate keywords (case-insensitive, first match wins).
	 *
	 * @param list<string> $candidates Exact names first, then "contains" match.
	 * @param list<string> $exclude    Headers already taken.
	 */
	public function find_column( array $candidates, array $exclude = [] ): string {
		$lower = [];
		foreach ( $this->headers as $header ) {
			if ( ! in_array( $header, $exclude, true ) ) {
				$lower[ $header ] = strtolower( $header );
			}
		}
		foreach ( $candidates as $candidate ) {
			$found = array_search( strtolower( $candidate ), $lower, true );
			if ( false !== $found ) {
				return (string) $found;
			}
		}
		foreach ( $candidates as $candidate ) {
			foreach ( $lower as $header => $name ) {
				if ( str_contains( $name, strtolower( $candidate ) ) ) {
					return (string) $header;
				}
			}
		}
		return '';
	}

	private function ensure_utf8( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = (string) file_get_contents( $path, false, null, 0, 4 );
		$from = '';
		if ( str_starts_with( $head, "\xFF\xFE" ) ) {
			$from = 'UTF-16LE';
		} elseif ( str_starts_with( $head, "\xFE\xFF" ) ) {
			$from = 'UTF-16BE';
		}
		if ( '' === $from ) {
			return $path;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = substr( (string) file_get_contents( $path ), 2 );
		$this->tmp = wp_tempnam( 'forwp-audit-csv' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->tmp, mb_convert_encoding( $raw, 'UTF-8', $from ) );
		return $this->tmp;
	}
}
