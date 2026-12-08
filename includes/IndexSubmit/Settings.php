<?php
/**
 * 4WP SEO → Index submit: providers (Google, Bing, IndexNow), API keys, daily limits, today's counters and the queue.
 */

namespace Forwp\SeoHelper\IndexSubmit;

use Forwp\SeoHelper\Admin\Menu;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {
	public const PAGE_SLUG       = 'forwp-seo-index-submit';
	public const PROVIDER_GOOGLE = 'google';
	public const PROVIDER_BING   = 'bing';
	public const PROVIDER_INDEXNOW = 'indexnow';

	public const OPTION_BING_KEY      = 'forwp_seo_index_bing_key';
	public const OPTION_BING_SITE     = 'forwp_seo_index_bing_site';
	public const OPTION_BING_QUOTA    = 'forwp_seo_index_bing_quota';
	public const OPTION_BING_QUOTA_AT = 'forwp_seo_index_bing_quota_at';

	private const NONCE = 'forwp_seo_index_submit_settings';

	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', [ $this, 'register_page' ], 30 );
		add_action( 'admin_init', [ $this, 'handle_post' ] );
	}

	public static function enabled_option( string $provider ): string {
		return 'forwp_seo_index_' . $provider . '_enabled';
	}

	public static function auto_option( string $provider ): string {
		return 'forwp_seo_index_' . $provider . '_auto';
	}

	public static function limit_option( string $provider ): string {
		return 'forwp_seo_index_' . $provider . '_limit';
	}

	public static function page_url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	public function register_page(): void {
		add_submenu_page(
			Menu::PAGE_SLUG,
			__( 'Index submit', '4wp-seo-helper' ),
			__( 'Index submit', '4wp-seo-helper' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render' ]
		);
	}

	public function handle_post(): void {
		if ( ! isset( $_POST['forwp_seo_index_submit_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( (string) $_POST['forwp_seo_index_submit_action'] ) );
		$notice = 'saved';

		if ( 'save' === $action ) {
			foreach ( Module::all_providers() as $provider ) {
				update_option( self::enabled_option( $provider ), empty( $_POST[ 'enabled_' . $provider ] ) ? '0' : '1', false );
				update_option( self::auto_option( $provider ), empty( $_POST[ 'auto_' . $provider ] ) ? '0' : '1', false );
				$limit = absint( wp_unslash( (string) ( $_POST[ 'limit_' . $provider ] ?? Quota::DEFAULT_LIMIT ) ) );
				update_option( self::limit_option( $provider ), max( 1, min( $limit, Quota::max_limit( $provider ) ) ), false );
			}

			$key = sanitize_text_field( wp_unslash( (string) ( $_POST['bing_key'] ?? '' ) ) );
			if ( '' !== $key && false === strpos( $key, '•' ) ) {
				update_option( self::OPTION_BING_KEY, $key, false );
			}
			if ( ! empty( $_POST['bing_key_clear'] ) ) {
				delete_option( self::OPTION_BING_KEY );
			}
			$site = esc_url_raw( wp_unslash( (string) ( $_POST['bing_site'] ?? '' ) ), [ 'http', 'https' ] );
			update_option( self::OPTION_BING_SITE, untrailingslashit( $site ), false );
		} elseif ( 'bing_quota' === $action ) {
			$result = Bing::refresh_quota();
			set_transient( 'forwp_seo_index_submit_msg', $result['message'], 60 );
			$notice = $result['ok'] ? 'quota' : 'error';
		}

		wp_safe_redirect( add_query_arg( 'notice', $notice, self::page_url() ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice  = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$message = (string) get_transient( 'forwp_seo_index_submit_msg' );
		$bingkey = (string) get_option( self::OPTION_BING_KEY, '' );
		$queue   = Module::queue();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Index submit', '4wp-seo-helper' ); ?></h1>
			<p><?php esc_html_e( 'Send page URLs to Google, Bing and IndexNow: by hand with the buttons in the SEO Inventory "Index actions" column, or automatically when a post is published or updated (hourly queue). The daily limit can be at most 75% of the provider quota.', '4wp-seo-helper' ); ?></p>

			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved.', '4wp-seo-helper' ); ?></p></div>
			<?php elseif ( '' !== $notice && '' !== $message ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $message ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! Module::is_production() ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					/* translators: %s: environment type */
					echo esc_html( sprintf( __( 'Environment is "%s": nothing is sent from here (production only).', '4wp-seo-helper' ), wp_get_environment_type() ) );
					?>
				</p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="forwp_seo_index_submit_action" value="save" />

				<h2><?php esc_html_e( 'Google — Indexing API', '4wp-seo-helper' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Uses the Google account connected in Search Console settings. After this update reconnect Google once to grant the "indexing" permission; the account must be an owner of the property. Google officially supports this API for job postings and live-stream videos only — results for other pages are not guaranteed.', '4wp-seo-helper' ); ?>
					<?php echo Google::is_ready() ? ' ✓ ' . esc_html__( 'Google connected.', '4wp-seo-helper' ) : ' ✗ ' . esc_html__( 'Google not connected.', '4wp-seo-helper' ); ?>
				</p>
				<?php $this->provider_rows( self::PROVIDER_GOOGLE ); ?>

				<h2><?php esc_html_e( 'Bing — URL Submission API', '4wp-seo-helper' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Bing Webmaster Tools → Settings → API access → API key. URLs go to Bing only (not IndexNow, which shares them with every participating engine). Yahoo, DuckDuckGo and ChatGPT search use the Bing index.', '4wp-seo-helper' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="forwp-seo-bing-key"><?php esc_html_e( 'API key', '4wp-seo-helper' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="forwp-seo-bing-key" name="bing_key" autocomplete="off" placeholder="<?php echo '' !== $bingkey ? esc_attr( '•••••••• ' . substr( $bingkey, -4 ) ) : ''; ?>" value="" />
							<?php if ( '' !== $bingkey ) : ?>
								<label><input type="checkbox" name="bing_key_clear" value="1" /> <?php esc_html_e( 'Remove key', '4wp-seo-helper' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="forwp-seo-bing-site"><?php esc_html_e( 'Site URL in Bing', '4wp-seo-helper' ); ?></label></th>
						<td><input type="url" class="regular-text" id="forwp-seo-bing-site" name="bing_site" value="<?php echo esc_attr( (string) get_option( self::OPTION_BING_SITE, '' ) ); ?>" placeholder="<?php echo esc_attr( Bing::site_url() ); ?>" /></td>
					</tr>
				</table>
				<?php $this->provider_rows( self::PROVIDER_BING ); ?>

				<h2><?php esc_html_e( 'IndexNow — all engines of the protocol', '4wp-seo-helper' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'One ping shared by Bing, Yandex, Seznam, Naver, Yep and other IndexNow engines (Google does not take part). No account needed: the site key is created automatically and served as a text file at the site root.', '4wp-seo-helper' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Key file', '4wp-seo-helper' ); ?></th>
						<td><a href="<?php echo esc_url( IndexNow::key_url() ); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html( IndexNow::key_url() ); ?></code></a></td>
					</tr>
				</table>
				<?php $this->provider_rows( self::PROVIDER_INDEXNOW ); ?>

				<?php submit_button( __( 'Save', '4wp-seo-helper' ) ); ?>
			</form>

			<?php if ( Bing::is_ready() ) : ?>
				<form method="post">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="forwp_seo_index_submit_action" value="bing_quota" />
					<?php submit_button( __( 'Read Bing quota', '4wp-seo-helper' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Auto queue', '4wp-seo-helper' ); ?></h2>
			<p>
				<?php
				/* translators: %d: number of posts */
				echo esc_html( sprintf( _n( '%d post waiting.', '%d posts waiting.', count( $queue ), '4wp-seo-helper' ), count( $queue ) ) );
				$next = wp_next_scheduled( Module::CRON_HOOK );
				if ( $next ) {
					echo ' ' . esc_html( sprintf( /* translators: %s: date and time */ __( 'Next run: %s.', '4wp-seo-helper' ), wp_date( 'd.m.Y H:i', $next ) ) );
				}
				?>
			</p>
			<?php if ( $queue ) : ?>
				<ul>
					<?php foreach ( array_slice( $queue, 0, 20, true ) as $post_id => $providers ) : ?>
						<li><a href="<?php echo esc_url( (string) get_edit_post_link( (int) $post_id ) ); ?>"><?php echo esc_html( get_the_title( (int) $post_id ) ); ?></a> — <?php echo esc_html( implode( ', ', array_map( 'ucfirst', (array) $providers ) ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	private function provider_rows( string $provider ): void {
		$max = Quota::max_limit( $provider );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Send', '4wp-seo-helper' ); ?></th>
				<td>
					<label><input type="checkbox" name="enabled_<?php echo esc_attr( $provider ); ?>" value="1" <?php checked( '1', (string) get_option( self::enabled_option( $provider ), '0' ) ); ?> /> <?php esc_html_e( 'On (button in SEO Inventory)', '4wp-seo-helper' ); ?></label><br />
					<label><input type="checkbox" name="auto_<?php echo esc_attr( $provider ); ?>" value="1" <?php checked( '1', (string) get_option( self::auto_option( $provider ), '0' ) ); ?> /> <?php esc_html_e( 'Automatically on publish and update', '4wp-seo-helper' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="forwp-seo-limit-<?php echo esc_attr( $provider ); ?>"><?php esc_html_e( 'Daily limit', '4wp-seo-helper' ); ?></label></th>
				<td>
					<input type="number" min="1" max="<?php echo esc_attr( (string) $max ); ?>" id="forwp-seo-limit-<?php echo esc_attr( $provider ); ?>" name="limit_<?php echo esc_attr( $provider ); ?>" value="<?php echo esc_attr( (string) Quota::limit( $provider ) ); ?>" class="small-text" />
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: used today, 2: limit, 3: max limit, 4: provider quota */
							__( 'Today: %1$d / %2$d. Max %3$d (75%% of the %4$d quota).', '4wp-seo-helper' ),
							Quota::used( $provider ),
							Quota::limit( $provider ),
							$max,
							Quota::provider_quota( $provider )
						)
					);
					?>
				</td>
			</tr>
		</table>
		<?php
	}
}
