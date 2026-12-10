<?php
/**
 * WP-CLI: wp forwp-seo audit <command>
 */

namespace Forwp\SeoHelper\SiteAudit;

use Forwp\SeoHelper\SiteAudit\Providers\Ahrefs\Provider as AhrefsProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cli {
	/**
	 * Import an Ahrefs export (large files).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : CSV or ZIP path.
	 *
	 * --kind=<kind>
	 * : links | urls | issues
	 *
	 * ## EXAMPLES
	 *
	 *     wp forwp-seo audit import ~/links-4xx.csv --kind=links
	 *
	 * @param list<string>          $args
	 * @param array<string, string> $assoc
	 */
	public function import( array $args, array $assoc ): void {
		$file = (string) ( $args[0] ?? '' );
		$kind = (string) ( $assoc['kind'] ?? '' );
		if ( ! is_readable( $file ) ) {
			\WP_CLI::error( 'File not readable: ' . $file );
		}
		if ( ! in_array( $kind, [ Repository::KIND_LINKS, Repository::KIND_URLS, Repository::KIND_ISSUES ], true ) ) {
			\WP_CLI::error( '--kind must be links, urls or issues.' );
		}
		$result = ( new AhrefsProvider() )->import_file( $file, basename( $file ), $kind );
		if ( ! empty( $result['columns'] ) ) {
			\WP_CLI::log( 'Columns: ' . wp_json_encode( $result['columns'] ) );
		}
		if ( empty( $result['ok'] ) ) {
			if ( ! empty( $result['headers'] ) ) {
				\WP_CLI::log( 'Headers: ' . implode( ' | ', (array) $result['headers'] ) );
			}
			\WP_CLI::error( (string) $result['message'] );
		}
		\WP_CLI::success( (string) $result['message'] . ' Snapshot #' . (int) $result['snapshot_id'] );
	}

	/**
	 * List snapshots.
	 *
	 * @subcommand snapshots
	 */
	public function snapshots(): void {
		\WP_CLI\Utils\format_items( 'table', Repository::snapshots(), [ 'id', 'provider', 'mode', 'kind', 'source_name', 'row_count', 'created_at' ] );
	}
}
