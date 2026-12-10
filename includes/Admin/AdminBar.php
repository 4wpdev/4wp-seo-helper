<?php
/**
 * Frontend toolbar: clear page SEO status + actions (no upsells).
 */

namespace Forwp\SeoHelper\Admin;

use Forwp\SeoHelper\Gsc\Admin as GscAdmin;
use Forwp\SeoHelper\Gsc\Indexing;
use Forwp\SeoHelper\Gsc\Module as GscModule;
use Forwp\SeoHelper\IndexSubmit\Bing;
use Forwp\SeoHelper\IndexSubmit\Module as IndexSubmit;
use Forwp\SeoHelper\IndexSubmit\Settings as IndexSettings;
use Forwp\SeoHelper\Positions\Repository as PositionsRepository;
use Forwp\SeoHelper\Positions\Schema as PositionsSchema;
use Forwp\SeoHelper\Positions\SerperLocales;
use Forwp\SeoHelper\SeoMeta\FocusKeyphrases;
use Forwp\SeoHelper\SeoMeta\Registry as SeoMetaRegistry;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminBar {
	public const NODE_ID = 'forwp-seo-admin-bar';

	public static function boot(): void {
		add_action( 'admin_bar_menu', [ self::class, 'register' ], 95 );
		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'rest_api_init', [ self::class, 'register_rest_routes' ] );
	}

	private static function asset_version( string $rel ): string {
		$mtime = @filemtime( FORWP_SEO_HELPER_PATH . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return FORWP_SEO_HELPER_VERSION . ( $mtime ? '.' . $mtime : '' );
	}

	public static function enqueue_assets(): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_enqueue_style(
			'forwp-seo-admin-bar',
			FORWP_SEO_HELPER_URL . 'assets/css/admin-bar.css',
			[],
			self::asset_version( 'assets/css/admin-bar.css' )
		);

		$post_id = self::current_post_id();
		if ( $post_id <= 0 ) {
			return;
		}

		wp_enqueue_script(
			'forwp-seo-admin-bar',
			FORWP_SEO_HELPER_URL . 'assets/js/admin-bar.js',
			[],
			self::asset_version( 'assets/js/admin-bar.js' ),
			true
		);

		wp_localize_script(
			'forwp-seo-admin-bar',
			'forwpSeoAdminBar',
			[
				'postId'   => $post_id,
				'restRoot' => rest_url( 'forwp-seo/v1/' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'i18n'     => [
					'error'   => __( 'Request failed.', '4wp-seo-helper' ),
					'updated' => __( 'Status updated.', '4wp-seo-helper' ),
				],
			]
		);
	}

	public static function register_rest_routes(): void {
		register_rest_route(
			'forwp-seo/v1',
			'/admin-bar/engines',
			[
				'methods'             => 'GET',
				'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
					$post_id = (int) $request->get_param( 'post_id' );
					return new WP_REST_Response( [ 'html' => get_post( $post_id ) ? self::engines_html( $post_id ) : '' ] );
				},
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

	public static function register( \WP_Admin_Bar $wp_admin_bar ): void {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$post_id  = self::current_post_id();
		$seo      = $post_id > 0 ? self::seo_payload( $post_id ) : null;
		$has_menu = ( $post_id > 0 && is_array( $seo ) ) || GscModule::get_instance()->is_enabled();

		$wp_admin_bar->add_node(
			[
				'id'    => self::NODE_ID,
				'href'  => admin_url( 'admin.php?page=' . Menu::INVENTORY_PAGE_SLUG . '&view=inventory' ),
				'title' => self::root_title( $seo ),
				'meta'  => [
					'class' => ( $has_menu ? 'menupop ' : '' ) . 'forwp-seo-admin-bar-root',
					'title' => __( '4WP SEO — all URLs in SEO Inventory', '4wp-seo-helper' ),
				],
			]
		);

		if ( $post_id > 0 && is_array( $seo ) ) {
			self::add_post_items( $wp_admin_bar, $post_id, $seo );
			return;
		}

		if ( GscModule::get_instance()->is_enabled() ) {
			$wp_admin_bar->add_node(
				[
					'parent' => self::NODE_ID,
					'id'     => self::NODE_ID . '-gsc-home',
					'title'  => self::action_row( __( 'Search Console', '4wp-seo-helper' ) ),
					'href'   => admin_url( 'admin.php?page=' . Menu::GSC_PAGE_SLUG ),
					'meta'   => [
						'class' => 'forwp-seo-ab-node forwp-seo-ab-node--action',
					],
				]
			);
		}
	}

	/**
	 * @param array<string, mixed> $seo SEO payload.
	 */
	private static function add_post_items( \WP_Admin_Bar $wp_admin_bar, int $post_id, array $seo ): void {
		$title = get_the_title( $post_id );
		if ( '' === $title ) {
			$title = '#' . $post_id;
		}

		$wp_admin_bar->add_node(
			[
				'parent' => self::NODE_ID,
				'id'     => self::NODE_ID . '-heading',
				'title'  => '<span class="forwp-seo-ab-heading">' . esc_html( wp_html_excerpt( $title, 48, '…' ) ) . '</span>',
				'href'   => InventoryPage::url_for_post( $post_id ),
				'meta'   => [
					'class' => 'forwp-seo-ab-node forwp-seo-ab-node--heading',
					'title' => __( 'Find this URL in SEO Inventory', '4wp-seo-helper' ),
				],
			]
		);

		$seo_status = self::seo_status( $seo );
		$wp_admin_bar->add_node(
			[
				'parent' => self::NODE_ID,
				'id'     => self::NODE_ID . '-seo',
				'title'  => self::status_row( __( 'SEO', '4wp-seo-helper' ), $seo_status['label'], $seo_status['tone'], $seo_status['hint'] )
					. self::focus_html( $seo ),
				'href'   => false,
				'meta'   => [
					'class' => 'forwp-seo-ab-node forwp-seo-ab-node--status',
				],
			]
		);

		$wp_admin_bar->add_node(
			[
				'parent' => self::NODE_ID,
				'id'     => self::NODE_ID . '-index',
				'title'  => self::engines_html( $post_id ),
				'href'   => false,
				'meta'   => [
					'class' => 'forwp-seo-ab-node forwp-seo-ab-node--engines',
				],
			]
		);
	}

	/**
	 * Index block: one compact row per engine — status badge, bot/send dates, action buttons.
	 */
	public static function engines_html( int $post_id ): string {
		$post = get_post( $post_id );
		$html = '<span class="forwp-seo-ab-engines" data-post-id="' . esc_attr( (string) $post_id ) . '">';

		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return $html . '<span class="forwp-seo-ab-engine-meta">' . esc_html__( 'Publish the page to send it to the index.', '4wp-seo-helper' ) . '</span></span>';
		}

		$html .= self::google_row( $post_id );
		$html .= self::bing_row( $post_id );
		$html .= self::indexnow_row( $post_id );

		return $html . '<span class="forwp-seo-ab-note" hidden></span></span>';
	}

	private static function google_row( int $post_id ): string {
		$gsc     = GscModule::get_instance()->is_enabled() && GscAdmin::get_instance()->is_connected();
		$api     = IndexSubmit::is_enabled( IndexSettings::PROVIDER_GOOGLE );
		$no_gsc  = __( 'Connect Google in 4WP SEO → Settings → Search Console', '4wp-seo-helper' );
		$fields  = Indexing::inventory_fields( $post_id );
		$status  = self::index_status( $post_id );

		$meta = [];
		if ( '' !== $fields['gsc_last_crawl'] ) {
			$meta[] = self::meta_item( __( 'Bot', '4wp-seo-helper' ), self::short_time( (int) strtotime( $fields['gsc_last_crawl'] ) ), __( 'Googlebot last crawl', '4wp-seo-helper' ) );
		}
		if ( $fields['gsc_index_requested_at'] > 0 ) {
			$meta[] = self::meta_item( __( 'Console', '4wp-seo-helper' ), self::short_time( $fields['gsc_index_requested_at'] ), __( 'Opened in Search Console to request indexing', '4wp-seo-helper' ) );
		}
		$meta[] = self::send_meta( $post_id, IndexSettings::PROVIDER_GOOGLE, 'API' );

		$buttons = self::button( 'google-status', __( 'Status', '4wp-seo-helper' ), $gsc ? __( 'Check the index status now (URL Inspection API)', '4wp-seo-helper' ) : $no_gsc, $gsc )
			. self::button( 'google-console', __( 'Console', '4wp-seo-helper' ), $gsc ? __( 'Open URL Inspection in Search Console and click Request indexing there', '4wp-seo-helper' ) : $no_gsc, $gsc )
			. self::button( 'google-api', 'API', $api ? self::submit_title( $post_id, IndexSettings::PROVIDER_GOOGLE ) : self::off_title(), $api, IndexSubmit::is_sent_current( $post_id, IndexSettings::PROVIDER_GOOGLE ) );

		return self::engine_row( 'google', 'Google', $status['label'], $status['tone'], $status['hint'], $buttons, $meta );
	}

	private static function bing_row( int $post_id ): string {
		$ready  = Bing::is_ready();
		$submit = IndexSubmit::is_enabled( IndexSettings::PROVIDER_BING );
		$info   = get_post_meta( $post_id, IndexSubmit::META_BING, true );
		$sent   = IndexSubmit::last_send( $post_id, IndexSettings::PROVIDER_BING );

		if ( ! $ready ) {
			$label = __( 'No API key', '4wp-seo-helper' );
			$tone  = 'na';
		} elseif ( ! is_array( $info ) ) {
			$label = __( 'Not checked', '4wp-seo-helper' );
			$tone  = 'na';
		} elseif ( empty( $info['crawled'] ) ) {
			$waiting = null !== $sent && $sent['ok'];
			$label   = $waiting ? __( 'Waiting for crawl', '4wp-seo-helper' ) : __( 'Not crawled', '4wp-seo-helper' );
			$tone    = $waiting ? 'ok' : 'na';
		} elseif ( 200 === (int) $info['http'] ) {
			$label = __( 'Crawled', '4wp-seo-helper' );
			$tone  = 'good';
		} else {
			/* translators: %d: HTTP status */
			$label = sprintf( __( 'HTTP %d', '4wp-seo-helper' ), (int) $info['http'] );
			$tone  = 'bad';
		}
		$hint = IndexSubmit::bing_state( $post_id )['title'];

		$meta = [];
		if ( is_array( $info ) && ! empty( $info['crawled'] ) ) {
			$meta[] = self::meta_item( __( 'Bot', '4wp-seo-helper' ), self::short_time( (int) $info['crawled'] ), __( 'Bingbot last crawl', '4wp-seo-helper' ) );
		}
		$meta[] = self::send_meta( $post_id, IndexSettings::PROVIDER_BING, __( 'Sent', '4wp-seo-helper' ) );

		$buttons = self::button( 'bing-status', __( 'Status', '4wp-seo-helper' ), $ready ? __( 'Check crawl data in Bing Webmaster (URL info)', '4wp-seo-helper' ) : __( 'Add the Bing API key in 4WP SEO → Index submit', '4wp-seo-helper' ), $ready )
			. self::button( 'bing-submit', __( 'Submit', '4wp-seo-helper' ), $submit ? self::submit_title( $post_id, IndexSettings::PROVIDER_BING ) : self::off_title(), $submit, IndexSubmit::is_sent_current( $post_id, IndexSettings::PROVIDER_BING ) );

		return self::engine_row( 'bing', 'Bing', $label, $tone, $hint, $buttons, $meta );
	}

	private static function indexnow_row( int $post_id ): string {
		$on   = IndexSubmit::is_enabled( IndexSettings::PROVIDER_INDEXNOW );
		$sent = IndexSubmit::last_send( $post_id, IndexSettings::PROVIDER_INDEXNOW );

		if ( null === $sent || $sent['at'] < 1 ) {
			$label = __( 'Not pinged', '4wp-seo-helper' );
			$tone  = 'na';
		} elseif ( $sent['ok'] ) {
			$label = __( 'Pinged', '4wp-seo-helper' );
			$tone  = 'good';
		} else {
			$label = __( 'Ping failed', '4wp-seo-helper' );
			$tone  = 'bad';
		}

		$buttons = self::button( 'indexnow', __( 'Ping', '4wp-seo-helper' ), $on ? self::submit_title( $post_id, IndexSettings::PROVIDER_INDEXNOW ) : self::off_title(), $on, IndexSubmit::is_sent_current( $post_id, IndexSettings::PROVIDER_INDEXNOW ) );

		return self::engine_row(
			'indexnow',
			'IndexNow',
			$label,
			$tone,
			null !== $sent ? $sent['message'] : __( 'Bing, Yandex, Seznam, Naver and other engines of the protocol (not Google)', '4wp-seo-helper' ),
			$buttons,
			[ self::send_meta( $post_id, IndexSettings::PROVIDER_INDEXNOW, __( 'Sent', '4wp-seo-helper' ) ) ],
			'<span class="forwp-seo-ab-soon" title="' . esc_attr__( 'Planned: which search bots visited this URL, read from the server access logs of this account', '4wp-seo-helper' ) . '">'
				. esc_html__( 'Coming soon: Server agents log', '4wp-seo-helper' ) . '</span>'
		);
	}

	/**
	 * @param list<string> $meta  Meta items (HTML).
	 * @param string       $aside Right-aligned note (HTML).
	 */
	private static function engine_row( string $engine, string $name, string $label, string $tone, string $hint, string $buttons, array $meta, string $aside = '' ): string {
		$meta = array_filter( $meta );
		return '<span class="forwp-seo-ab-engine forwp-seo-ab-engine--' . esc_attr( $engine ) . '">'
			. '<span class="forwp-seo-ab-engine-head">'
			. '<span class="forwp-seo-ab-engine-name">' . esc_html( $name ) . '</span>'
			. '<span class="forwp-seo-ab-badge forwp-seo-ab-badge--' . esc_attr( $tone ) . '" title="' . esc_attr( $hint ) . '">' . esc_html( wp_html_excerpt( $label, 26, '…' ) ) . '</span>'
			. '<span class="forwp-seo-ab-btns">' . $buttons . '</span>'
			. '</span>'
			. ( $meta || '' !== $aside ? '<span class="forwp-seo-ab-engine-meta"><span class="forwp-seo-ab-meta-items">' . implode( '<span class="forwp-seo-ab-sep">·</span>', $meta ) . '</span>' . $aside . '</span>' : '' )
			. '</span>';
	}

	private static function button( string $action, string $label, string $title, bool $enabled, bool $sent = false ): string {
		return '<button type="button" class="forwp-seo-ab-btn' . ( $sent ? ' is-sent' : '' ) . '" data-action="' . esc_attr( $action ) . '"'
			. ' title="' . esc_attr( $title ) . '"' . ( $enabled ? '' : ' disabled' ) . '>' . esc_html( $label ) . '</button>';
	}

	private static function meta_item( string $label, string $value, string $title ): string {
		return '<span class="forwp-seo-ab-meta-item" title="' . esc_attr( $title ) . '">' . esc_html( $label ) . ' <b>' . esc_html( $value ) . '</b></span>';
	}

	private static function send_meta( int $post_id, string $provider, string $label ): string {
		$last = IndexSubmit::last_send( $post_id, $provider );
		if ( null === $last || $last['at'] < 1 ) {
			return '';
		}
		return '<span class="forwp-seo-ab-meta-item' . ( $last['ok'] ? '' : ' is-bad' ) . '" title="' . esc_attr( $last['message'] ) . '">'
			. esc_html( $label ) . ' <b>' . ( $last['ok'] ? '' : '✗ ' ) . esc_html( self::short_time( $last['at'] ) ) . '</b></span>';
	}

	private static function submit_title( int $post_id, string $provider ): string {
		return IndexSubmit::button_titles( $post_id )[ $provider ] ?? '';
	}

	private static function off_title(): string {
		return __( 'Turn this provider on in 4WP SEO → Index submit', '4wp-seo-helper' );
	}

	private static function short_time( int $ts ): string {
		if ( $ts < 1 ) {
			return '—';
		}
		$formatted = wp_date( 'd.m H:i', $ts );
		return is_string( $formatted ) ? $formatted : '—';
	}

	/**
	 * @param array<string, mixed>|null $seo SEO payload.
	 */
	private static function root_title( ?array $seo ): string {
		$tone  = 'na';
		$label = __( '4WP SEO', '4wp-seo-helper' );

		if ( is_array( $seo ) ) {
			$status = self::seo_status( $seo );
			$tone   = $status['tone'];
			$label  = '4WP SEO';
		}

		return '<span class="ab-icon dashicons dashicons-chart-line" aria-hidden="true"></span>'
			. '<span class="forwp-seo-ab-root-text">' . esc_html( $label ) . '</span>'
			. '<span class="forwp-seo-ab-pill forwp-seo-ab-pill--' . esc_attr( $tone ) . '" aria-hidden="true"></span>'
			. '<span class="screen-reader-text">' . esc_html__( '4WP SEO page status', '4wp-seo-helper' ) . '</span>';
	}

	/**
	 * @param array<string, mixed> $seo SEO payload.
	 * @return array{label:string,tone:string,hint:string}
	 */
	private static function seo_status( array $seo ): array {
		if ( ! empty( $seo['noFocus'] ) ) {
			return [
				'label' => __( 'Needs focus', '4wp-seo-helper' ),
				'tone'  => 'na',
				'hint'  => __( 'Set a focus keyphrase to get an SEO score', '4wp-seo-helper' ),
			];
		}

		$score = $seo['seo'] ?? null;
		if ( null === $score || '' === $score ) {
			return [
				'label' => __( 'No score yet', '4wp-seo-helper' ),
				'tone'  => 'na',
				'hint'  => __( 'SEO score is not available for this page', '4wp-seo-helper' ),
			];
		}

		$n = (int) $score;
		if ( $n >= 71 ) {
			return [
				'label' => sprintf(
					/* translators: %d: SEO score 0–100 */
					__( 'Good (%d)', '4wp-seo-helper' ),
					$n
				),
				'tone'  => 'good',
				'hint'  => __( 'SEO score looks healthy', '4wp-seo-helper' ),
			];
		}
		if ( $n >= 41 ) {
			return [
				'label' => sprintf(
					/* translators: %d: SEO score 0–100 */
					__( 'OK (%d)', '4wp-seo-helper' ),
					$n
				),
				'tone'  => 'ok',
				'hint'  => __( 'SEO score could be improved', '4wp-seo-helper' ),
			];
		}

		return [
			'label' => sprintf(
				/* translators: %d: SEO score 0–100 */
				__( 'Needs work (%d)', '4wp-seo-helper' ),
				$n
			),
			'tone'  => 'bad',
			'hint'  => __( 'SEO score needs attention', '4wp-seo-helper' ),
		];
	}

	/**
	 * Focus keyphrases: one row per phrase (first = primary), with the last Rank Tracker position per country · language.
	 *
	 * @param array<string, mixed> $seo SEO payload.
	 */
	private static function focus_html( array $seo ): string {
		$phrases = array_values( array_filter( (array) ( $seo['phrases'] ?? [] ), 'strlen' ) );
		if ( empty( $phrases ) ) {
			$focus = self::focus_status( $seo );
			return self::status_row( __( 'Focus', '4wp-seo-helper' ), $focus['label'], $focus['tone'], $focus['hint'] );
		}

		$tracked = self::tracked_map();
		$html    = '';
		foreach ( $phrases as $i => $phrase ) {
			$chips = '';
			foreach ( $tracked[ FocusKeyphrases::normalize_key( $phrase ) ] ?? [] as $entry ) {
				$chips .= self::position_chip( $entry );
			}
			if ( '' === $chips ) {
				$chips = '<span class="forwp-seo-ab-pos forwp-seo-ab-pos--na" title="' . esc_attr__( 'Not in Rank Tracker', '4wp-seo-helper' ) . '">—</span>';
			}

			$html .= '<span class="forwp-seo-ab-row forwp-seo-ab-row--focus">'
				. '<span class="forwp-seo-ab-label">' . ( 0 === $i ? esc_html__( 'Focus', '4wp-seo-helper' ) : '' ) . '</span>'
				. '<span class="forwp-seo-ab-kw' . ( 0 === $i ? ' is-primary' : '' ) . '" title="' . esc_attr( $phrase ) . '">' . esc_html( $phrase ) . '</span>'
				. '<span class="forwp-seo-ab-positions">' . $chips . '</span>'
				. '</span>';
		}

		return $html;
	}

	/**
	 * Rank Tracker queries grouped by normalized phrase (one lookup per request).
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function tracked_map(): array {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map = [];
		if ( ! class_exists( PositionsSchema::class ) || ! PositionsSchema::tables_exist() ) {
			return $map;
		}
		foreach ( PositionsRepository::list_tracked() as $row ) {
			$key = FocusKeyphrases::normalize_key( (string) $row['query_text'] );
			if ( '' !== $key ) {
				$map[ $key ][] = $row;
			}
		}
		return $map;
	}

	/**
	 * @param array<string, mixed> $entry Row from PositionsRepository::list_tracked().
	 */
	private static function position_chip( array $entry ): string {
		$gl  = SerperLocales::normalize_gl( (string) $entry['gl'] );
		$hl  = SerperLocales::normalize_hl( (string) $entry['hl'] );
		$pos = $entry['site_position'] ?? null;

		if ( '' === (string) ( $entry['checked_at'] ?? '' ) ) {
			$rank = '?';
			$tone = 'na';
			$note = __( 'not checked yet', '4wp-seo-helper' );
		} elseif ( is_int( $pos ) && $pos > 0 ) {
			$rank = '#' . $pos;
			$tone = $pos <= 3 ? 'good' : ( $pos <= 10 ? 'ok' : 'bad' );
			/* translators: %s: date and time */
			$note = sprintf( __( 'checked %s', '4wp-seo-helper' ), self::short_time( (int) strtotime( (string) $entry['checked_at'] ) ) );
		} else {
			$rank = '—';
			$tone = 'bad';
			/* translators: %s: date and time */
			$note = sprintf( __( 'not in results, checked %s', '4wp-seo-helper' ), self::short_time( (int) strtotime( (string) $entry['checked_at'] ) ) );
		}

		$title = sprintf(
			/* translators: 1: country, 2: language, 3: status note */
			__( 'Rank Tracker: %1$s, %2$s — %3$s', '4wp-seo-helper' ),
			SerperLocales::country_label( $gl ),
			SerperLocales::language_label( $hl ),
			$note
		);

		return '<span class="forwp-seo-ab-pos forwp-seo-ab-pos--' . esc_attr( $tone ) . '" title="' . esc_attr( $title ) . '">'
			. '<span class="forwp-seo-ab-pos-gl">' . esc_html( strtoupper( $gl ) ) . '</span> ' . esc_html( $rank ) . '</span>';
	}

	/**
	 * @param array<string, mixed> $seo SEO payload.
	 * @return array{label:string,tone:string,hint:string}
	 */
	private static function focus_status( array $seo ): array {
		$phrase = trim( (string) ( $seo['focus'] ?? '' ) );
		if ( '' === $phrase || ! empty( $seo['noFocus'] ) ) {
			return [
				'label' => __( 'Not set', '4wp-seo-helper' ),
				'tone'  => 'bad',
				'hint'  => __( 'No focus keyphrase on this page', '4wp-seo-helper' ),
			];
		}

		return [
			'label' => wp_html_excerpt( $phrase, 28, '…' ),
			'tone'  => 'good',
			'hint'  => $phrase,
		];
	}

	/**
	 * @return array{label:string,tone:string,hint:string}
	 */
	private static function index_status( int $post_id ): array {
		$fields   = Indexing::inventory_fields( $post_id );
		$coverage = (string) ( $fields['gsc_coverage'] ?? '' );
		$crawl    = (string) ( $fields['gsc_last_crawl'] ?? '' );

		if ( '' !== $coverage ) {
			$tone = self::gsc_tone( $coverage );
			return [
				'label' => wp_html_excerpt( $coverage, 28, '…' ),
				'tone'  => $tone,
				'hint'  => $coverage,
			];
		}

		if ( '' !== $crawl ) {
			$formatted = self::format_time( $crawl );
			return [
				'label' => $formatted,
				'tone'  => 'ok',
				'hint'  => sprintf(
					/* translators: %s: last crawl datetime */
					__( 'Google last crawled this URL on %s', '4wp-seo-helper' ),
					$formatted
				),
			];
		}

		$requested = (int) ( $fields['gsc_index_requested_at'] ?? 0 );
		if ( $requested > 0 ) {
			$formatted = wp_date( 'd.m.Y H:i', $requested );
			return [
				'label' => __( 'Requested', '4wp-seo-helper' ),
				'tone'  => 'ok',
				'hint'  => sprintf(
					/* translators: %s: datetime when indexing was requested */
					__( 'Indexing requested %s — waiting for crawl', '4wp-seo-helper' ),
					is_string( $formatted ) ? $formatted : ''
				),
			];
		}

		return [
			'label' => __( 'Not crawled yet', '4wp-seo-helper' ),
			'tone'  => 'na',
			'hint'  => __( 'No crawl or index request recorded for this URL', '4wp-seo-helper' ),
		];
	}

	private static function status_row( string $label, string $value, string $tone, string $hint = '' ): string {
		return '<span class="forwp-seo-ab-row forwp-seo-ab-row--status" title="' . esc_attr( $hint ) . '">'
			. '<span class="forwp-seo-ab-label">' . esc_html( $label ) . '</span>'
			. '<span class="forwp-seo-ab-badge forwp-seo-ab-badge--' . esc_attr( $tone ) . '">' . esc_html( $value ) . '</span>'
			. '</span>';
	}

	private static function action_row( string $label ): string {
		return '<span class="forwp-seo-ab-row forwp-seo-ab-row--action">'
			. '<span class="forwp-seo-ab-action-label">' . esc_html( $label ) . '</span>'
			. '</span>';
	}

	private static function format_time( string $iso ): string {
		$ts = strtotime( $iso );
		if ( false === $ts ) {
			return $iso;
		}

		$formatted = wp_date( 'd.m.Y H:i', $ts );
		return is_string( $formatted ) ? $formatted : $iso;
	}

	private static function gsc_tone( string $coverage ): string {
		if ( '' === $coverage ) {
			return 'na';
		}
		if ( preg_match( '/indexed/i', $coverage ) && ! preg_match( '/not indexed|excluded/i', $coverage ) ) {
			return 'good';
		}
		if ( preg_match( '/not indexed|excluded|error/i', $coverage ) ) {
			return 'bad';
		}

		return 'ok';
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function seo_payload( int $post_id ): array {
		$adapter = SeoMetaRegistry::get_active();
		$scores  = $adapter->read_scores( $post_id );
		$meta    = $adapter->read( $post_id );

		return [
			'seo'     => $scores['seo'] ?? null,
			'noFocus' => (bool) ( $scores['no_focus'] ?? false ),
			'focus'   => (string) ( $meta['focus_keyword'] ?? '' ),
			'phrases' => FocusKeyphrases::read_for_post( $post_id, (string) ( $meta['focus_keyword'] ?? '' ) ),
		];
	}

	private static function current_post_id(): int {
		if ( is_admin() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin bar identifies the post being edited.
			$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
			return $post_id > 0 ? $post_id : 0;
		}

		if ( is_singular() ) {
			return (int) get_queried_object_id();
		}

		return 0;
	}
}
