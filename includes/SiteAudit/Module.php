<?php
/**
 * Site Audit module bootstrap.
 */

namespace Forwp\SeoHelper\SiteAudit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Module {
	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function activate(): void {
		Schema::install();
	}

	private function __construct() {
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			Schema::maybe_upgrade();
		}

		if ( is_admin() ) {
			add_action( 'wp_ajax_forwp_audit_link', [ \Forwp\SeoHelper\Admin\SiteAuditPage::class, 'ajax_link' ] );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'forwp-seo audit', Cli::class );
		}
	}
}
