<?php
/**
 * LLMS.txt generator.
 */

namespace Forwp\SeoHelper\Llms;

use Forwp\SeoHelper\Schema\TechArticle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Generator {
	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrite' ] );
		add_filter( 'query_vars', [ $this, 'register_query_var' ] );
		add_action( 'template_redirect', [ $this, 'maybe_output' ] );
		add_filter( 'redirect_canonical', [ $this, 'keep_url' ] );
	}

	/**
	 * Serve /llms.txt as is: no canonical redirect to /llms.txt/.
	 *
	 * @param string|false $redirect Redirect URL.
	 * @return string|false
	 */
	public function keep_url( $redirect ) {
		return (int) get_query_var( 'forwp_seo_llms' ) === 1 ? false : $redirect;
	}

	public static function activate(): void {
		$self = self::get_instance();
		$self->register_rewrite();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	public function register_rewrite(): void {
		add_rewrite_rule( '^llms\.txt$', 'index.php?forwp_seo_llms=1', 'top' );
	}

	public function register_query_var( array $vars ): array {
		$vars[] = 'forwp_seo_llms';
		return $vars;
	}

	public function maybe_output(): void {
		if ( (int) get_query_var( 'forwp_seo_llms' ) !== 1 ) {
			return;
		}

		$content = $this->build_llms_txt();
		if ( '' === $content ) {
			status_header( 404 );
			exit;
		}

		header( 'Content-Type: text/plain; charset=utf-8' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text llms.txt; content built from escaped post data.
		echo $content;
		exit;
	}

	private function build_llms_txt(): string {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- TechArticle flag lookup for llms.txt index.
		$posts = get_posts(
			[
				'post_type'      => 'any',
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'meta_key'       => TechArticle::META_KEY,
				'meta_value'     => '1',
			]
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		$tech  = TechArticle::get_instance();
		$items = [];
		foreach ( $posts as $post ) {
			if ( ! $tech->is_post_valid( $post ) ) {
				continue;
			}
			$items[] = [
				'title' => get_the_title( $post->ID ),
				'url'   => get_permalink( $post->ID ),
			];
		}

		/**
		 * Other llms.txt files of the site, linked from the root one.
		 *
		 * @param array<int, array{title: string, url: string}> $links Links.
		 */
		$links = (array) apply_filters( 'forwp_seo_llms_links', $this->default_links() );

		if ( empty( $items ) && empty( $links ) ) {
			return '';
		}

		$lines   = [];
		$lines[] = '# 4wp SEO TechArticle';
		$lines[] = '';
		$lines[] = '## Source';
		$lines[] = home_url( '/' );
		if ( $links ) {
			$lines[] = '';
			$lines[] = '## More llms.txt';
			foreach ( $links as $link ) {
				$lines[] = '- ' . $link['title'] . ' — ' . $link['url'];
			}
		}
		if ( $items ) {
			$lines[] = '';
			$lines[] = '## TechArticle Pages';
			foreach ( $items as $item ) {
				$lines[] = '- ' . $item['title'] . ' — ' . $item['url'];
			}
		}
		$lines[] = '';
		$lines[] = '## Updated';
		$lines[] = gmdate( 'Y-m-d H:i:s' ) . ' UTC';

		return implode( "\n", $lines );
	}

	/**
	 * Known llms.txt files of other 4WP plugins: LMS4WP course catalog.
	 *
	 * @return array<int, array{title: string, url: string}>
	 */
	private function default_links(): array {
		$links = [];
		if ( class_exists( '\\ForWP\\LMS\\Frontend\\CourseLlms' ) ) {
			$links[] = [
				'title' => 'Courses (LMS4WP catalog)',
				'url'   => home_url( '/courses/llms.txt' ),
			];
		}
		return $links;
	}
}


















