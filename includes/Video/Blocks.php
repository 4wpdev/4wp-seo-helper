<?php
/**
 * Single Video Page blocks.
 *
 * Wrappers (any inner blocks, TechArticle pattern) carry data into JSON-LD:
 * - Learning outcomes → `teaches`
 * - References        → `citation`
 *
 * Dynamic blocks read 4WP Social video meta:
 * - Video transcript (collapsed, visible text)
 * - Video meta line (date · duration · level)
 */

namespace Forwp\SeoHelper\Video;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Blocks {
	public const OUTCOMES_BLOCK   = 'forwp-seo/video-outcomes';
	public const REFERENCES_BLOCK = 'forwp-seo/video-references';
	public const TRANSCRIPT_BLOCK = 'forwp-seo/video-transcript';
	public const META_BLOCK       = 'forwp-seo/video-meta';

	private const SCRIPT_HANDLE = 'forwp-seo-video-blocks';
	private const STYLE_HANDLE  = 'forwp-seo-video-page';

	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register' ], 9 );
	}

	private static function supports(): array {
		return [
			'inserter'  => Module::is_active(),
			'html'      => false,
			'className' => true,
		];
	}

	public function register(): void {
		wp_register_script(
			self::SCRIPT_HANDLE,
			FORWP_SEO_HELPER_URL . 'assets/js/video-blocks.js',
			[ 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ],
			FORWP_SEO_HELPER_VERSION,
			true
		);

		wp_register_style(
			self::STYLE_HANDLE,
			FORWP_SEO_HELPER_URL . 'assets/css/video-page.css',
			[],
			FORWP_SEO_HELPER_VERSION
		);

		$wrappers = [
			self::OUTCOMES_BLOCK   => 'forwp-seo-video-outcomes',
			self::REFERENCES_BLOCK => 'forwp-seo-video-references',
		];

		foreach ( $wrappers as $name => $class_name ) {
			register_block_type(
				$name,
				[
					'api_version'     => 3,
					'editor_script'   => self::SCRIPT_HANDLE,
					'supports'        => self::supports(),
					'render_callback' => function ( array $attributes, string $content, \WP_Block $block ) use ( $class_name ): string {
						return self::render_wrapper( $class_name, $content, $attributes, $block );
					},
				]
			);
		}

		register_block_type(
			self::TRANSCRIPT_BLOCK,
			[
				'api_version'     => 3,
				'editor_script'   => self::SCRIPT_HANDLE,
				'style_handles'   => [ self::STYLE_HANDLE ],
				'uses_context'    => [ 'postId', 'postType' ],
				'supports'        => self::supports(),
				'attributes'      => [
					'heading' => [
						'type'    => 'string',
						'default' => 'Video transcript',
					],
					'summary' => [
						'type'    => 'string',
						'default' => 'Show the full transcript',
					],
				],
				'render_callback' => [ self::class, 'render_transcript' ],
			]
		);

		register_block_type(
			self::META_BLOCK,
			[
				'api_version'     => 3,
				'editor_script'   => self::SCRIPT_HANDLE,
				'style_handles'   => [ self::STYLE_HANDLE ],
				'uses_context'    => [ 'postId', 'postType' ],
				'supports'        => self::supports(),
				'render_callback' => [ self::class, 'render_meta' ],
			]
		);
	}

	private static function render_wrapper( string $class_name, string $content, array $attributes, \WP_Block $block ): string {
		if ( '' === trim( $content ) && ! empty( $block->inner_blocks ) ) {
			$parts = [];
			foreach ( $block->inner_blocks as $inner ) {
				if ( $inner instanceof \WP_Block ) {
					$parts[] = $inner->render();
				}
			}
			$content = implode( '', $parts );
		}

		if ( '' === trim( $content ) ) {
			return '';
		}

		$classes = [ $class_name ];
		if ( ! empty( $attributes['className'] ) && is_string( $attributes['className'] ) ) {
			foreach ( preg_split( '/\s+/', trim( $attributes['className'] ) ) as $custom ) {
				if ( '' !== $custom ) {
					$classes[] = sanitize_html_class( $custom );
				}
			}
		}

		return sprintf(
			'<section class="%1$s">%2$s</section>',
			esc_attr( implode( ' ', $classes ) ),
			wp_kses_post( $content )
		);
	}

	private static function context_post_id( $block ): int {
		if ( $block instanceof \WP_Block && ! empty( $block->context['postId'] ) ) {
			return (int) $block->context['postId'];
		}

		return (int) get_the_ID();
	}

	/**
	 * Transcript from 4WP Social meta `transcript`, as text people (and crawlers) can read.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public static function render_transcript( $attributes, $content = '', $block = null ): string {
		unset( $content );
		$post_id = self::context_post_id( $block );
		if ( $post_id <= 0 ) {
			return '';
		}

		$text = trim( (string) get_post_meta( $post_id, 'transcript', true ) );
		if ( '' === $text ) {
			return '';
		}

		$heading = trim( (string) ( $attributes['heading'] ?? '' ) );
		$summary = trim( (string) ( $attributes['summary'] ?? '' ) );
		$summary = '' !== $summary ? $summary : __( 'Show the full transcript', '4wp-seo-helper' );

		$html  = '<section class="forwp-seo-video-transcript" id="video-transcript">';
		$html .= '' !== $heading ? '<h2 class="wp-block-heading">' . esc_html( $heading ) . '</h2>' : '';
		$html .= '<details class="forwp-seo-video-transcript__details">';
		$html .= '<summary>' . esc_html( $summary ) . '</summary>';
		$html .= '<div class="forwp-seo-video-transcript__text">' . wpautop( esc_html( $text ) ) . '</div>';
		$html .= '</details></section>';

		return $html;
	}

	/**
	 * Format · duration · level chips and the date. Each part shows only when it has a value.
	 */
	public static function render_meta( $attributes, $content = '', $block = null ): string {
		unset( $attributes, $content );
		$post_id = self::context_post_id( $block );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		$parts  = [];
		$format = (string) get_post_meta( $post_id, 'video_format', true );
		if ( '' !== $format ) {
			$parts[] = sprintf(
				'<span class="forwp-seo-video-meta__chip forwp-seo-video-meta__format">%s</span>',
				esc_html( 'shorts' === $format ? __( 'Shorts', '4wp-seo-helper' ) : __( 'Video', '4wp-seo-helper' ) )
			);
		}

		$seconds = (int) get_post_meta( $post_id, 'duration', true );
		if ( $seconds > 0 ) {
			$parts[] = sprintf(
				'<span class="forwp-seo-video-meta__chip forwp-seo-video-meta__duration"><span class="screen-reader-text">%1$s </span><time datetime="%2$s">%3$s</time></span>',
				esc_html__( 'Duration', '4wp-seo-helper' ),
				esc_attr( Graph::iso_duration( $seconds ) ),
				esc_html( sprintf( '%d:%02d', intdiv( $seconds, 60 ), $seconds % 60 ) )
			);
		}

		$level = Module::level_label( $post_id );
		if ( '' !== $level ) {
			$parts[] = sprintf(
				'<span class="forwp-seo-video-meta__chip forwp-seo-video-meta__level"><span class="screen-reader-text">%1$s </span>%2$s</span>',
				esc_html__( 'Level', '4wp-seo-helper' ),
				esc_html( $level )
			);
		}

		$parts[] = sprintf(
			'<time class="forwp-seo-video-meta__date" datetime="%1$s">%2$s</time>',
			esc_attr( (string) get_post_time( 'c', true, $post ) ),
			esc_html( (string) get_the_date( '', $post ) )
		);

		return '<div class="forwp-seo-video-meta">' . implode( '', $parts ) . '</div>';
	}
}
