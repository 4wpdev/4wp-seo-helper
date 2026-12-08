<?php
/**
 * Single Video Page JSON-LD.
 *
 * One graph with stable @id: Yoast WebPage → video → VideoObject(+LearningResource)
 * → isPartOf CreativeWorkSeries. FAQ Questions are added to the same Yoast graph by 4WP FAQ.
 *
 * Base video data comes from 4WP Social (`Video_Schema::build()`, filter
 * `forwp_social_video_schema`); its standalone <script> is switched off while this module runs.
 * Learning data comes from wrapper blocks in the content:
 * - forwp-seo/video-outcomes   → teaches (+ LearningResource type)
 * - forwp-seo/video-references → citation
 */

namespace Forwp\SeoHelper\Video;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Graph {
	private const SOCIAL_SCHEMA = '\ForWP\Social\Modules\Video\Video_Schema';

	private static $instance = null;

	/** @var array<int, array<string, mixed>>|null */
	private $nodes = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp', [ $this, 'prepare' ], 1 );
	}

	public function prepare(): void {
		if ( ! Module::is_active() || ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! Module::is_video_post( $post ) ) {
			return;
		}

		$nodes = $this->build_nodes( $post );
		if ( empty( $nodes ) ) {
			return;
		}

		$this->nodes = $nodes;

		// One VideoObject per page: the 4WP Social standalone script steps aside.
		if ( class_exists( self::SOCIAL_SCHEMA ) ) {
			remove_action( 'wp_head', [ ltrim( self::SOCIAL_SCHEMA, '\\' ), 'render' ], 99 );
		}

		if ( defined( 'WPSEO_VERSION' ) ) {
			add_filter( 'wpseo_schema_graph', [ $this, 'filter_yoast_graph' ], 12, 2 );
		} else {
			add_action( 'wp_head', [ $this, 'print_graph' ], 99 );
		}
	}

	/**
	 * @param mixed $graph   Yoast graph pieces.
	 * @param mixed $context Yoast context.
	 * @return mixed
	 */
	public function filter_yoast_graph( $graph, $context ) {
		unset( $context );
		if ( ! is_array( $graph ) || empty( $this->nodes ) ) {
			return $graph;
		}

		$nodes    = $this->nodes;
		$video_id = (string) $nodes[0]['@id'];

		foreach ( $graph as $index => $piece ) {
			if ( ! is_array( $piece ) ) {
				continue;
			}
			$types = isset( $piece['@type'] ) ? (array) $piece['@type'] : [];

			if ( in_array( 'WebPage', $types, true ) && ! empty( $piece['@id'] ) ) {
				$piece['video']                 = [ '@id' => $video_id ];
				$graph[ $index ]                = $piece;
				$nodes[0]['mainEntityOfPage']   = [ '@id' => (string) $piece['@id'] ];
				continue;
			}

			if ( ( in_array( 'Organization', $types, true ) ) && ! empty( $piece['@id'] ) && empty( $nodes[0]['publisher'] ) ) {
				$nodes[0]['publisher'] = [ '@id' => (string) $piece['@id'] ];
			}
		}

		foreach ( $nodes as $node ) {
			$graph[] = $node;
		}

		return $graph;
	}

	public function print_graph(): void {
		if ( empty( $this->nodes ) ) {
			return;
		}

		$nodes                        = $this->nodes;
		$nodes[0]['mainEntityOfPage'] = [ '@id' => (string) get_permalink( get_queried_object_id() ) ];

		wp_print_inline_script_tag(
			wp_json_encode(
				[
					'@context' => 'https://schema.org',
					'@graph'   => $nodes,
				],
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
			),
			[ 'type' => 'application/ld+json' ]
		);
		echo PHP_EOL;
	}

	/**
	 * First node = video; then the series node when the video is in a series.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function build_nodes( \WP_Post $post ): array {
		$video = $this->base_video( $post );

		// Google requires name, thumbnailUrl and uploadDate.
		if ( empty( $video['name'] ) || empty( $video['thumbnailUrl'] ) || empty( $video['uploadDate'] ) ) {
			return [];
		}

		$url   = (string) get_permalink( $post );
		$types = [ 'VideoObject' ];

		$blocks   = self::flatten( parse_blocks( (string) $post->post_content ) );
		$teaches  = self::list_texts( self::blocks_html( $blocks, Blocks::OUTCOMES_BLOCK ) );
		$citation = self::links( self::blocks_html( $blocks, Blocks::REFERENCES_BLOCK ) );
		$level    = Module::level_label( (int) $post->ID );

		// No file in 4WP Social meta: the original file is often a core/video block in the content.
		if ( empty( $video['contentUrl'] ) ) {
			$content_url = self::content_video_url( $blocks );
			if ( '' !== $content_url ) {
				$video['contentUrl'] = $content_url;
			}
		}

		if ( ! empty( $teaches ) || '' !== $level ) {
			$types[] = 'LearningResource';
		}

		$video = [ '@type' => count( $types ) > 1 ? $types : 'VideoObject', '@id' => $url . '#video' ] + $video;

		$video['inLanguage']          = (string) get_bloginfo( 'language' );
		$video['isAccessibleForFree'] = true;

		if ( count( $types ) > 1 ) {
			$video['learningResourceType'] = 'Microlearning video';
			if ( '' !== $level ) {
				$video['educationalLevel'] = $level;
			}
			if ( ! empty( $teaches ) ) {
				$video['teaches'] = $teaches;
			}
		}

		if ( ! empty( $citation ) ) {
			$video['citation'] = $citation;
		}

		$nodes    = [ $video ];
		$part_of  = [];
		$series   = $this->series_node( $post );
		if ( ! empty( $series ) ) {
			$part_of[] = [ '@id' => $series['@id'] ];
			$nodes[]   = $series;
		}

		$course = Module::course_post( (int) $post->ID );
		if ( $course ) {
			$part_of[] = [
				'@type'       => 'Course',
				'@id'         => (string) get_permalink( $course ) . '#course',
				'name'        => get_the_title( $course ),
				'url'         => (string) get_permalink( $course ),
				'description' => wp_strip_all_tags( get_the_excerpt( $course ) ),
				'provider'    => [
					'@type' => 'Organization',
					'name'  => get_bloginfo( 'name' ),
					'url'   => home_url( '/' ),
				],
			];
		}

		if ( ! empty( $part_of ) ) {
			$nodes[0]['isPartOf'] = 1 === count( $part_of ) ? $part_of[0] : $part_of;
		}

		/**
		 * Filter the Single Video Page nodes (first = video).
		 *
		 * @param array<int, array<string, mixed>> $nodes Graph nodes.
		 * @param \WP_Post                         $post  Video post.
		 */
		return (array) apply_filters( 'forwp_seo_video_graph_nodes', $nodes, $post );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function base_video( \WP_Post $post ): array {
		$class = ltrim( self::SOCIAL_SCHEMA, '\\' );
		if ( class_exists( $class ) && method_exists( $class, 'build' ) ) {
			$data = (array) $class::build( $post );
			unset( $data['@context'], $data['@type'], $data['@id'] );
			return $data;
		}

		$description = wp_strip_all_tags( (string) get_the_excerpt( $post ) );
		$data        = [
			'name'         => get_the_title( $post ),
			'description'  => '' !== $description ? $description : get_the_title( $post ),
			'thumbnailUrl' => (string) get_the_post_thumbnail_url( $post, 'full' ),
			'uploadDate'   => (string) get_post_time( 'c', true, $post ),
			'url'          => (string) get_permalink( $post ),
		];

		$seconds = (int) get_post_meta( $post->ID, 'duration', true );
		if ( $seconds > 0 ) {
			$data['duration'] = self::iso_duration( $seconds );
		}

		$transcript = (string) get_post_meta( $post->ID, 'transcript', true );
		if ( '' !== $transcript ) {
			$data['transcript'] = $transcript;
		}

		return $data;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function series_node( \WP_Post $post ): array {
		$terms = get_the_terms( $post, Module::series_taxonomy() );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return [];
		}

		$term = $terms[0];
		$link = get_term_link( $term );
		if ( is_wp_error( $link ) ) {
			return [];
		}

		$node = [
			'@type' => 'CreativeWorkSeries',
			'@id'   => $link . '#series',
			'name'  => $term->name,
			'url'   => $link,
		];

		$description = wp_strip_all_tags( (string) $term->description );
		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		return $node;
	}

	/**
	 * URL of the first core/video block: attachment first, then the src in its markup.
	 *
	 * @param array<int, array<string, mixed>> $flat Flat blocks.
	 */
	private static function content_video_url( array $flat ): string {
		foreach ( $flat as $block ) {
			if ( 'core/video' !== ( $block['blockName'] ?? '' ) ) {
				continue;
			}

			$attachment = (int) ( $block['attrs']['id'] ?? 0 );
			if ( $attachment > 0 ) {
				$url = wp_get_attachment_url( $attachment );
				if ( is_string( $url ) && '' !== $url ) {
					return $url;
				}
			}

			if ( preg_match( '/<video[^>]*\ssrc=(["\'])(.*?)\1/i', (string) ( $block['innerHTML'] ?? '' ), $m ) ) {
				return esc_url_raw( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) );
			}
		}

		return '';
	}

	public static function iso_duration( int $seconds ): string {
		$minutes = intdiv( $seconds, 60 );
		$rest    = $seconds % 60;

		return 'PT' . ( $minutes > 0 ? $minutes . 'M' : '' ) . $rest . 'S';
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private static function flatten( array $blocks ): array {
		$out = [];
		foreach ( $blocks as $block ) {
			$out[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::flatten( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	/**
	 * HTML of every block with this name, inner blocks included.
	 *
	 * @param array<int, array<string, mixed>> $flat Flat blocks.
	 */
	private static function blocks_html( array $flat, string $name ): string {
		$html = '';
		foreach ( $flat as $block ) {
			if ( ( $block['blockName'] ?? '' ) === $name ) {
				$html .= self::subtree_html( $block );
			}
		}
		return $html;
	}

	/**
	 * @param array<string, mixed> $block Parsed block.
	 */
	private static function subtree_html( array $block ): string {
		$html = (string) ( $block['innerHTML'] ?? '' );
		foreach ( (array) ( $block['innerBlocks'] ?? [] ) as $inner ) {
			$html .= self::subtree_html( $inner );
		}
		return $html;
	}

	/**
	 * List items, or paragraphs when the wrapper has no list. Headings are skipped.
	 *
	 * @return string[]
	 */
	private static function list_texts( string $html ): array {
		if ( '' === trim( $html ) ) {
			return [];
		}

		$pattern = preg_match( '/<li[\s>]/i', $html ) ? '/<li[^>]*>(.*?)<\/li>/is' : '/<p[^>]*>(.*?)<\/p>/is';
		preg_match_all( $pattern, $html, $matches );

		$out = [];
		foreach ( $matches[1] as $raw ) {
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( (string) $raw, ENT_QUOTES, 'UTF-8' ) ) ) );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	private static function links( string $html ): array {
		if ( '' === trim( $html ) ) {
			return [];
		}

		preg_match_all( '/<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER );

		$out  = [];
		$seen = [];
		foreach ( $matches as $match ) {
			$url = esc_url_raw( html_entity_decode( (string) $match[2], ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$name         = trim( wp_strip_all_tags( html_entity_decode( (string) $match[3], ENT_QUOTES, 'UTF-8' ) ) );
			$out[]        = [
				'@type' => 'CreativeWork',
				'name'  => '' !== $name ? $name : $url,
				'url'   => $url,
			];
		}

		return $out;
	}
}
