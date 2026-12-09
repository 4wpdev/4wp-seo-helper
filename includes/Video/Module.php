<?php
/**
 * Single Video Page: blocks, meta, JSON-LD and editor checklist for the video post type.
 *
 * Video data and media belong to 4WP Social (post type, files, transcript, YouTube);
 * this module adds the SEO layer on top of it.
 */

namespace Forwp\SeoHelper\Video;

use Forwp\SeoHelper\Core\Release;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Module {
	public const LEVEL_META  = 'forwp_seo_video_level';
	public const COURSE_META = 'forwp_seo_video_course';
	public const COURSE_TYPE = 'lms_course';

	private const EDITOR_HANDLE = 'forwp-seo-video-page';

	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register_meta' ], 20 );
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor' ] );
		add_filter( 'forwp_drive_import_meta_fields', [ $this, 'drive_fields' ] );

		Blocks::get_instance();
		Graph::get_instance();
		SeriesGraph::get_instance();
		Breadcrumbs::get_instance();
	}

	/**
	 * The module is on when the site enables it (theme filter `forwp_seo_public_modules`).
	 */
	public static function is_active(): bool {
		return Release::is_module_public( Release::MODULE_VIDEO );
	}

	/**
	 * Video post types: the 4WP Social type when present, else `video`.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = [];
		if ( class_exists( '\ForWP\Social\Modules\Video\Video_Types' ) ) {
			$types[] = (string) \ForWP\Social\Modules\Video\Video_Types::post_type();
		}
		if ( empty( $types ) ) {
			$types[] = 'video';
		}

		/**
		 * Post types treated as Single Video Pages.
		 *
		 * @param string[] $types Post type slugs.
		 */
		$types = (array) apply_filters( 'forwp_seo_video_post_types', $types );

		return array_values( array_filter( array_map( 'strval', $types ), 'post_type_exists' ) );
	}

	public static function series_taxonomy(): string {
		if ( class_exists( '\ForWP\Social\Modules\Video\Video_Types' ) && method_exists( '\ForWP\Social\Modules\Video\Video_Types', 'taxonomy' ) ) {
			return (string) \ForWP\Social\Modules\Video\Video_Types::taxonomy();
		}

		return 'video-series';
	}

	public static function is_video_post( $post ): bool {
		return $post instanceof \WP_Post && in_array( $post->post_type, self::post_types(), true );
	}

	/**
	 * @return array<string, string> slug => label
	 */
	public static function levels(): array {
		return [
			'beginner'     => __( 'Beginner', '4wp-seo-helper' ),
			'intermediate' => __( 'Intermediate', '4wp-seo-helper' ),
			'advanced'     => __( 'Advanced', '4wp-seo-helper' ),
		];
	}

	public static function level_label( int $post_id ): string {
		$level  = (string) get_post_meta( $post_id, self::LEVEL_META, true );
		$levels = self::levels();

		return $levels[ $level ] ?? '';
	}

	public function register_meta(): void {
		foreach ( self::post_types() as $post_type ) {
			register_post_meta(
				$post_type,
				self::LEVEL_META,
				[
					'single'            => true,
					'type'              => 'string',
					'default'           => '',
					'description'       => 'Learning level of the video: beginner, intermediate or advanced.',
					'show_in_rest'      => true,
					'sanitize_callback' => [ self::class, 'sanitize_level' ],
					'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', (int) $post_id );
					},
				]
			);

			register_post_meta(
				$post_type,
				self::COURSE_META,
				[
					'single'            => true,
					'type'              => 'string',
					'default'           => '',
					'description'       => 'Slug of the LMS course this video belongs to (lms_course).',
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_title',
					'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', (int) $post_id );
					},
				]
			);
		}
	}

	/**
	 * Course of the video: the course field, else a /courses/<slug>/ link in 4WP Social `source_url`.
	 */
	public static function course_slug( int $post_id ): string {
		$slug = sanitize_title( (string) get_post_meta( $post_id, self::COURSE_META, true ) );
		if ( '' === $slug ) {
			$source = (string) get_post_meta( $post_id, 'source_url', true );
			if ( preg_match( '#/courses/([a-z0-9-]+)/?#i', $source, $m ) ) {
				$slug = sanitize_title( $m[1] );
			}
		}

		/**
		 * Course slug of a video page.
		 *
		 * @param string $slug    Course slug ('' when none).
		 * @param int    $post_id Video post ID.
		 */
		return (string) apply_filters( 'forwp_seo_video_course', $slug, $post_id );
	}

	/**
	 * Published course post for the video, or null.
	 */
	public static function course_post( int $post_id ): ?\WP_Post {
		$slug = self::course_slug( $post_id );
		if ( '' === $slug || ! post_type_exists( self::COURSE_TYPE ) ) {
			return null;
		}

		$course = get_page_by_path( $slug, OBJECT, self::COURSE_TYPE );

		return $course instanceof \WP_Post && 'publish' === $course->post_status ? $course : null;
	}

	/**
	 * Accepts a slug or a label ("Beginner") — Drive imports the header text as is.
	 */
	public static function sanitize_level( $value ): string {
		$value = sanitize_key( strtolower( trim( (string) $value ) ) );

		return array_key_exists( $value, self::levels() ) ? $value : '';
	}

	/**
	 * Drive header "Level (Video): Beginner" → level meta.
	 *
	 * @param mixed $fields Drive field map.
	 * @return array<int, array<string, string>>
	 */
	public function drive_fields( $fields ): array {
		$fields   = is_array( $fields ) ? $fields : [];
		$fields[] = [
			'slug'     => 'video_level',
			'meta_key' => self::LEVEL_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Field map, not a query.
			'label'    => __( 'Level (Video)', '4wp-seo-helper' ),
		];
		$fields[] = [
			'slug'     => 'video_course',
			'meta_key' => self::COURSE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Field map, not a query.
			'label'    => __( 'Course (Video)', '4wp-seo-helper' ),
		];

		return $fields;
	}

	public function enqueue_editor(): void {
		if ( ! self::is_active() ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->post_type, self::post_types(), true ) ) {
			return;
		}

		$taxonomy = get_taxonomy( self::series_taxonomy() );

		$courses = [];
		if ( post_type_exists( self::COURSE_TYPE ) ) {
			foreach ( get_posts( [ 'post_type' => self::COURSE_TYPE, 'post_status' => 'publish', 'post_parent' => 0, 'posts_per_page' => 100, 'orderby' => 'title', 'order' => 'ASC' ] ) as $course ) {
				$courses[ $course->post_name ] = get_the_title( $course );
			}
		}

		wp_enqueue_script(
			self::EDITOR_HANDLE,
			FORWP_SEO_HELPER_URL . 'assets/js/video-page-panel.js',
			[ 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-i18n' ],
			FORWP_SEO_HELPER_VERSION,
			true
		);

		wp_add_inline_script(
			self::EDITOR_HANDLE,
			'window.forwpSeoVideoPage = ' . wp_json_encode(
				[
					'levelMeta'     => self::LEVEL_META,
					'courseMeta'    => self::COURSE_META,
					'courses'       => $courses,
					'levels'        => self::levels(),
					'seriesRestKey' => $taxonomy && ! empty( $taxonomy->rest_base ) ? (string) $taxonomy->rest_base : self::series_taxonomy(),
				]
			) . ';',
			'before'
		);
	}
}
