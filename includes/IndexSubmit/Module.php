<?php
/**
 * Index submit: send URLs to Google (Indexing API), Bing (URL Submission API) and IndexNow.
 *
 * Manual: one button per provider in SEO Inventory → REST forwp-seo/v1/index-submit.
 * Automatic: a published or updated public post is queued; an hourly cron sends the
 * queue within each provider's daily limit (Quota). Only on the production environment.
 */

namespace Forwp\SeoHelper\IndexSubmit;

use Forwp\SeoHelper\Inventory\ExcludedPostTypes;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Module {
	public const META_LOG  = '_forwp_seo_index_submit';
	public const META_BING = '_forwp_seo_bing_url_info';
	public const CRON_HOOK = 'forwp_seo_index_submit_queue';

	private const OPTION_QUEUE = 'forwp_seo_index_submit_queue';
	private const QUEUE_MAX    = 500;

	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		Settings::get_instance();

		add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
		add_action( 'transition_post_status', [ $this, 'on_transition' ], 20, 3 );
		add_action( 'post_updated', [ $this, 'on_updated' ], 20, 3 );
		add_action( self::CRON_HOOK, [ $this, 'process_queue' ] );
		add_action( 'init', [ $this, 'schedule' ] );
		add_action( 'init', [ IndexNow::class, 'maybe_serve_key' ], 0 );
	}

	/** @return list<string> */
	public static function all_providers(): array {
		return [ Settings::PROVIDER_GOOGLE, Settings::PROVIDER_BING, Settings::PROVIDER_INDEXNOW ];
	}

	public static function is_enabled( string $provider ): bool {
		return '1' === (string) get_option( Settings::enabled_option( $provider ), '0' );
	}

	/** Providers switched on in settings. */
	public static function providers(): array {
		$out = [];
		foreach ( self::all_providers() as $provider ) {
			if ( self::is_enabled( $provider ) ) {
				$out[] = $provider;
			}
		}
		return $out;
	}

	public static function is_production(): bool {
		/**
		 * Whether URLs may be sent from this site (default: production environment only).
		 *
		 * @param bool $allowed Allowed.
		 */
		return (bool) apply_filters( 'forwp_seo_index_submit_allowed', 'production' === wp_get_environment_type() );
	}

	/**
	 * Send one URL to the given providers within today's limits.
	 *
	 * @param list<string> $providers Provider slugs.
	 * @return array<string, array{ok: bool, message: string}>
	 */
	public function submit( string $url, array $providers, int $post_id = 0, string $source = 'manual' ): array {
		$results = [];

		foreach ( $providers as $provider ) {
			if ( ! self::is_production() ) {
				$results[ $provider ] = [
					'ok'      => false,
					'message' => __( 'Not sent: this is not the production site.', '4wp-seo-helper' ),
				];
				continue;
			}
			if ( Quota::remaining( $provider ) < 1 ) {
				$results[ $provider ] = [
					'ok'      => false,
					/* translators: %d: daily limit */
					'message' => sprintf( __( 'Daily limit reached (%d).', '4wp-seo-helper' ), Quota::limit( $provider ) ),
				];
				continue;
			}

			if ( Settings::PROVIDER_GOOGLE === $provider ) {
				$result = Google::submit( $url );
			} elseif ( Settings::PROVIDER_BING === $provider ) {
				$result = Bing::submit( $url );
			} else {
				$result = IndexNow::submit( $url );
			}
			if ( $result['ok'] ) {
				Quota::add( $provider );
			}
			$results[ $provider ] = $result;
		}

		if ( $post_id > 0 ) {
			$log = get_post_meta( $post_id, self::META_LOG, true );
			$log = is_array( $log ) ? $log : [];
			foreach ( $results as $provider => $result ) {
				$log[ $provider ] = [
					'at'      => time(),
					'ok'      => $result['ok'],
					'message' => $result['message'],
					'source'  => $source,
				];
			}
			update_post_meta( $post_id, self::META_LOG, $log );
		}

		return $results;
	}

	/* ---------- Automatic: queue on publish / update ---------- */

	public function on_transition( string $new_status, string $old_status, $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post instanceof WP_Post ) {
			$this->maybe_queue( $post );
		}
	}

	public function on_updated( int $post_id, $after, $before ): void {
		if ( $after instanceof WP_Post && $before instanceof WP_Post && 'publish' === $after->post_status && 'publish' === $before->post_status
			&& ( $after->post_content !== $before->post_content || $after->post_title !== $before->post_title ) ) {
			$this->maybe_queue( $after );
		}
	}

	private function maybe_queue( WP_Post $post ): void {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ! $this->is_indexable( $post ) ) {
			return;
		}

		$auto = array_filter(
			self::providers(),
			static function ( string $provider ): bool {
				return '1' === (string) get_option( Settings::auto_option( $provider ), '0' );
			}
		);
		if ( empty( $auto ) ) {
			return;
		}

		$queue = self::queue();
		unset( $queue[ $post->ID ] );
		$queue[ $post->ID ] = array_values( $auto );
		update_option( self::OPTION_QUEUE, array_slice( $queue, -self::QUEUE_MAX, null, true ), false );
	}

	private function is_indexable( WP_Post $post ): bool {
		if ( ! is_post_type_viewable( $post->post_type ) || '' !== $post->post_password ) {
			return false;
		}
		if ( class_exists( ExcludedPostTypes::class ) && in_array( $post->post_type, ExcludedPostTypes::get(), true ) ) {
			return false;
		}
		// Yoast "noindex" on this post.
		return '1' !== (string) get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true );
	}

	/**
	 * @return array<int, list<string>>
	 */
	public static function queue(): array {
		$queue = get_option( self::OPTION_QUEUE, [] );
		return is_array( $queue ) ? $queue : [];
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	public function process_queue(): void {
		if ( ! self::is_production() ) {
			return;
		}

		$queue = self::queue();
		foreach ( $queue as $post_id => $providers ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! $this->is_indexable( $post ) ) {
				unset( $queue[ $post_id ] );
				continue;
			}

			$todo = array_values(
				array_filter(
					(array) $providers,
					static function ( string $provider ): bool {
						return Quota::remaining( $provider ) > 0;
					}
				)
			);
			if ( empty( $todo ) ) {
				continue; // Limits used up for today: stays in the queue for tomorrow.
			}

			$this->submit( (string) get_permalink( $post ), $todo, (int) $post_id, 'auto' );
			// Sent or answered with an error (logged on the post) — done; out of quota today — try tomorrow.
			$left = array_values( array_diff( (array) $providers, $todo ) );

			if ( empty( $left ) ) {
				unset( $queue[ $post_id ] );
			} else {
				$queue[ $post_id ] = $left;
			}
		}

		update_option( self::OPTION_QUEUE, $queue, false );
	}

	/* ---------- Manual: REST for the SEO Inventory button ---------- */

	public function register_rest_routes(): void {
		register_rest_route(
			'forwp-seo/v1',
			'/index-submit',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_submit' ],
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'args'                => [
					'post_id'  => [
						'type'     => 'integer',
						'required' => true,
					],
					'provider' => [
						'type'     => 'string',
						'required' => false,
						'enum'     => self::all_providers(),
					],
				],
			]
		);

		register_rest_route(
			'forwp-seo/v1',
			'/index-submit/bing-status',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_bing_status' ],
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'args'                => [
					'post_id' => [
						'type'     => 'integer',
						'required' => true,
					],
				],
			]
		);
	}

	public function handle_bing_status( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request->get_param( 'post_id' );
		$post    = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! Bing::is_ready() ) {
			return new WP_REST_Response( [ 'ok' => false, 'html' => self::bing_marker_html( $post_id ), 'slots' => self::row_slots( $post_id ) ] );
		}

		$info = Bing::url_info( (string) get_permalink( $post ) );
		if ( $info['ok'] ) {
			update_post_meta(
				$post_id,
				self::META_BING,
				[
					'crawled'    => (int) $info['crawled'],
					'discovered' => (int) $info['discovered'],
					'http'       => (int) $info['http'],
					'checked'    => time(),
				]
			);
		}

		return new WP_REST_Response(
			[
				'ok'      => $info['ok'],
				'message' => $info['message'],
				'html'    => self::bing_marker_html( $post_id ),
				'slots'   => self::row_slots( $post_id ),
			]
		);
	}

	/**
	 * Fresh HTML of the Bing / IndexNow slots of one row (Index, Index requested, Last crawl).
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function row_slots( int $post_id ): array {
		return [
			Settings::PROVIDER_BING     => [
				'index'     => self::bing_marker_html( $post_id ),
				'requested' => self::requested_slot_html( $post_id, Settings::PROVIDER_BING ),
				'crawl'     => self::bing_crawl_html( $post_id ),
			],
			Settings::PROVIDER_INDEXNOW => [
				'requested' => self::requested_slot_html( $post_id, Settings::PROVIDER_INDEXNOW ),
			],
		];
	}

	/** @return array{at: int, ok: bool, message: string}|null Last send to a provider. */
	public static function last_send( int $post_id, string $provider ): ?array {
		$log = $post_id > 0 ? get_post_meta( $post_id, self::META_LOG, true ) : '';
		if ( ! is_array( $log ) || empty( $log[ $provider ] ) || ! is_array( $log[ $provider ] ) ) {
			return null;
		}
		return [
			'at'      => (int) ( $log[ $provider ]['at'] ?? 0 ),
			'ok'      => ! empty( $log[ $provider ]['ok'] ),
			'message' => (string) ( $log[ $provider ]['message'] ?? '' ),
		];
	}

	/**
	 * Sent and still current: the last send to this provider succeeded and the post has not
	 * changed since. The Inventory shows that button half-active (it stays clickable).
	 */
	public static function is_sent_current( int $post_id, string $provider ): bool {
		$last = self::last_send( $post_id, $provider );
		if ( null === $last || ! $last['ok'] || $last['at'] < 1 ) {
			return false;
		}
		$modified = (int) get_post_modified_time( 'U', true, $post_id );
		return $modified <= $last['at'];
	}

	/** @return array<string, bool> */
	public static function sent_state( int $post_id ): array {
		$out = [];
		foreach ( self::all_providers() as $provider ) {
			$out[ $provider ] = self::is_sent_current( $post_id, $provider );
		}
		return $out;
	}

	/** "Index requested" slot: date of the last send; a failed send shows ✗ with the reason on hover. */
	public static function requested_slot_html( int $post_id, string $provider ): string {
		$last = self::last_send( $post_id, $provider );
		if ( null === $last || $last['at'] < 1 ) {
			return '—';
		}
		$date = wp_date( 'd.m.Y H:i', $last['at'] );
		if ( $last['ok'] ) {
			return '<span class="forwp-seo-index-sent" title="' . esc_attr( $last['message'] ) . '">' . esc_html( $date ) . '</span>';
		}
		return '<span class="forwp-seo-index-sent forwp-seo-index-sent--bad" title="' . esc_attr( $last['message'] ) . '">✗ ' . esc_html( $date ) . '</span>';
	}

	/** "Last crawl" slot for Bing, from the last Bing → Status answer. */
	public static function bing_crawl_html( int $post_id ): string {
		$info = $post_id > 0 ? get_post_meta( $post_id, self::META_BING, true ) : '';
		if ( ! is_array( $info ) || empty( $info['crawled'] ) ) {
			return '—';
		}
		return esc_html( wp_date( 'd.m.Y H:i', (int) $info['crawled'] ) );
	}

	public static function indexnow_crawl_html(): string {
		return '<span title="' . esc_attr__( 'Coming soon: bot visits from the server logs', '4wp-seo-helper' ) . '">—</span>';
	}

	/**
	 * Bing icon for the Inventory Index column, read from the Bing API answer (GetUrlInfo):
	 * green = crawled with HTTP 200, red = crawled with an error status, grey = not crawled / not checked.
	 */
	public static function bing_marker_html( int $post_id ): string {
		$state = self::bing_state( $post_id );
		return self::engine_icon( 'forwp-seo-bing-marker', $state['tone'], $state['title'] );
	}

	/**
	 * Bing state of one post (tone + plain-text explanation), shared by the Inventory icon and the toolbar.
	 *
	 * @return array{tone: string, title: string}
	 */
	public static function bing_state( int $post_id ): array {
		$info = $post_id > 0 ? get_post_meta( $post_id, self::META_BING, true ) : '';
		$tone = 'na';
		if ( $post_id < 1 ) {
			$title = __( 'Bing: posts only', '4wp-seo-helper' );
		} elseif ( ! Bing::is_ready() ) {
			$title = __( 'Bing: add the API key in 4WP SEO → Index submit', '4wp-seo-helper' );
		} elseif ( ! is_array( $info ) ) {
			$title = __( 'Bing: not checked yet (Bing → Status)', '4wp-seo-helper' );
		} elseif ( empty( $info['crawled'] ) ) {
			$title = __( 'Bing: not crawled yet — not in the Bing index', '4wp-seo-helper' );
			$sent  = self::last_send( $post_id, Settings::PROVIDER_BING );
			if ( null !== $sent && $sent['ok'] ) {
				$tone = 'ok';
				/* translators: %s: date and time */
				$title = sprintf( __( 'Bing: sent %s, waiting for the crawl', '4wp-seo-helper' ), wp_date( 'd.m.Y H:i', $sent['at'] ) );
			}
		} else {
			$tone  = 200 === (int) $info['http'] ? 'good' : 'bad';
			$title = sprintf(
				/* translators: 1: crawl date, 2: HTTP status */
				__( 'Bing: crawled %1$s, HTTP %2$d — can be in the index (Bing API has no index verdict)', '4wp-seo-helper' ),
				wp_date( 'd.m.Y', (int) $info['crawled'] ),
				(int) $info['http']
			);
		}
		if ( is_array( $info ) && ! empty( $info['checked'] ) ) {
			/* translators: %s: date and time */
			$title .= ' · ' . sprintf( __( 'checked %s', '4wp-seo-helper' ), wp_date( 'd.m H:i', (int) $info['checked'] ) );
		}

		return [
			'tone'  => $tone,
			'title' => $title,
		];
	}

	/** IndexNow icon: coming soon — which bots came after the ping, read from the server logs. */
	public static function indexnow_marker_html(): string {
		return self::engine_icon( 'forwp-seo-indexnow-marker', 'soon', __( 'IndexNow: coming soon — which search bots came after the ping (from the server logs)', '4wp-seo-helper' ) );
	}

	private static function engine_icon( string $class, string $tone, string $title ): string {
		$icons = [
			'ok'   => 'dashicons-warning',
			'good' => 'dashicons-yes-alt',
			'bad'  => 'dashicons-dismiss',
			'soon' => 'dashicons-clock',
		];
		return sprintf(
			'<span class="forwp-seo-index-icon forwp-seo-index-icon--%1$s %2$s" title="%3$s" aria-label="%3$s"><span class="dashicons %4$s" aria-hidden="true"></span></span>',
			esc_attr( 'soon' === $tone ? 'na' : $tone ),
			esc_attr( $class ),
			esc_attr( $title ),
			esc_attr( $icons[ $tone ] ?? 'dashicons-minus' )
		);
	}

	public function handle_submit( WP_REST_Request $request ): WP_REST_Response {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return new WP_REST_Response(
				[
					'ok'      => false,
					'message' => __( 'Only published posts can be sent.', '4wp-seo-helper' ),
				],
				400
			);
		}

		$only      = (string) $request->get_param( 'provider' );
		$providers = '' !== $only ? array_values( array_intersect( [ $only ], self::providers() ) ) : self::providers();
		if ( empty( $providers ) ) {
			return new WP_REST_Response(
				[
					'ok'      => false,
					'message' => __( 'Turn this provider on in 4WP SEO → Index submit.', '4wp-seo-helper' ),
				]
			);
		}

		$results  = $this->submit( (string) get_permalink( $post ), $providers, (int) $post->ID, 'manual' );
		$messages = [];
		foreach ( $results as $provider => $result ) {
			$messages[] = ( $result['ok'] ? '✓ ' : '✗ ' ) . $result['message'];
		}

		return new WP_REST_Response(
			[
				'ok'       => in_array( true, wp_list_pluck( $results, 'ok' ), true ),
				'results'  => $results,
				'message'  => implode( ' ', $messages ),
				'quota'    => self::quota_summary(),
				'titles'   => self::button_titles( (int) $post->ID ),
				'slots'    => self::row_slots( (int) $post->ID ),
				'sent'     => self::sent_state( (int) $post->ID ),
			]
		);
	}

	/**
	 * @return array<string, array{used: int, limit: int}>
	 */
	public static function quota_summary(): array {
		$out = [];
		foreach ( self::providers() as $provider ) {
			$out[ $provider ] = [
				'used'  => Quota::used( $provider ),
				'limit' => Quota::limit( $provider ),
			];
		}
		return $out;
	}

	/** Short text for the Inventory button title: last result per provider (or one provider). */
	public static function last_result_text( int $post_id, string $only = '' ): string {
		$log = get_post_meta( $post_id, self::META_LOG, true );
		if ( ! is_array( $log ) || empty( $log ) ) {
			return '';
		}
		$parts = [];
		foreach ( $log as $provider => $row ) {
			if ( '' !== $only && $only !== $provider ) {
				continue;
			}
			$parts[] = self::provider_label( (string) $provider ) . ': ' . ( ! empty( $row['ok'] ) ? '✓' : '✗' ) . ' ' . wp_date( 'd.m H:i', (int) ( $row['at'] ?? 0 ) ) . ( empty( $row['ok'] ) ? ' — ' . (string) ( $row['message'] ?? '' ) : '' );
		}
		return implode( "\n", $parts );
	}

	public static function provider_label( string $provider ): string {
		$labels = [
			Settings::PROVIDER_GOOGLE   => 'Google API',
			Settings::PROVIDER_BING     => 'Bing',
			Settings::PROVIDER_INDEXNOW => 'IndexNow',
		];
		return $labels[ $provider ] ?? ucfirst( $provider );
	}

	/**
	 * Tooltip per send button: what it does + last result.
	 *
	 * @return array<string, string>
	 */
	public static function button_titles( int $post_id ): array {
		$base = [
			Settings::PROVIDER_GOOGLE   => __( 'Send to Google Indexing API', '4wp-seo-helper' ),
			Settings::PROVIDER_BING     => __( 'Send to Bing (URL Submission API)', '4wp-seo-helper' ),
			Settings::PROVIDER_INDEXNOW => __( 'Ping IndexNow: Bing, Yandex, Seznam, Naver and other engines of the protocol (not Google)', '4wp-seo-helper' ),
		];
		$out = [];
		foreach ( $base as $provider => $text ) {
			$last             = self::last_result_text( $post_id, $provider );
			$prefix           = self::is_sent_current( $post_id, $provider ) ? __( 'Already sent, the post has not changed since. Click to send again.', '4wp-seo-helper' ) . "\n" : '';
			$out[ $provider ] = $prefix . $text . ( '' !== $last ? "\n" . __( 'Last:', '4wp-seo-helper' ) . ' ' . $last : '' );
		}
		return $out;
	}
}
