<?php
/**
 * Video series page JSON-LD: Yoast CollectionPage → mainEntity CreativeWorkSeries (#series, the same
 * @id the single video pages use) → hasPart = the VideoObject @id of every published episode, plus an
 * ItemList in episode order. The series course (theme term field, else the course most videos point to)
 * goes in as `isPartOf` of the course page.
 */

namespace Forwp\SeoHelper\Video;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SeriesGraph {

	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'wpseo_schema_graph', [ $this, 'filter' ], 12, 2 );
	}

	/**
	 * @param mixed $graph   Yoast graph pieces.
	 * @param mixed $context Yoast context.
	 * @return mixed
	 */
	public function filter( $graph, $context ) {
		unset( $context );
		if ( ! is_array( $graph ) || ! Module::is_active() || ! is_tax( Module::series_taxonomy() ) ) {
			return $graph;
		}

		$term = get_queried_object();
		if ( ! $term instanceof \WP_Term ) {
			return $graph;
		}
		$link = get_term_link( $term );
		if ( is_wp_error( $link ) ) {
			return $graph;
		}

		$videos = get_posts(
			[
				'post_type'      => Module::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'tax_query'      => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => Module::series_taxonomy(),
						'field'    => 'term_id',
						'terms'    => (int) $term->term_id,
					],
				],
			]
		);

		$series = [
			'@type' => 'CreativeWorkSeries',
			'@id'   => $link . '#series',
			'name'  => $term->name,
			'url'   => $link,
		];
		$description = trim( wp_strip_all_tags( (string) $term->description ) );
		if ( '' !== $description ) {
			$series['description'] = $description;
		}

		$items = [];
		$parts = [];
		foreach ( array_values( $videos ) as $i => $video ) {
			$url     = get_permalink( $video );
			$parts[] = [ '@id' => $url . '#video' ];
			$items[] = [
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'url'      => $url,
				'name'     => html_entity_decode( get_the_title( $video ), ENT_QUOTES ),
			];
		}
		if ( $parts ) {
			$series['hasPart']       = $parts;
			$series['numberOfItems'] = count( $parts );
		}

		$course_slug = class_exists( '\FourWPDev_Video_Series_Meta' ) ? (string) \FourWPDev_Video_Series_Meta::course_slug( (int) $term->term_id ) : '';
		if ( '' !== $course_slug ) {
			$course = get_page_by_path( $course_slug, OBJECT, 'lms_course' );
			if ( $course instanceof \WP_Post && 'publish' === $course->post_status ) {
				$series['about'] = [ '@id' => get_permalink( $course ) . '#course' ];
			}
		}

		$list = [
			'@type'           => 'ItemList',
			'@id'             => $link . '#episodes',
			'name'            => $term->name . ' episodes',
			'itemListOrder'   => 'https://schema.org/ItemListOrderAscending',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		];

		foreach ( $graph as &$piece ) {
			$types = (array) ( $piece['@type'] ?? [] );
			if ( in_array( 'CollectionPage', $types, true ) || in_array( 'WebPage', $types, true ) ) {
				$piece['mainEntity'] = [ '@id' => $series['@id'] ];
				break;
			}
		}
		unset( $piece );

		$graph[] = $series;
		if ( $items ) {
			$graph[] = $list;
		}
		return $graph;
	}
}
