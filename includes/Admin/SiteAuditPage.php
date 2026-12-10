<?php
/**
 * Site Audit admin: 0 Settings · 1 Overview · 2 Meta data · 3 Broken links · 4 All issues.
 */

namespace Forwp\SeoHelper\Admin;

use Forwp\SeoHelper\SiteAudit\IssueCatalog;
use Forwp\SeoHelper\SiteAudit\LinkState;
use Forwp\SeoHelper\SiteAudit\Providers\Ahrefs\ApiClient;
use Forwp\SeoHelper\SiteAudit\Providers\Ahrefs\Provider as AhrefsProvider;
use Forwp\SeoHelper\SiteAudit\Providers\Gsc\Provider as GscProvider;
use Forwp\SeoHelper\SiteAudit\Providers\Registry;
use Forwp\SeoHelper\SiteAudit\Repository;
use Forwp\SeoHelper\SiteAudit\Settings;
use Forwp\SeoHelper\SiteAudit\UrlResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- GET is read-only view state.

final class SiteAuditPage {
	public const SLUG = 'forwp-seo-site-audit';

	private const NONCE      = 'forwp_site_audit';
	private const RECHECK_MAX = 50;
	private const GSC_MAX     = 20;

	/**
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		return [
			'settings' => __( '0. Settings', '4wp-seo-helper' ),
			'overview' => __( '1. Overview', '4wp-seo-helper' ),
			'meta'     => __( '2. Meta data', '4wp-seo-helper' ),
			'broken'   => __( '3. Broken links', '4wp-seo-helper' ),
			'issues'   => __( '4. All issues', '4wp-seo-helper' ),
		];
	}

	public static function url( string $tab = 'overview', array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::SLUG, 'tab' => $tab ], $args ), admin_url( 'admin.php' ) );
	}

	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'overview';
		return isset( self::tabs()[ $tab ] ) ? $tab : 'overview';
	}

	/* ───────────── POST ───────────── */

	public static function handle_load(): void {
		if ( ! current_user_can( 'manage_options' ) || empty( $_POST['forwp_audit_action'] ) ) {
			return;
		}
		check_admin_referer( self::NONCE, '_forwp_audit_nonce' );

		$action = sanitize_key( wp_unslash( (string) $_POST['forwp_audit_action'] ) );
		$tab    = sanitize_key( wp_unslash( (string) ( $_POST['tab'] ?? 'overview' ) ) );
		$back   = self::url( $tab, array_map( 'sanitize_text_field', array_filter( (array) wp_unslash( $_POST['back'] ?? [] ), 'is_scalar' ) ) );

		switch ( $action ) {
			case 'save_settings':
				self::save_settings();
				self::notice( 'success', __( 'Settings saved.', '4wp-seo-helper' ) );
				break;
			case 'import':
				self::import_upload();
				break;
			case 'api_test':
				$res = ( new ApiClient( Settings::ahrefs_key() ) )->projects();
				set_transient( 'forwp_audit_api_' . get_current_user_id(), $res, HOUR_IN_SECONDS );
				self::notice(
					$res['ok'] ? 'success' : 'error',
					/* translators: 1: HTTP code, 2: error */
					$res['ok'] ? __( 'Ahrefs API: connected.', '4wp-seo-helper' ) : sprintf( __( 'Ahrefs API: HTTP %1$d — %2$s', '4wp-seo-helper' ), $res['code'], $res['error'] )
				);
				break;
			case 'delete_snapshot':
				$deleted = Repository::snapshot( absint( $_POST['snapshot_id'] ?? 0 ) );
				Repository::delete_snapshot( absint( $_POST['snapshot_id'] ?? 0 ) );
				if ( null !== $deleted && Repository::KIND_LINKS === $deleted['kind'] ) {
					LinkState::rebuild();
				}
				self::notice( 'success', __( 'Snapshot deleted.', '4wp-seo-helper' ) );
				break;
			case 'live_all':
				$rows = LinkState::rows_for_bulk( self::filters_from( (array) wp_unslash( $_POST['back'] ?? [] ) ), 'live_at IS NULL', self::RECHECK_MAX );
				$err  = '';
				$seen = [];
				foreach ( $rows as $row ) {
					if ( isset( $seen[ $row['to_url'] ] ) ) {
						continue;
					}
					$seen[ $row['to_url'] ] = true;
					$res = LinkState::check_live( (int) $row['id'] );
					if ( null !== $res && '' !== (string) $res['live_error'] ) {
						$err = (string) $res['live_error'];
						break;
					}
				}
				/* translators: %d: links */
				self::notice( '' === $err ? 'info' : 'error', '' === $err ? sprintf( __( 'Checked %d broken URLs live (unchecked first).', '4wp-seo-helper' ), count( $seen ) ) : $err );
				break;
			case 'gsc_all':
				$rows = LinkState::rows_for_bulk( self::filters_from( (array) wp_unslash( $_POST['back'] ?? [] ) ), 'is_internal = 1 AND gsc_at IS NULL', self::GSC_MAX );
				$done = 0;
				$seen = [];
				foreach ( $rows as $row ) {
					if ( isset( $seen[ $row['to_url'] ] ) ) {
						continue;
					}
					$seen[ $row['to_url'] ] = true;
					$res = ( new GscProvider() )->inspect( (string) $row['to_url'] );
					if ( ! $res['ok'] ) {
						self::notice( 'error', $res['error'] );
						break 2;
					}
					LinkState::set_gsc( (int) $row['id'], $res['coverage'] );
					++$done;
				}
				/* translators: %d: URLs */
				self::notice( 'info', sprintf( __( 'Google checked %d internal broken URLs (max 20 per click).', '4wp-seo-helper' ), $done ) );
				break;
		}

		wp_safe_redirect( $back );
		exit;
	}

	private static function save_settings(): void {
		$input     = (array) wp_unslash( $_POST['providers'] ?? [] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$providers = [];
		foreach ( Registry::all() as $id => $provider ) {
			$mode             = sanitize_key( (string) ( $input[ $id ]['mode'] ?? '' ) );
			$providers[ $id ] = [
				'enabled' => $provider->is_available() && ! empty( $input[ $id ]['enabled'] ),
				'mode'    => in_array( $mode, $provider->modes(), true ) ? $mode : (string) $provider->modes()[0],
			];
		}
		Settings::save_providers( $providers );

		$key = sanitize_text_field( wp_unslash( (string) ( $_POST['ahrefs_key'] ?? '' ) ) );
		if ( '' !== $key && ! str_contains( $key, '•' ) ) {
			Settings::save_ahrefs_key( $key );
		}
		if ( ! empty( $_POST['ahrefs_key_clear'] ) ) {
			Settings::save_ahrefs_key( '' );
		}
	}

	private static function import_upload(): void {
		$kind = sanitize_key( wp_unslash( (string) ( $_POST['kind'] ?? '' ) ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$file = $_FILES['audit_file'] ?? null;
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			self::notice( 'error', __( 'Upload failed.', '4wp-seo-helper' ) );
			return;
		}
		$name = sanitize_file_name( (string) $file['name'] );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'csv', 'zip', 'tsv', 'txt' ], true ) ) {
			self::notice( 'error', __( 'Only CSV or ZIP files.', '4wp-seo-helper' ) );
			return;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 );
		}

		$result = ( new AhrefsProvider() )->import_file( (string) $file['tmp_name'], $name, $kind );
		$detail = '';
		if ( ! empty( $result['columns'] ) ) {
			$pairs = [];
			foreach ( (array) $result['columns'] as $field => $header ) {
				$pairs[] = $field . ' ← ' . ( '' !== $header ? $header : '—' );
			}
			$detail = ' ' . implode( ' · ', $pairs );
		} elseif ( ! empty( $result['headers'] ) ) {
			$detail = ' ' . __( 'Headers in file:', '4wp-seo-helper' ) . ' ' . implode( ' | ', (array) $result['headers'] );
		}
		self::notice( ! empty( $result['ok'] ) ? 'success' : 'error', (string) $result['message'] . $detail );
	}

	private static function notice( string $type, string $message ): void {
		set_transient( 'forwp_audit_notice_' . get_current_user_id(), [ 'type' => $type, 'message' => $message ], MINUTE_IN_SECONDS );
	}

	/* ───────────── Render ───────────── */

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab    = self::current_tab();
		$notice = get_transient( 'forwp_audit_notice_' . get_current_user_id() );
		?>
		<div class="wrap forwp-seo-admin-shell forwp-audit">
			<h1 class="forwp-seo-admin-heading">
				<span class="forwp-seo-admin-heading__icon dashicons dashicons-search" aria-hidden="true"></span>
				<span class="forwp-seo-admin-heading__text"><?php esc_html_e( 'Site Audit', '4wp-seo-helper' ); ?></span>
			</h1>

			<?php
			if ( is_array( $notice ) ) {
				delete_transient( 'forwp_audit_notice_' . get_current_user_id() );
				printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( (string) $notice['type'] ), esc_html( (string) $notice['message'] ) );
			}
			?>

			<nav class="nav-tab-wrapper forwp-audit__tabs">
				<?php foreach ( self::tabs() as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>" class="nav-tab<?php echo $id === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="forwp-audit__body">
				<?php
				match ( $tab ) {
					'settings' => self::render_settings(),
					'meta'     => self::render_meta(),
					'broken'   => self::render_broken(),
					'issues'   => self::render_issues(),
					default    => self::render_overview(),
				};
				?>
			</div>
		</div>
		<?php
	}

	private static function form_open( string $action, string $tab, array $back = [], bool $upload = false ): void {
		printf( '<form method="post"%s>', $upload ? ' enctype="multipart/form-data"' : '' );
		wp_nonce_field( self::NONCE, '_forwp_audit_nonce' );
		printf( '<input type="hidden" name="forwp_audit_action" value="%s" />', esc_attr( $action ) );
		printf( '<input type="hidden" name="tab" value="%s" />', esc_attr( $tab ) );
		foreach ( $back as $key => $value ) {
			printf( '<input type="hidden" name="back[%1$s]" value="%2$s" />', esc_attr( (string) $key ), esc_attr( (string) $value ) );
		}
	}

	private static function empty_state( string $kind_label ): void {
		printf(
			'<div class="forwp-audit__empty"><p>%1$s</p><a class="button button-primary" href="%2$s">%3$s</a></div>',
			/* translators: %s: export name */
			esc_html( sprintf( __( 'No data yet. Import "%s" in 0. Settings.', '4wp-seo-helper' ), $kind_label ) ),
			esc_url( self::url( 'settings' ) ),
			esc_html__( 'Open Settings', '4wp-seo-helper' )
		);
	}

	private static function snapshot_line( array $snapshot ): void {
		printf(
			'<p class="forwp-audit__source">%1$s · %2$s · %3$s · %4$s</p>',
			esc_html( (string) ( Registry::get( (string) $snapshot['provider'] )?->label() ?? $snapshot['provider'] ) ),
			esc_html( (string) $snapshot['mode'] ),
			esc_html( (string) $snapshot['source_name'] ),
			esc_html( get_date_from_gmt( (string) $snapshot['created_at'], 'Y-m-d H:i' ) )
		);
	}

	/* 0. Settings */
	private static function render_settings(): void {
		$api = get_transient( 'forwp_audit_api_' . get_current_user_id() );
		$key = Settings::ahrefs_key();
		?>
		<div class="forwp-audit__grid">
			<section class="forwp-audit__card forwp-audit__card--wide">
				<h2><?php esc_html_e( 'Providers', '4wp-seo-helper' ); ?></h2>
				<?php self::form_open( 'save_settings', 'settings' ); ?>
				<table class="widefat striped forwp-audit__table">
					<thead><tr>
						<th><?php esc_html_e( 'On', '4wp-seo-helper' ); ?></th>
						<th><?php esc_html_e( 'Provider', '4wp-seo-helper' ); ?></th>
						<th><?php esc_html_e( 'Mode', '4wp-seo-helper' ); ?></th>
						<th><?php esc_html_e( 'Status', '4wp-seo-helper' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( Registry::all() as $id => $provider ) : ?>
						<?php $conf = Settings::provider( $id ); ?>
						<tr class="<?php echo $provider->is_available() ? '' : 'is-disabled'; ?>">
							<td><input type="checkbox" name="providers[<?php echo esc_attr( $id ); ?>][enabled]" value="1" <?php checked( $conf['enabled'] && $provider->is_available() ); ?> <?php disabled( ! $provider->is_available() ); ?> /></td>
							<td><strong><?php echo esc_html( $provider->label() ); ?></strong><br /><span class="description"><?php echo esc_html( $provider->description() ); ?></span></td>
							<td>
								<?php foreach ( $provider->modes() as $mode ) : ?>
									<label class="forwp-audit__mode">
										<input type="radio" name="providers[<?php echo esc_attr( $id ); ?>][mode]" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $conf['mode'], $mode ); ?> <?php disabled( ! $provider->is_available() ); ?> />
										<?php echo esc_html( 'manual' === $mode ? __( 'Manual (file)', '4wp-seo-helper' ) : 'API' ); ?>
									</label>
								<?php endforeach; ?>
							</td>
							<td><?php self::provider_status( $id, $provider->is_available() ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>

				<h3><?php esc_html_e( 'Ahrefs API key', '4wp-seo-helper' ); ?></h3>
				<p>
					<input type="password" class="regular-text" name="ahrefs_key" autocomplete="off" value="<?php echo esc_attr( '' !== $key ? str_repeat( '•', 12 ) : '' ); ?>" placeholder="<?php esc_attr_e( 'Bearer key from Ahrefs → API', '4wp-seo-helper' ); ?>" />
					<?php if ( '' !== $key ) : ?>
						<label><input type="checkbox" name="ahrefs_key_clear" value="1" /> <?php esc_html_e( 'Remove', '4wp-seo-helper' ); ?></label>
					<?php endif; ?>
				</p>
				<p class="description"><?php esc_html_e( 'API v3 Site Audit works only for projects with verified ownership; every request consumes API units.', '4wp-seo-helper' ); ?></p>
				<?php submit_button( __( 'Save settings', '4wp-seo-helper' ) ); ?>
				</form>

				<?php self::form_open( 'api_test', 'settings' ); ?>
					<button class="button" <?php disabled( '' === $key ); ?>><?php esc_html_e( 'Test Ahrefs API (GET /site-audit/projects)', '4wp-seo-helper' ); ?></button>
				</form>
				<?php if ( is_array( $api ) && $api['ok'] ) : ?>
					<details class="forwp-audit__raw"><summary><?php esc_html_e( 'API response', '4wp-seo-helper' ); ?></summary><pre><?php echo esc_html( (string) wp_json_encode( $api['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre></details>
				<?php endif; ?>
			</section>

			<section class="forwp-audit__card">
				<h2><?php esc_html_e( 'Import Ahrefs export', '4wp-seo-helper' ); ?></h2>
				<?php self::form_open( 'import', 'settings', [], true ); ?>
					<p>
						<label><input type="radio" name="kind" value="links" checked /> <strong><?php esc_html_e( 'Broken links', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'Bulk export → "Links to 4xx" / "Links to 5xx"', '4wp-seo-helper' ); ?></label><br />
						<label><input type="radio" name="kind" value="urls" /> <strong><?php esc_html_e( 'Pages', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'Bulk export → "Internal URLs"', '4wp-seo-helper' ); ?></label><br />
						<label><input type="radio" name="kind" value="issues" /> <strong><?php esc_html_e( 'All issues', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'Bulk export → "All issues" ZIP', '4wp-seo-helper' ); ?></label>
					</p>
					<p><input type="file" name="audit_file" accept=".csv,.zip,.tsv,.txt" required /></p>
					<p class="description"><?php esc_html_e( 'Large files: wp forwp-seo audit import <file> --kind=links|urls|issues', '4wp-seo-helper' ); ?></p>
					<?php submit_button( __( 'Import', '4wp-seo-helper' ), 'primary', 'submit', false ); ?>
				</form>
			</section>

			<section class="forwp-audit__card">
				<h2><?php esc_html_e( 'Snapshots', '4wp-seo-helper' ); ?></h2>
				<?php self::render_snapshots(); ?>
			</section>
		</div>
		<?php
	}

	private static function provider_status( string $id, bool $available ): void {
		if ( ! $available ) {
			echo '<span class="forwp-audit__pill is-muted">' . esc_html__( 'coming soon', '4wp-seo-helper' ) . '</span>';
			return;
		}
		if ( GscProvider::ID === $id ) {
			$ok = ( new GscProvider() )->is_connected();
			printf( '<span class="forwp-audit__pill %1$s">%2$s</span>', $ok ? 'is-ok' : 'is-warn', esc_html( $ok ? __( 'connected', '4wp-seo-helper' ) : __( 'not connected', '4wp-seo-helper' ) ) );
			return;
		}
		$last = Repository::latest( Repository::KIND_LINKS, $id ) ?? Repository::latest( Repository::KIND_URLS, $id );
		printf(
			'<span class="forwp-audit__pill is-ok">%s</span>',
			esc_html( null !== $last ? get_date_from_gmt( (string) $last['created_at'], 'Y-m-d' ) : __( 'active', '4wp-seo-helper' ) )
		);
	}

	private static function render_snapshots(): void {
		$rows = Repository::snapshots();
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No imports yet.', '4wp-seo-helper' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped forwp-audit__table"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>#' . (int) $row['id'] . '</td><td><strong>' . esc_html( (string) $row['kind'] ) . '</strong><br /><span class="description">' . esc_html( (string) $row['source_name'] ) . '</span></td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $row['row_count'] ) ) . '</td>';
			echo '<td>' . esc_html( get_date_from_gmt( (string) $row['created_at'], 'Y-m-d H:i' ) ) . '</td><td>';
			self::form_open( 'delete_snapshot', 'settings' );
			echo '<input type="hidden" name="snapshot_id" value="' . (int) $row['id'] . '" />';
			echo '<button class="button-link-delete" onclick="return confirm(\'' . esc_js( __( 'Delete this snapshot?', '4wp-seo-helper' ) ) . '\')">' . esc_html__( 'Delete', '4wp-seo-helper' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/* 1. Overview */
	private static function render_overview(): void {
		$links  = Repository::latest( Repository::KIND_LINKS );
		$urls   = Repository::latest( Repository::KIND_URLS );
		$issues = Repository::latest( Repository::KIND_ISSUES );

		if ( null === $links && null === $urls && null === $issues ) {
			self::empty_state( __( 'Links to 4xx', '4wp-seo-helper' ) );
			return;
		}
		?>
		<div class="forwp-audit__stats">
			<?php
			if ( null !== $links ) {
				$c = LinkState::counts();
				/* translators: 1: new, 2: fixed, 3: pages */
				self::stat( __( 'Broken links (open)', '4wp-seo-helper' ), $c['open'] ?? 0, sprintf( __( '+%1$d new · %2$d fixed · on %3$d pages', '4wp-seo-helper' ), $c['new'] ?? 0, $c['fixed'] ?? 0, $c['pages'] ?? 0 ), self::url( 'broken' ), 'is-error' );
			}
			if ( null !== $urls ) {
				$meta = Repository::meta_counts( (int) $urls['id'] );
				$sum  = ( $meta['title_missing'] ?? 0 ) + ( $meta['description_missing'] ?? 0 ) + ( $meta['h1_missing'] ?? 0 ) + ( $meta['title_long'] ?? 0 ) + ( $meta['description_long'] ?? 0 );
				/* translators: %d: pages */
				self::stat( __( 'Meta problems', '4wp-seo-helper' ), $sum, sprintf( __( 'of %d pages (2xx)', '4wp-seo-helper' ), $meta['total'] ?? 0 ), self::url( 'meta' ), 'is-warn' );
			}
			if ( null !== $issues ) {
				$summary = Repository::issue_summary( (int) $issues['id'] );
				/* translators: %d: issue types */
				self::stat( __( 'Issues', '4wp-seo-helper' ), array_sum( array_column( $summary, 'n' ) ), sprintf( __( '%d issue types', '4wp-seo-helper' ), count( $summary ) ), self::url( 'issues' ), 'is-info' );
			}
			?>
		</div>

		<?php if ( null !== $urls ) : ?>
			<section class="forwp-audit__card">
				<h2><?php esc_html_e( 'HTTP status codes', '4wp-seo-helper' ); ?></h2>
				<?php self::snapshot_line( $urls ); ?>
				<?php self::bars( Repository::http_distribution( (int) $urls['id'] ) ); ?>
			</section>
		<?php endif; ?>

		<?php if ( null !== $issues ) : ?>
			<section class="forwp-audit__card">
				<h2><?php esc_html_e( 'Issues by group', '4wp-seo-helper' ); ?></h2>
				<?php self::snapshot_line( $issues ); ?>
				<?php
				$groups = [];
				foreach ( Repository::issue_summary( (int) $issues['id'] ) as $row ) {
					$group            = strtok( (string) $row['issue_code'], '.' );
					$label            = IssueCatalog::groups()[ $group ] ?? $group;
					$groups[ $label ] = ( $groups[ $label ] ?? 0 ) + $row['n'];
				}
				arsort( $groups );
				self::bars( $groups );
				?>
			</section>
		<?php endif; ?>
		<?php
	}

	/**
	 * Open card split: broken links now | URLs the admin marked done.
	 *
	 * @param array<string, int> $c LinkState::counts().
	 */
	private static function open_stat( array $c ): void {
		?>
		<div class="forwp-audit__stat forwp-audit__stat--split is-error">
			<a class="forwp-audit__stat-part" href="<?php echo esc_url( self::broken_url( [], [] ) ); ?>">
				<span class="forwp-audit__stat-label"><?php esc_html_e( 'Open', '4wp-seo-helper' ); ?></span>
				<span class="forwp-audit__stat-value"><?php echo esc_html( number_format_i18n( $c['open'] ?? 0 ) ); ?></span>
				<span class="forwp-audit__stat-sub"><?php esc_html_e( 'broken right now', '4wp-seo-helper' ); ?></span>
			</a>
			<a class="forwp-audit__stat-part is-done" href="<?php echo esc_url( self::broken_url( [], [ 'view' => 'done' ] ) ); ?>">
				<span class="forwp-audit__stat-label"><?php esc_html_e( 'Marked done', '4wp-seo-helper' ); ?></span>
				<span class="forwp-audit__stat-value"><span data-audit-count="done_urls"><?php echo esc_html( number_format_i18n( $c['done_urls'] ?? 0 ) ); ?></span><small> / <span data-audit-count="open_urls"><?php echo esc_html( number_format_i18n( $c['open_urls'] ?? 0 ) ); ?></span></small></span>
				<span class="forwp-audit__stat-sub"><?php esc_html_e( 'URLs, waiting for the next import', '4wp-seo-helper' ); ?></span>
			</a>
		</div>
		<?php
	}

	private static function stat( string $label, int $value, string $sub, string $href, string $class ): void {
		printf(
			'<a class="forwp-audit__stat %1$s" href="%2$s"><span class="forwp-audit__stat-label">%3$s</span><span class="forwp-audit__stat-value">%4$s</span><span class="forwp-audit__stat-sub">%5$s</span></a>',
			esc_attr( $class ),
			esc_url( $href ),
			esc_html( $label ),
			esc_html( number_format_i18n( $value ) ),
			esc_html( $sub )
		);
	}

	/**
	 * @param array<string, int> $data
	 */
	private static function bars( array $data ): void {
		$max = max( 1, ...array_values( $data ?: [ 1 ] ) );
		echo '<div class="forwp-audit__bars">';
		foreach ( $data as $label => $n ) {
			printf(
				'<div class="forwp-audit__bar"><span class="forwp-audit__bar-label">%1$s</span><span class="forwp-audit__bar-track"><span class="forwp-audit__bar-fill" data-key="%2$s" style="width:%3$s%%"></span></span><span class="forwp-audit__bar-n">%4$s</span></div>',
				esc_html( (string) $label ),
				esc_attr( sanitize_key( (string) $label ) ),
				esc_attr( (string) round( $n / $max * 100, 1 ) ),
				esc_html( number_format_i18n( $n ) )
			);
		}
		echo '</div>';
	}

	/* 2. Meta data */
	private static function render_meta(): void {
		$snapshot = Repository::latest( Repository::KIND_URLS );
		if ( null === $snapshot ) {
			self::empty_state( __( 'Internal URLs', '4wp-seo-helper' ) );
			return;
		}
		$problem = isset( $_GET['problem'] ) ? sanitize_key( wp_unslash( (string) $_GET['problem'] ) ) : '';
		$counts  = Repository::meta_counts( (int) $snapshot['id'] );
		$labels  = [
			'title_missing'       => __( 'Title missing', '4wp-seo-helper' ),
			/* translators: %d: chars */
			'title_long'          => sprintf( __( 'Title > %d', '4wp-seo-helper' ), IssueCatalog::TITLE_MAX ),
			'description_missing' => __( 'Description missing', '4wp-seo-helper' ),
			/* translators: %d: chars */
			'description_long'    => sprintf( __( 'Description > %d', '4wp-seo-helper' ), IssueCatalog::DESCRIPTION_MAX ),
			'h1_missing'          => __( 'H1 missing', '4wp-seo-helper' ),
		];
		$map     = json_decode( (string) $snapshot['columns_map'], true );

		self::snapshot_line( $snapshot );
		echo '<ul class="subsubsub forwp-audit__filters">';
		printf( '<li><a href="%1$s" class="%2$s">%3$s</a> | </li>', esc_url( self::url( 'meta' ) ), '' === $problem ? 'current' : '', esc_html__( 'All', '4wp-seo-helper' ) );
		foreach ( $labels as $key => $label ) {
			$col     = str_starts_with( $key, 'title' ) ? 'title' : ( str_starts_with( $key, 'description' ) ? 'description' : 'h1' );
			$no_data = is_array( $map ) && '' === (string) ( $map[ $col ] ?? '' );
			printf(
				'<li><a href="%1$s" class="%2$s">%3$s <span class="count">(%4$s)</span></a> | </li>',
				esc_url( self::url( 'meta', [ 'problem' => $key ] ) ),
				$key === $problem ? 'current' : '',
				esc_html( $label ),
				esc_html( $no_data ? __( 'no column', '4wp-seo-helper' ) : number_format_i18n( (int) ( $counts[ $key ] ?? 0 ) ) )
			);
		}
		echo '</ul><br class="clear" />';

		$rows = Repository::meta_problems( (int) $snapshot['id'], $problem );
		?>
		<table class="widefat striped forwp-audit__table">
			<thead><tr>
				<th><?php esc_html_e( 'My page', '4wp-seo-helper' ); ?></th>
				<th><?php esc_html_e( 'Title', '4wp-seo-helper' ); ?></th>
				<th><?php esc_html_e( 'Description', '4wp-seo-helper' ); ?></th>
				<th>H1</th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<tr><td colspan="4"><?php esc_html_e( 'No problems found.', '4wp-seo-helper' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php self::object_cell( (int) $row['object_id'], (string) $row['object_kind'], (string) $row['url'] ); ?></td>
					<td><?php self::meta_cell( (string) $row['title'], IssueCatalog::TITLE_MAX ); ?></td>
					<td><?php self::meta_cell( (string) $row['description'], IssueCatalog::DESCRIPTION_MAX ); ?></td>
					<td><?php self::meta_cell( (string) $row['h1'], 0 ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function meta_cell( string $value, int $max ): void {
		if ( '' === $value ) {
			echo '<span class="forwp-audit__pill is-error">' . esc_html__( 'missing', '4wp-seo-helper' ) . '</span>';
			return;
		}
		$len = mb_strlen( $value );
		echo esc_html( $value );
		if ( $max > 0 ) {
			printf( ' <span class="forwp-audit__pill %1$s">%2$d</span>', $len > $max ? 'is-warn' : 'is-muted', (int) $len );
		}
	}

	private static function object_cell( int $id, string $kind, string $url ): void {
		$info = UrlResolver::describe( $id, $kind );
		$page = UrlResolver::page_number( $url );
		if ( '' !== $info['label'] ) {
			printf( '<strong>%1$s</strong>', esc_html( $info['label'] ) );
			if ( $page > 1 ) {
				/* translators: %d: page number */
				echo ' <span class="forwp-audit__pill is-muted">' . esc_html( sprintf( __( 'page %d', '4wp-seo-helper' ), $page ) ) . '</span>';
			}
			if ( '' !== $info['edit'] ) {
				printf( ' · <a href="%1$s">%2$s</a>', esc_url( $info['edit'] ), esc_html__( 'Edit', '4wp-seo-helper' ) );
			}
			echo '<br />';
		} else {
			echo '<span class="forwp-audit__pill is-muted">' . esc_html( UrlResolver::describe_url( $url ) ) . '</span><br />';
		}
		printf( '<a class="forwp-audit__url" href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $url ), esc_html( $url ) );
	}

	/* 3. Broken links */

	/**
	 * Filters of the Broken links view (GET or POST back[]).
	 *
	 * @param array<string, mixed> $src
	 * @return array{view: string, type: string, code: string, s: string, page_url: string}
	 */
	private static function filters_from( array $src ): array {
		$view = sanitize_key( (string) ( $src['view'] ?? 'open' ) );
		return [
			'view'     => in_array( $view, [ 'open', 'todo', 'done', 'new', 'fixed', 'all' ], true ) ? $view : 'open',
			'type'     => sanitize_key( (string) ( $src['type'] ?? '' ) ),
			'code'     => sanitize_key( (string) ( $src['code'] ?? '' ) ),
			's'        => sanitize_text_field( (string) ( $src['s'] ?? '' ) ),
			'page_url' => esc_url_raw( (string) ( $src['page_url'] ?? '' ) ),
		];
	}

	/**
	 * @param array<string, string> $filters
	 * @param array<string, string> $change
	 */
	private static function broken_url( array $filters, array $change = [] ): string {
		$args = array_filter(
			array_merge(
				$filters,
				[
					'orderby' => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : '',
					'order'   => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( (string) $_GET['order'] ) ) : '',
				],
				$change
			),
			static fn( $v ) => '' !== (string) $v
		);
		if ( ( $args['view'] ?? '' ) === 'open' ) {
			unset( $args['view'] );
		}
		return self::url( 'broken', $args );
	}

	/**
	 * @param array<string, string> $filters
	 */
	private static function chip( array $filters, string $key, string $value, string $label, ?int $count = null ): void {
		$active = ( $filters[ $key ] ?? '' ) === $value;
		printf(
			'<a class="forwp-audit__chip%1$s" href="%2$s">%3$s%4$s</a>',
			$active ? ' is-active' : '',
			esc_url( self::broken_url( $filters, [ $key => $value, 'paged' => '' ] ) ),
			esc_html( $label ),
			null !== $count ? ' <span class="forwp-audit__chip-n">' . esc_html( number_format_i18n( $count ) ) . '</span>' : ''
		);
	}

	private static function sort_th( array $filters, string $key, string $label, string $class = '' ): void {
		$current = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : 'pages';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( (string) $_GET['order'] ) ) : 'desc';
		$next    = $current === $key && 'desc' === $order ? 'asc' : 'desc';
		$arrow   = $current === $key ? ( 'desc' === $order ? ' ↓' : ' ↑' ) : '';
		printf(
			'<th class="%1$s"><a href="%2$s">%3$s%4$s</a></th>',
			esc_attr( $class ),
			esc_url( self::broken_url( $filters, [ 'orderby' => $key, 'order' => $next ] ) ),
			esc_html( $label ),
			esc_html( $arrow )
		);
	}

	private static function render_broken(): void {
		if ( null === Repository::latest( Repository::KIND_LINKS ) ) {
			self::empty_state( __( 'Links to 4xx', '4wp-seo-helper' ) );
			return;
		}
		$filters = self::filters_from( wp_unslash( $_GET ) );
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : 'pages';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( (string) $_GET['order'] ) ) : 'desc';
		$paged   = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$result  = LinkState::query_targets( $filters, $orderby, $order, $paged );
		$c       = LinkState::counts();
		$last    = Repository::latest( Repository::KIND_LINKS );
		$gsc     = ( new GscProvider() )->is_connected() && Settings::provider( GscProvider::ID )['enabled'];
		$back    = array_filter( $filters );
		?>
		<div class="forwp-audit__stats forwp-audit__stats--compact">
			<?php
			self::open_stat( $c );
			self::stat( __( 'New', '4wp-seo-helper' ), $c['new'] ?? 0, __( 'first seen in the last import', '4wp-seo-helper' ), self::broken_url( [], [ 'view' => 'new' ] ), 'is-warn' );
			self::stat( __( 'Fixed', '4wp-seo-helper' ), $c['fixed'] ?? 0, __( 'gone from a later import or works now', '4wp-seo-helper' ), self::broken_url( [], [ 'view' => 'fixed' ] ), 'is-ok' );
			self::stat( __( 'Pages affected', '4wp-seo-helper' ), $c['pages'] ?? 0, __( 'pages that contain open broken links', '4wp-seo-helper' ), self::broken_url( [], [ 'orderby' => 'pages', 'order' => 'desc' ] ), 'is-info' );
			?>
		</div>

		<div class="forwp-audit__filterbar">
			<div class="forwp-audit__chips">
				<span class="forwp-audit__chips-label"><?php esc_html_e( 'Status', '4wp-seo-helper' ); ?></span>
				<?php
				self::chip( $filters, 'view', 'open', __( 'Open', '4wp-seo-helper' ), $c['open'] ?? 0 );
				self::chip( $filters, 'view', 'new', __( 'New', '4wp-seo-helper' ), $c['new'] ?? 0 );
				self::chip( $filters, 'view', 'todo', __( 'To do', '4wp-seo-helper' ), $c['todo'] ?? 0 );
				self::chip( $filters, 'view', 'done', __( 'Marked done', '4wp-seo-helper' ), $c['done'] ?? 0 );
				self::chip( $filters, 'view', 'fixed', __( 'Fixed', '4wp-seo-helper' ), $c['fixed'] ?? 0 );
				self::chip( $filters, 'view', 'all', __( 'All', '4wp-seo-helper' ), $c['all_rows'] ?? 0 );
				?>
			</div>
			<div class="forwp-audit__chips">
				<span class="forwp-audit__chips-label"><?php esc_html_e( 'Link', '4wp-seo-helper' ); ?></span>
				<?php
				self::chip( $filters, 'type', '', __( 'Any', '4wp-seo-helper' ) );
				self::chip( $filters, 'type', 'internal', __( 'Internal', '4wp-seo-helper' ), $c['internal'] ?? 0 );
				self::chip( $filters, 'type', 'external', __( 'External', '4wp-seo-helper' ), $c['external'] ?? 0 );
				?>
			</div>
			<div class="forwp-audit__chips">
				<span class="forwp-audit__chips-label"><?php esc_html_e( 'Code', '4wp-seo-helper' ); ?></span>
				<?php
				self::chip( $filters, 'code', '', __( 'Any', '4wp-seo-helper' ) );
				self::chip( $filters, 'code', '4xx', '4xx', $c['c4xx'] ?? 0 );
				self::chip( $filters, 'code', '5xx', '5xx', $c['c5xx'] ?? 0 );
				?>
			</div>
			<form method="get" class="forwp-audit__search">
				<?php foreach ( array_merge( [ 'page' => self::SLUG, 'tab' => 'broken' ], array_filter( [ 'view' => $filters['view'], 'type' => $filters['type'], 'code' => $filters['code'], 'page_url' => $filters['page_url'] ] ) ) as $k => $v ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>" />
				<?php endforeach; ?>
				<input type="search" name="s" value="<?php echo esc_attr( $filters['s'] ); ?>" placeholder="<?php esc_attr_e( 'Search URL or anchor…', '4wp-seo-helper' ); ?>" />
				<button class="button"><?php esc_html_e( 'Search', '4wp-seo-helper' ); ?></button>
			</form>
		</div>

		<?php if ( '' !== $filters['page_url'] ) : ?>
			<p class="forwp-audit__active-filter">
				<?php esc_html_e( 'Only page:', '4wp-seo-helper' ); ?> <code><?php echo esc_html( $filters['page_url'] ); ?></code>
				<a href="<?php echo esc_url( self::broken_url( $filters, [ 'page_url' => '' ] ) ); ?>">✕ <?php esc_html_e( 'show all pages', '4wp-seo-helper' ); ?></a>
			</p>
		<?php endif; ?>

		<div class="forwp-audit__toolbar">
			<span class="forwp-audit__summary">
				<?php
				/* translators: 1: rows, 2: date */
				echo esc_html( sprintf( __( '%1$s broken URLs · last import %2$s', '4wp-seo-helper' ), number_format_i18n( $result['total'] ), null !== $last ? get_date_from_gmt( (string) $last['created_at'], 'Y-m-d H:i' ) : '—' ) );
				?>
			</span>
			<?php self::form_open( 'live_all', 'broken', $back ); ?>
				<button class="button" title="<?php esc_attr_e( 'Opens up to 50 not-yet-checked URLs from this list right now', '4wp-seo-helper' ); ?>"><?php esc_html_e( 'Check 50 live', '4wp-seo-helper' ); ?></button>
			</form>
			<?php if ( $gsc ) : ?>
				<?php self::form_open( 'gsc_all', 'broken', $back ); ?>
					<button class="button" title="<?php esc_attr_e( 'Asks Search Console about up to 20 internal URLs from this list', '4wp-seo-helper' ); ?>"><?php esc_html_e( 'Ask Google about 20', '4wp-seo-helper' ); ?></button>
				</form>
			<?php endif; ?>
		</div>

		<details class="forwp-audit__legend">
			<summary><?php esc_html_e( 'What do the columns and buttons mean?', '4wp-seo-helper' ); ?></summary>
			<ul>
				<li><strong><?php esc_html_e( 'Code', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'HTTP code the crawler (Ahrefs) got for the broken URL.', '4wp-seo-helper' ); ?></li>
				<li><strong><?php esc_html_e( 'First seen', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'date of the first import that contained this link; kept across imports.', '4wp-seo-helper' ); ?></li>
				<li><strong><?php esc_html_e( 'Check now', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'opens the broken URL from this server right now. 2xx/3xx → the link works again and moves to Fixed.', '4wp-seo-helper' ); ?></li>
				<li><strong><?php esc_html_e( 'Ask Google', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'Search Console URL Inspection for the broken URL (internal only): is it in Google and what Google got.', '4wp-seo-helper' ); ?></li>
				<li><strong><?php esc_html_e( 'New / Fixed', '4wp-seo-helper' ); ?></strong> — <?php esc_html_e( 'each import compares with the previous one: new links open, missing ones close as fixed.', '4wp-seo-helper' ); ?></li>
			</ul>
		</details>

		<table class="widefat forwp-audit__table forwp-audit__links">
			<thead><tr>
				<?php
				self::sort_th( $filters, 'code', __( 'Code', '4wp-seo-helper' ), 'col-code' );
				self::sort_th( $filters, 'target', __( 'Broken URL', '4wp-seo-helper' ), 'col-target' );
				self::sort_th( $filters, 'pages', __( 'Found on', '4wp-seo-helper' ), 'col-page' );
				self::sort_th( $filters, 'first_seen', __( 'First seen', '4wp-seo-helper' ), 'col-date' );
				self::sort_th( $filters, 'live', __( 'Live check', '4wp-seo-helper' ), 'col-live' );
				echo '<th class="col-gsc">' . esc_html__( 'Google', '4wp-seo-helper' ) . '</th>';
				echo '<th class="col-actions"></th>';
				?>
			</tr></thead>
			<?php if ( empty( $result['rows'] ) ) : ?>
				<tbody><tr><td colspan="7"><?php esc_html_e( 'Nothing here.', '4wp-seo-helper' ); ?></td></tr></tbody>
			<?php endif; ?>
			<?php foreach ( $result['rows'] as $row ) : ?>
				<?php self::render_target_row( $row, $result['links'][ (string) $row['to_url'] ] ?? [], $gsc ); ?>
			<?php endforeach; ?>
		</table>
		<?php
		$pages = (int) ceil( $result['total'] / LinkState::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					[
						'base'    => esc_url_raw( add_query_arg( 'paged', '%#%', self::broken_url( $filters ) ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					]
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * One broken URL + expandable list of pages that link to it.
	 *
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $links
	 */
	private static function render_target_row( array $row, array $links, bool $gsc ): void {
		$id       = (int) $row['id'];
		$code     = (int) $row['to_status'];
		$pages    = (int) $row['pages'];
		$is_fixed = 0 === (int) $row['open_links'];
		$is_done  = ! $is_fixed && 0 === (int) $row['not_done'];
		$is_new   = ! $is_fixed && (int) $row['first_snapshot_id'] === LinkState::last_import_id();
		$first_ts = (int) strtotime( (string) $row['first_seen'] . ' UTC' );
		$list_id  = 'forwp-audit-pages-' . $id;
		?>
		<tbody class="forwp-audit__target-group<?php echo $is_fixed ? ' is-fixed' : ''; ?><?php echo $is_done ? ' is-done' : ''; ?>">
		<tr data-audit-row="<?php echo (int) $id; ?>" class="forwp-audit__target-row">
			<td class="col-code"><span class="forwp-audit__code <?php echo $code >= 500 ? 'is-5xx' : 'is-4xx'; ?>"><?php echo esc_html( (string) ( $code ?: '—' ) ); ?></span></td>
			<td class="col-target">
				<a class="forwp-audit__target" href="<?php echo esc_url( (string) $row['to_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( (string) $row['to_url'] ); ?></a>
				<?php if ( ! (int) $row['is_internal'] ) : ?><span class="forwp-audit__pill is-muted"><?php esc_html_e( 'external', '4wp-seo-helper' ); ?></span><?php endif; ?>
				<?php if ( '' !== (string) $row['anchors'] ) : ?>
					<div class="forwp-audit__muted"><?php esc_html_e( 'Anchor:', '4wp-seo-helper' ); ?> <?php echo esc_html( (string) $row['anchors'] ); ?></div>
				<?php endif; ?>
			</td>
			<td class="col-page">
				<button type="button" class="button-link forwp-audit__toggle" data-audit-toggle="<?php echo esc_attr( $list_id ); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr( $list_id ); ?>">
					<?php
					/* translators: %d: pages */
					echo esc_html( sprintf( _n( '%d page', '%d pages', $pages, '4wp-seo-helper' ), $pages ) );
					?>
					<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				</button>
				<?php if ( $pages >= 10 ) : ?>
					<div><span class="forwp-audit__pill is-warn"><?php esc_html_e( 'site-wide: menu, footer or template', '4wp-seo-helper' ); ?></span></div>
				<?php endif; ?>
			</td>
			<td class="col-date">
				<?php echo esc_html( wp_date( 'Y-m-d', $first_ts ) ); ?>
				<?php if ( $is_new ) : ?><span class="forwp-audit__pill is-warn"><?php esc_html_e( 'new', '4wp-seo-helper' ); ?></span><?php endif; ?>
				<div class="forwp-audit__muted">
				<?php
				if ( $is_fixed ) {
					/* translators: 1: date, 2: how */
					echo esc_html( sprintf( __( 'fixed %1$s (%2$s)', '4wp-seo-helper' ), wp_date( 'Y-m-d', (int) strtotime( (string) $row['resolved_at'] . ' UTC' ) ), 'live' === $row['resolved_by'] ? __( 'live check', '4wp-seo-helper' ) : __( 'not in import', '4wp-seo-helper' ) ) );
				} else {
					/* translators: %s: human time diff */
					echo esc_html( sprintf( __( 'open %s', '4wp-seo-helper' ), human_time_diff( $first_ts ) ) );
				}
				?>
				</div>
			</td>
			<td class="col-live" data-audit-cell="live"><?php self::live_cell( $row ); ?></td>
			<td class="col-gsc" data-audit-cell="gsc"><?php self::gsc_cell( $row, $gsc ); ?></td>
			<td class="col-actions">
				<div class="forwp-audit__done" data-audit-cell="done"><?php self::done_cell( $row, $is_fixed ); ?></div>
				<button type="button" class="button button-small" data-audit-op="live" data-id="<?php echo (int) $id; ?>"><?php esc_html_e( 'Check now', '4wp-seo-helper' ); ?></button>
				<?php if ( $gsc && (int) $row['is_internal'] ) : ?>
					<button type="button" class="button button-small" data-audit-op="gsc" data-id="<?php echo (int) $id; ?>"><?php esc_html_e( 'Ask Google', '4wp-seo-helper' ); ?></button>
				<?php endif; ?>
			</td>
		</tr>
		<tr class="forwp-audit__pages-row" id="<?php echo esc_attr( $list_id ); ?>" hidden>
			<td></td>
			<td colspan="6">
				<ul class="forwp-audit__pagelist">
				<?php foreach ( $links as $link ) : ?>
					<li class="<?php echo null !== $link['resolved_at'] ? 'is-fixed' : ''; ?>">
						<?php self::object_cell( (int) $link['from_object_id'], (string) $link['from_object_kind'], (string) $link['from_url'] ); ?>
						<?php if ( '' !== (string) $link['anchor'] ) : ?>
							<span class="forwp-audit__muted">· <?php esc_html_e( 'anchor', '4wp-seo-helper' ); ?> “<?php echo esc_html( (string) $link['anchor'] ); ?>”</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
				</ul>
			</td>
		</tr>
		</tbody>
		<?php
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function live_cell( array $row ): void {
		if ( null === $row['live_at'] ) {
			echo '<span class="forwp-audit__muted">' . esc_html__( 'not checked', '4wp-seo-helper' ) . '</span>';
			return;
		}
		$code = (int) $row['live_status'];
		$when = wp_date( 'Y-m-d H:i', (int) strtotime( (string) $row['live_at'] . ' UTC' ) );
		if ( '' !== (string) $row['live_error'] ) {
			$blocked = str_contains( (string) $row['live_error'], 'WP_HTTP_BLOCK_EXTERNAL' );
			printf(
				'<span class="forwp-audit__pill is-muted" title="%1$s">%2$s</span><br /><span class="forwp-audit__muted">%3$s</span>',
				esc_attr( (string) $row['live_error'] ),
				esc_html( $blocked ? __( 'blocked on this server', '4wp-seo-helper' ) : __( 'could not check', '4wp-seo-helper' ) ),
				esc_html( $blocked ? __( 'check on production', '4wp-seo-helper' ) : $when )
			);
			return;
		}
		if ( $code >= 200 && $code < 400 ) {
			/* translators: %d: HTTP code */
			$label = sprintf( __( '%d · works now', '4wp-seo-helper' ), $code );
			$class = 'is-ok';
		} elseif ( $code >= 400 ) {
			/* translators: %d: HTTP code */
			$label = sprintf( __( '%d · still broken', '4wp-seo-helper' ), $code );
			$class = 'is-error';
		} else {
			$label = __( 'no response', '4wp-seo-helper' );
			$class = 'is-muted';
		}
		printf( '<span class="forwp-audit__pill %1$s">%2$s</span><br /><span class="forwp-audit__muted">%3$s</span>', esc_attr( $class ), esc_html( $label ), esc_html( $when ) );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function gsc_cell( array $row, bool $gsc ): void {
		if ( ! (int) $row['is_internal'] ) {
			echo '<span class="forwp-audit__muted">' . esc_html__( 'external — not in your property', '4wp-seo-helper' ) . '</span>';
			return;
		}
		if ( null === $row['gsc_at'] ) {
			echo '<span class="forwp-audit__muted">' . esc_html( $gsc ? __( 'not asked', '4wp-seo-helper' ) : __( 'GSC not connected', '4wp-seo-helper' ) ) . '</span>';
			return;
		}
		$raw   = (string) $row['gsc_state'];
		$parts = array_map( 'trim', explode( '·', $raw ) );
		$cov   = (string) ( $parts[0] ?? '' );
		$fetch = strtoupper( (string) ( $parts[1] ?? '' ) );
		$fetch_labels = [
			'SUCCESSFUL'  => __( 'Google fetched 200', '4wp-seo-helper' ),
			'NOT_FOUND'   => __( 'Google got 404', '4wp-seo-helper' ),
			'SOFT_404'    => __( 'Google: soft 404', '4wp-seo-helper' ),
			'SERVER_ERROR' => __( 'Google got 5xx', '4wp-seo-helper' ),
			'REDIRECT_ERROR' => __( 'Google: redirect error', '4wp-seo-helper' ),
			'BLOCKED_ROBOTS_TXT' => __( 'blocked by robots.txt', '4wp-seo-helper' ),
			'ACCESS_DENIED' => __( 'Google: access denied', '4wp-seo-helper' ),
		];
		$indexed = stripos( $cov, 'indexed' ) !== false && stripos( $cov, 'not indexed' ) === false;
		$unknown = stripos( $cov, 'unknown' ) !== false;
		$class   = $indexed ? 'is-error' : ( $unknown ? 'is-ok' : 'is-muted' );
		$title   = $indexed ? __( 'Still in Google index', '4wp-seo-helper' ) : ( $unknown ? __( 'Not in Google', '4wp-seo-helper' ) : ( '' !== $cov ? $cov : __( 'No data', '4wp-seo-helper' ) ) );
		printf( '<span class="forwp-audit__pill %1$s" title="%2$s">%3$s</span>', esc_attr( $class ), esc_attr( $raw ), esc_html( $title ) );
		if ( isset( $fetch_labels[ $fetch ] ) ) {
			echo '<br /><span class="forwp-audit__muted">' . esc_html( $fetch_labels[ $fetch ] ) . '</span>';
		} elseif ( '' !== $cov && $title !== $cov ) {
			echo '<br /><span class="forwp-audit__muted">' . esc_html( $cov ) . '</span>';
		}
	}

	/**
	 * Manual "done" mark: button + who/when + warning if a later import still found the link.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function done_cell( array $row, bool $is_fixed = false ): void {
		if ( $is_fixed ) {
			echo '<span class="forwp-audit__pill is-ok">' . esc_html__( 'Fixed ✓', '4wp-seo-helper' ) . '</span>';
			return;
		}
		$id   = (int) $row['id'];
		$done = null !== $row['marked_done_at'] && 0 === (int) ( $row['not_done'] ?? 0 );
		if ( ! $done ) {
			printf(
				'<button type="button" class="button button-small button-primary" data-audit-op="done" data-id="%1$d">%2$s</button>',
				(int) $id,
				esc_html__( '✓ Mark done', '4wp-seo-helper' )
			);
			return;
		}
		$user = get_userdata( (int) $row['marked_done_by'] );
		printf(
			'<span class="forwp-audit__pill is-ok">%1$s</span> <button type="button" class="button-link" data-audit-op="undone" data-id="%2$d">%3$s</button>',
			esc_html__( '✓ Done', '4wp-seo-helper' ),
			(int) $id,
			esc_html__( 'Undo', '4wp-seo-helper' )
		);
		echo '<div class="forwp-audit__muted">' . esc_html(
			sprintf(
				/* translators: 1: date, 2: user */
				__( '%1$s · %2$s · waiting for next import', '4wp-seo-helper' ),
				wp_date( 'Y-m-d', (int) strtotime( (string) $row['marked_done_at'] . ' UTC' ) ),
				$user ? $user->display_name : '—'
			)
		) . '</div>';
		if ( ! empty( $row['seen_after_done'] ) ) {
			echo '<div><span class="forwp-audit__pill is-error">' . esc_html(
				sprintf(
					/* translators: %s: date */
					__( 'still found in import %s', '4wp-seo-helper' ),
					wp_date( 'Y-m-d', (int) strtotime( (string) $row['seen_after_done'] . ' UTC' ) )
				)
			) . '</span></div>';
		}
	}

	/**
	 * AJAX: one row action (live | gsc), returns refreshed cells.
	 */
	public static function ajax_link(): void {
		check_ajax_referer( 'forwp_audit_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		$id = absint( $_POST['id'] ?? 0 );
		$op = sanitize_key( wp_unslash( (string) ( $_POST['op'] ?? '' ) ) );

		if ( 'done' === $op || 'undone' === $op ) {
			$row = LinkState::set_done( $id, 'done' === $op );
			if ( null === $row ) {
				wp_send_json_error( [ 'message' => 'not found' ], 404 );
			}
			$row['not_done'] = 'done' === $op ? 0 : 1;
			ob_start();
			self::done_cell( $row );
			$c = LinkState::counts();
			wp_send_json_success(
				[
					'done'   => (string) ob_get_clean(),
					'isDone' => 'done' === $op,
					'counts' => [
						'done_urls' => number_format_i18n( $c['done_urls'] ?? 0 ),
						'open_urls' => number_format_i18n( $c['open_urls'] ?? 0 ),
					],
				]
			);
		}

		if ( 'gsc' === $op ) {
			$row = LinkState::get( $id );
			if ( null === $row ) {
				wp_send_json_error( [ 'message' => 'not found' ], 404 );
			}
			$res = ( new GscProvider() )->inspect( (string) $row['to_url'] );
			if ( ! $res['ok'] ) {
				wp_send_json_error( [ 'message' => $res['error'] ] );
			}
			$row = LinkState::set_gsc( $id, $res['coverage'] );
		} else {
			$row = LinkState::check_live( $id );
		}
		if ( null === $row ) {
			wp_send_json_error( [ 'message' => 'not found' ], 404 );
		}

		ob_start();
		self::live_cell( $row );
		$live = (string) ob_get_clean();
		ob_start();
		self::gsc_cell( $row, true );
		$gsc = (string) ob_get_clean();

		wp_send_json_success(
			[
				'live'  => $live,
				'gsc'   => $gsc,
				'fixed' => null !== $row['resolved_at'],
			]
		);
	}

	/* 4. All issues */
	private static function render_issues(): void {
		$snapshot = Repository::latest( Repository::KIND_ISSUES );
		if ( null === $snapshot ) {
			self::empty_state( __( 'All issues (ZIP)', '4wp-seo-helper' ) );
			return;
		}
		$groups = [];
		foreach ( Repository::issue_summary( (int) $snapshot['id'] ) as $row ) {
			$groups[ (string) strtok( (string) $row['issue_code'], '.' ) ][] = $row;
		}
		self::snapshot_line( $snapshot );
		?>
		<table class="widefat forwp-audit__table">
			<thead><tr>
				<th><?php esc_html_e( 'Issue (provider name)', '4wp-seo-helper' ); ?></th>
				<th><?php esc_html_e( 'Severity', '4wp-seo-helper' ); ?></th>
				<th><?php esc_html_e( 'URLs', '4wp-seo-helper' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( IssueCatalog::groups() as $group => $label ) : ?>
				<?php if ( empty( $groups[ $group ] ) ) { continue; } ?>
				<tr class="forwp-audit__group"><td colspan="3"><strong><?php echo esc_html( $label ); ?></strong> <span class="count">(<?php echo esc_html( number_format_i18n( array_sum( array_column( $groups[ $group ], 'n' ) ) ) ); ?>)</span></td></tr>
				<?php foreach ( $groups[ $group ] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $row['raw_code'] ); ?></td>
						<td><span class="forwp-audit__pill is-<?php echo esc_attr( 'error' === $row['severity'] ? 'error' : ( 'warning' === $row['severity'] ? 'warn' : 'muted' ) ); ?>"><?php echo esc_html( (string) $row['severity'] ); ?></span></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row['n'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
