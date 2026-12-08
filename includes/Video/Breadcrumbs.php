<?php
/**
 * Home / Videos / Series / Title for video pages — visible Yoast breadcrumbs and BreadcrumbList.
 */

namespace Forwp\SeoHelper\Video;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Breadcrumbs {
	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'wpseo_breadcrumb_links', [ $this, 'filter_links' ], 20 );
	}

	/**
	 * @param mixed $links Yoast crumbs: [ ['url' => , 'text' => ] | ['id' => post_id] | ['term_id' => ] ... ].
	 * @return mixed
	 */
	public function filter_links( $links ) {
		if ( ! Module::is_active() || ! is_array( $links ) || ! is_singular() ) {
			return $links;
		}

		$post = get_queried_object();
		if ( ! Module::is_video_post( $post ) ) {
			return $links;
		}

		$home  = $links[0] ?? [
			'url'  => home_url( '/' ),
			'text' => __( 'Home', '4wp-seo-helper' ),
		];
		$crumbs = [ $home ];

		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive ) {
			$object   = get_post_type_object( $post->post_type );
			$crumbs[] = [
				'url'  => $archive,
				'text' => $object && ! empty( $object->labels->name ) ? (string) $object->labels->name : __( 'Videos', '4wp-seo-helper' ),
			];
		}

		$terms = get_the_terms( $post, Module::series_taxonomy() );
		if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
			$link = get_term_link( $terms[0] );
			if ( ! is_wp_error( $link ) ) {
				$crumbs[] = [
					'url'  => $link,
					'text' => $terms[0]->name,
				];
			}
		}

		$crumbs[] = [
			'url'  => (string) get_permalink( $post ),
			'text' => get_the_title( $post ),
			'id'   => (int) $post->ID,
		];

		return $crumbs;
	}
}
