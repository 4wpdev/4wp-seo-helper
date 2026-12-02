<?php
/**
 * Positions (rank tracking) module bootstrap.
 */

namespace Forwp\SeoHelper\Positions;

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
		if ( ! Schema::tables_exist() ) {
			Schema::install();
		} else {
			Schema::maybe_upgrade();
		}
		add_action( 'wp_ajax_' . \Forwp\SeoHelper\Admin\PositionsPage::AJAX_CHECK, [ \Forwp\SeoHelper\Admin\PositionsPage::class, 'ajax_check' ] );
		add_action( 'wp_ajax_' . \Forwp\SeoHelper\Admin\PositionsPage::AJAX_SERP, [ \Forwp\SeoHelper\Admin\PositionsPage::class, 'ajax_serp' ] );
		add_action( 'wp_ajax_' . \Forwp\SeoHelper\Admin\PositionsPage::AJAX_IDEA, [ \Forwp\SeoHelper\Admin\PositionsPage::class, 'ajax_idea' ] );
	}
}
