<?php
/**
 * Positions admin: tracked queries and one-query checks.
 */

namespace Forwp\SeoHelper\Admin;

use Forwp\SeoHelper\FocusKeywords\Bank;
use Forwp\SeoHelper\FocusKeywords\Schema as FocusSchema;
use Forwp\SeoHelper\Positions\Client;
use Forwp\SeoHelper\Positions\Ideas;
use Forwp\SeoHelper\Positions\Repository;
use Forwp\SeoHelper\Positions\SerperLocales;
use Forwp\SeoHelper\Positions\Settings as PositionsSettings;
use Forwp\SeoHelper\Positions\Target;
use Forwp\SeoHelper\SeoMeta\FocusKeyphrases;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PositionsPage {
	public const AJAX_CHECK   = 'forwp_rt_check';
	public const AJAX_SERP    = 'forwp_rt_serp';
	public const AJAX_IDEA    = 'forwp_rt_idea';
	private const AJAX_NONCE  = 'forwp_rt_ajax';

	public static function handle_load(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		self::process_post();
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$configured = PositionsSettings::is_configured();
		$notice     = get_transient( 'forwp_positions_notice_' . get_current_user_id() );
		$rows       = Repository::list_queries();
		$tab        = self::current_tab();
		$heading_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="28" height="28" fill="none" focusable="false" aria-hidden="true"><path d="M4 19V5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/><path d="M8 16v-5M12 16V8M16 16v-3M20 16V6" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>';
		?>
		<div class="wrap forwp-seo-admin-shell forwp-seo-positions-shell">
			<h1 class="forwp-seo-admin-heading">
				<span class="forwp-seo-admin-heading__icon" aria-hidden="true">
					<?php echo wp_kses( $heading_svg, Page::svg_allowed_html() ); ?>
				</span>
				<span class="forwp-seo-admin-heading__text"><?php esc_html_e( 'Rank Tracker', '4wp-seo-helper' ); ?></span>
			</h1>
			<p class="forwp-seo-admin-lead">
				<?php esc_html_e( 'Each row is a search query in one country. Defaults come from provider settings; override per query. Check one query to store a dated snapshot.', '4wp-seo-helper' ); ?>
			</p>

			<?php
			if ( is_array( $notice ) ) {
				delete_transient( 'forwp_positions_notice_' . get_current_user_id() );
				printf(
					'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
					esc_attr( (string) ( $notice['type'] ?? 'info' ) ),
					esc_html( (string) ( $notice['message'] ?? '' ) )
				);
			}
			?>

			<?php if ( ! $configured ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php esc_html_e( 'No position provider is configured. You can still add queries; checks need a Serper API key.', '4wp-seo-helper' ); ?>
						<a class="button" href="<?php echo esc_url( PositionsSettings::settings_url() ); ?>">
							<?php esc_html_e( 'Open position providers', '4wp-seo-helper' ); ?>
						</a>
					</p>
				</div>
			<?php endif; ?>

			<div class="forwp-seo-admin-app">
				<div class="forwp-seo-tab-panel components-tab-panel">
					<div class="components-tab-panel__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Rank Tracker', '4wp-seo-helper' ); ?>">
						<?php self::render_tab_button( 'queries', __( 'Queries', '4wp-seo-helper' ), $tab ); ?>
						<?php self::render_tab_button( 'related', __( 'Related', '4wp-seo-helper' ), $tab ); ?>
						<button type="button" class="button forwp-seo-rt-add-toggle" aria-expanded="false" aria-controls="forwp-seo-positions-add">
							<?php esc_html_e( '+ Add query', '4wp-seo-helper' ); ?>
						</button>
					</div>

					<div id="forwp-seo-panel-queries" role="tabpanel" class="components-tab-panel__tab-content" aria-labelledby="forwp-seo-tab-queries" <?php echo 'queries' !== $tab ? 'hidden' : ''; ?>>
						<?php self::render_target_card(); ?>
						<?php self::render_queries_panel( $rows, $configured ); ?>
					</div>

					<div id="forwp-seo-panel-related" role="tabpanel" class="components-tab-panel__tab-content" aria-labelledby="forwp-seo-tab-related" <?php echo 'related' !== $tab ? 'hidden' : ''; ?>>
						<?php self::render_related_panel( $rows ); ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'queries';

		return 'related' === $tab ? 'related' : 'queries';
	}

	private static function render_tab_button( string $id, string $label, string $active_tab ): void {
		$active = $id === $active_tab;
		printf(
			'<button type="button" role="tab" id="forwp-seo-tab-%1$s" class="components-button components-tab-panel__tabs-item forwp-seo-tab%2$s" data-tab="%1$s" aria-selected="%3$s" aria-controls="forwp-seo-panel-%1$s" tabindex="%4$d">%5$s</button>',
			esc_attr( $id ),
			$active ? ' is-active' : '',
			$active ? 'true' : 'false',
			$active ? 0 : -1,
			esc_html( $label )
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private static function render_queries_panel( array $rows, bool $configured ): void {
		$slices_by_query  = Repository::daily_slices();
		?>
			<section class="forwp-seo-positions-add forwp-seo-rt-add" id="forwp-seo-positions-add" hidden>
				<form method="post" class="forwp-seo-positions-add__form">
					<?php wp_nonce_field( 'forwp_positions_add', 'forwp_positions_add_nonce' ); ?>
					<input type="hidden" name="forwp_positions_action" value="add" />
					<div class="forwp-seo-field forwp-seo-positions-add__query">
						<label class="forwp-seo-field__label" for="forwp_positions_query"><?php esc_html_e( 'Query', '4wp-seo-helper' ); ?></label>
						<input type="text" class="regular-text" name="forwp_positions_query" id="forwp_positions_query" required maxlength="512" placeholder="<?php esc_attr_e( 'Search phrase…', '4wp-seo-helper' ); ?>" />
					</div>
					<?php LocaleCombo::render_country( 'forwp_positions_gl', PositionsSettings::get_gl() ); ?>
					<?php LocaleCombo::render_language( 'forwp_positions_hl', PositionsSettings::get_hl() ); ?>
					<div class="forwp-seo-positions-add__submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Add query', '4wp-seo-helper' ); ?></button>
					</div>
				</form>
			</section>

			<?php
			$dates = self::slice_dates( $slices_by_query );
			?>

			<div class="forwp-seo-rt-scroll">
				<table class="widefat forwp-seo-rt-table">
					<thead>
						<tr>
							<td class="forwp-seo-rt-fix forwp-seo-rt-fix--cb check-column">
								<label class="screen-reader-text" for="forwp-rt-cb-all"><?php esc_html_e( 'Select all', '4wp-seo-helper' ); ?></label>
								<input type="checkbox" id="forwp-rt-cb-all" />
							</td>
							<th class="forwp-seo-rt-fix forwp-seo-rt-fix--update"><span class="screen-reader-text"><?php esc_html_e( 'Update', '4wp-seo-helper' ); ?></span></th>
							<th class="forwp-seo-rt-fix forwp-seo-rt-fix--delete"><span class="screen-reader-text"><?php esc_html_e( 'Delete', '4wp-seo-helper' ); ?></span></th>
							<th class="forwp-seo-rt-fix forwp-seo-rt-fix--query"><?php esc_html_e( 'Query', '4wp-seo-helper' ); ?></th>
							<th class="forwp-seo-rt-fix forwp-seo-rt-fix--geo"><?php esc_html_e( 'Geo', '4wp-seo-helper' ); ?></th>
							<?php foreach ( $dates as $date ) : ?>
								<th class="forwp-seo-rt-date" title="<?php echo esc_attr( $date ); ?>"><?php echo esc_html( mysql2date( 'm.d', $date ) ); ?></th>
							<?php endforeach; ?>
							<th class="forwp-seo-rt-fill" aria-hidden="true"></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $rows ) ) : ?>
							<tr>
								<td colspan="<?php echo esc_attr( (string) ( 6 + count( $dates ) ) ); ?>"><?php esc_html_e( 'No queries yet. Add one above.', '4wp-seo-helper' ); ?></td>
							</tr>
						<?php endif; ?>
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$id      = (int) $row['id'];
							$gl_code = SerperLocales::normalize_gl( (string) $row['gl'] );
							$hl_code = SerperLocales::normalize_hl( (string) $row['hl'] );
							$by_date = [];
							foreach ( $slices_by_query[ $id ] ?? [] as $slice ) {
								$by_date[ $slice['date'] ] = $slice;
							}
							?>
							<tr>
								<th scope="row" class="forwp-seo-rt-fix forwp-seo-rt-fix--cb check-column">
									<label class="screen-reader-text" for="forwp-rt-cb-<?php echo esc_attr( (string) $id ); ?>"><?php echo esc_html( (string) $row['query_text'] ); ?></label>
									<input type="checkbox" class="forwp-rt-cb" id="forwp-rt-cb-<?php echo esc_attr( (string) $id ); ?>" value="<?php echo esc_attr( (string) $id ); ?>" />
								</th>
								<td class="forwp-seo-rt-fix forwp-seo-rt-fix--update">
									<button type="button" class="forwp-seo-positions-check__btn" data-rt-update="<?php echo esc_attr( (string) $id ); ?>" title="<?php esc_attr_e( 'Update', '4wp-seo-helper' ); ?>" <?php disabled( ! $configured ); ?>>
										<span class="dashicons dashicons-update" aria-hidden="true"></span>
										<span class="screen-reader-text"><?php esc_html_e( 'Update', '4wp-seo-helper' ); ?></span>
									</button>
								</td>
								<td class="forwp-seo-rt-fix forwp-seo-rt-fix--delete">
									<form method="post" class="forwp-seo-positions-delete" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this query and its check history?', '4wp-seo-helper' ) ); ?>');">
										<?php wp_nonce_field( 'forwp_positions_delete', 'forwp_positions_delete_nonce' ); ?>
										<input type="hidden" name="forwp_positions_action" value="delete" />
										<input type="hidden" name="query_id" value="<?php echo esc_attr( (string) $id ); ?>" />
										<button type="submit" class="forwp-seo-positions-delete__btn" title="<?php esc_attr_e( 'Delete', '4wp-seo-helper' ); ?>">
											<span class="dashicons dashicons-trash" aria-hidden="true"></span>
											<span class="screen-reader-text"><?php esc_html_e( 'Delete', '4wp-seo-helper' ); ?></span>
										</button>
									</form>
								</td>
								<td class="forwp-seo-rt-fix forwp-seo-rt-fix--query">
									<span class="forwp-seo-positions-query" title="<?php echo esc_attr( (string) $row['query_text'] ); ?>"><?php echo esc_html( (string) $row['query_text'] ); ?></span>
								</td>
								<td class="forwp-seo-rt-fix forwp-seo-rt-fix--geo">
									<span title="<?php echo esc_attr( SerperLocales::country_label( $gl_code ) . ' · ' . SerperLocales::language_label( $hl_code ) ); ?>">
										<?php echo esc_html( SerperLocales::flag( $gl_code ) ); ?><sup class="forwp-seo-rt-hl"><?php echo esc_html( $hl_code ); ?></sup>
									</span>
								</td>
								<?php foreach ( $dates as $date ) : ?>
									<?php $slice = $by_date[ $date ] ?? null; ?>
									<td class="forwp-seo-rt-date">
										<?php if ( $slice && '' !== $slice['error'] ) : ?>
											<span class="forwp-seo-rt-pos forwp-seo-rt-pos--error" title="<?php echo esc_attr( mysql2date( 'Y-m-d H:i', (string) $slice['checked_at'] ) . ' — ' . $slice['error'] ); ?>">×</span>
										<?php elseif ( $slice ) : ?>
											<button type="button" class="forwp-seo-rt-pos" data-rt-serp="<?php echo esc_attr( (string) $slice['check_id'] ); ?>"><?php echo esc_html( self::slice_label( $slice ) ); ?></button>
										<?php else : ?>
											-
										<?php endif; ?>
									</td>
								<?php endforeach; ?>
								<td class="forwp-seo-rt-fill" aria-hidden="true"></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<div class="forwp-seo-positions-bulk forwp-seo-positions-bulk--bottom" id="forwp-rt-bulk">
				<label for="forwp-rt-depth"><?php esc_html_e( 'Depth', '4wp-seo-helper' ); ?></label>
				<?php self::render_depth_select( 'forwp_rt_depth', Client::DEFAULT_PAGES, 'forwp-rt-depth' ); ?>
				<button type="button" class="button" id="forwp-rt-bulk-check" disabled data-configured="<?php echo $configured ? '1' : '0'; ?>">
					<?php esc_html_e( 'Update selected', '4wp-seo-helper' ); ?>
				</button>
				<span class="forwp-seo-positions-bulk__status" id="forwp-rt-bulk-status" aria-live="polite"></span>
			</div>
			<?php self::print_script(); ?>
		<?php
	}

	/**
	 * All measurement dates across queries, newest first (one column each).
	 *
	 * @param array<int, list<array<string, mixed>>> $slices_by_query
	 * @return list<string>
	 */
	private static function slice_dates( array $slices_by_query ): array {
		$dates = [];
		foreach ( $slices_by_query as $slices ) {
			foreach ( $slices as $slice ) {
				$dates[ (string) $slice['date'] ] = true;
			}
		}
		$dates = array_keys( $dates );
		rsort( $dates );
		return $dates;
	}

	/**
	 * "6" when found, ">30" when the site was not in the checked depth.
	 *
	 * @param array<string, mixed> $slice
	 */
	private static function slice_label( array $slice ): string {
		if ( null !== $slice['position'] ) {
			return (string) (int) $slice['position'];
		}
		// Depth checked = whole SERP pages (Google sometimes returns 9 results on a page).
		$pages = max( 1, (int) ceil( (int) $slice['depth'] / Client::PAGE_SIZE ) );
		return '>' . ( $pages * Client::PAGE_SIZE );
	}

	/**
	 * One query check (row Update and bulk run these one by one, so long batches do not time out).
	 */
	public static function ajax_check(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::AJAX_NONCE, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', '4wp-seo-helper' ) ], 403 );
		}
		$row = Repository::get( isset( $_POST['query_id'] ) ? (int) $_POST['query_id'] : 0 );
		if ( ! $row ) {
			wp_send_json_error( [ 'message' => __( 'Query not found.', '4wp-seo-helper' ) ] );
		}
		$result = Client::check_query(
			(string) $row['query_text'],
			(string) $row['gl'],
			(string) $row['hl'],
			isset( $_POST['depth'] ) ? (int) $_POST['depth'] : Client::DEFAULT_PAGES
		);
		Repository::save_check( (int) $row['id'], $result );
		if ( empty( $result['ok'] ) ) {
			$message = (string) ( $result['error'] ?? '' );
			self::set_notice(
				'error',
				/* translators: 1: query, 2: error */
				sprintf( __( 'Update failed for “%1$s”: %2$s', '4wp-seo-helper' ), (string) $row['query_text'], $message )
			);
			wp_send_json_error( [ 'message' => $message ] );
		}
		wp_send_json_success();
	}

	/**
	 * SERP of one stored check (hover on a position cell).
	 */
	public static function ajax_serp(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::AJAX_NONCE, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', '4wp-seo-helper' ) ], 403 );
		}
		$check = Repository::get_check( isset( $_POST['check_id'] ) ? (int) $_POST['check_id'] : 0 );
		if ( ! $check ) {
			wp_send_json_error( [ 'message' => __( 'Check not found.', '4wp-seo-helper' ) ] );
		}
		$organic = Client::organic_from_payload( (string) $check['payload'] );
		ob_start();
		?>
		<p class="forwp-seo-positions-preview__title"><?php echo esc_html( (string) $check['query_text'] . ' · ' . mysql2date( 'Y-m-d H:i', (string) $check['checked_at'] ) ); ?></p>
		<?php if ( [] === $organic ) : ?>
			<p class="forwp-seo-rt-serp__empty"><?php esc_html_e( 'No organic results stored.', '4wp-seo-helper' ); ?></p>
		<?php else : ?>
			<ol class="forwp-seo-positions-preview__list">
				<?php foreach ( $organic as $hit ) : ?>
					<?php $link = (string) ( $hit['link'] ?? '' ); ?>
					<li class="<?php echo ! empty( $hit['ours'] ) ? 'is-ours' : ''; ?>">
						<span class="forwp-seo-positions-preview__rank"><?php echo esc_html( (string) (int) $hit['rank'] ); ?></span>
						<span class="forwp-seo-positions-preview__body">
							<span class="forwp-seo-positions-preview__hit"><?php echo esc_html( (string) $hit['title'] ); ?></span>
							<a href="<?php echo esc_url( $link ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( Target::link_label( $link ) ); ?></a>
						</span>
					</li>
				<?php endforeach; ?>
			</ol>
		<?php endif; ?>
		<?php
		$ideas = Client::ideas_from_payload( (string) $check['payload'] );
		$paa   = [];
		foreach ( (array) $ideas['people_also_ask'] as $item ) {
			$question = is_array( $item ) ? trim( (string) ( $item['question'] ?? '' ) ) : trim( (string) $item );
			if ( '' !== $question ) {
				$paa[] = $question;
			}
		}
		$groups = [
			__( 'People also ask', '4wp-seo-helper' )  => $paa,
			__( 'Related searches', '4wp-seo-helper' ) => (array) $ideas['related_searches'],
		];
		foreach ( $groups as $label => $phrases ) :
			if ( [] === $phrases ) {
				continue;
			}
			?>
			<p class="forwp-seo-rt-serp__label"><?php echo esc_html( $label ); ?></p>
			<ul class="forwp-seo-rt-serp__ideas">
				<?php foreach ( $phrases as $phrase ) : ?>
					<li><?php echo esc_html( (string) $phrase ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php
		endforeach;
		wp_send_json_success( [ 'html' => (string) ob_get_clean() ] );
	}

	private static function print_script(): void {
		$config = [
			'url'      => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( self::AJAX_NONCE ),
			'check'    => self::AJAX_CHECK,
			'serp'     => self::AJAX_SERP,
			/* translators: 1: current, 2: total */
			'checking' => __( 'Updating %1$d / %2$d…', '4wp-seo-helper' ),
			/* translators: 1: updated, 2: failed */
			'done'     => __( 'Done: %1$d updated, %2$d failed. Reloading…', '4wp-seo-helper' ),
			/* translators: %d: number of queries */
			'confirm'  => __( 'Update %d queries? Each update uses Serper credits.', '4wp-seo-helper' ),
		];
		?>
		<script>
		( function ( c ) {
			var fmt = function ( s ) {
				var args = Array.prototype.slice.call( arguments, 1 );
				return s.replace( /%(\d)\$d|%d/g, function ( m, n ) { return n ? args[ n - 1 ] : args[ 0 ]; } );
			};
			var all = document.getElementById( 'forwp-rt-cb-all' );
			var btn = document.getElementById( 'forwp-rt-bulk-check' );
			var status = document.getElementById( 'forwp-rt-bulk-status' );
			var depth = document.querySelector( '.forwp-rt-depth' );
			var busy = false;
			var boxes = function () { return Array.prototype.slice.call( document.querySelectorAll( '.forwp-rt-cb' ) ); };
			var checked = function () { return boxes().filter( function ( el ) { return el.checked; } ); };
			var sync = function () {
				var n = checked().length;
				btn.disabled = busy || n < 1 || '1' !== btn.getAttribute( 'data-configured' );
				if ( all ) {
					all.checked = n > 0 && n === boxes().length;
					all.indeterminate = n > 0 && n < boxes().length;
				}
			};
			var run = function ( ids ) {
				busy = true;
				sync();
				var ok = 0, bad = 0, i = 0, last = '';
				var next = function () {
					if ( i >= ids.length ) {
						status.textContent = fmt( c.done, ok, bad ) + ( last ? ' ' + last : '' );
						window.location.reload();
						return;
					}
					status.textContent = fmt( c.checking, i + 1, ids.length );
					var body = new FormData();
					body.append( 'action', c.check );
					body.append( 'nonce', c.nonce );
					body.append( 'query_id', ids[ i ] );
					body.append( 'depth', depth ? depth.value : 1 );
					fetch( c.url, { method: 'POST', credentials: 'same-origin', body: body } )
						.then( function ( r ) { return r.json(); } )
						.then( function ( res ) {
							if ( res && res.success ) { ok++; } else { bad++; last = ( res && res.data && res.data.message ) || ''; }
						} )
						.catch( function () { bad++; } )
						.then( function () { i++; next(); } );
				};
				next();
			};
			if ( all ) {
				all.addEventListener( 'change', function () {
					boxes().forEach( function ( el ) { el.checked = all.checked; } );
					sync();
				} );
			}
			document.addEventListener( 'change', function ( e ) {
				if ( e.target.classList && e.target.classList.contains( 'forwp-rt-cb' ) ) sync();
			} );
			btn.addEventListener( 'click', function () {
				var ids = checked().map( function ( el ) { return el.value; } );
				if ( ids.length && window.confirm( fmt( c.confirm, ids.length ) ) ) run( ids );
			} );
			document.addEventListener( 'click', function ( e ) {
				var b = e.target.closest && e.target.closest( '[data-rt-update]' );
				if ( b && ! busy ) {
					b.disabled = true;
					run( [ b.getAttribute( 'data-rt-update' ) ] );
				}
			} );
			// "+ Add query" in the tab bar opens the compact add form.
			var addBtn = document.querySelector( '.forwp-seo-rt-add-toggle' );
			var addBox = document.getElementById( 'forwp-seo-positions-add' );
			if ( addBtn && addBox ) {
				addBtn.addEventListener( 'click', function () {
					var open = addBox.hidden;
					addBox.hidden = ! open;
					addBtn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
					var queriesTab = document.getElementById( 'forwp-seo-tab-queries' );
					if ( open && queriesTab && 'true' !== queriesTab.getAttribute( 'aria-selected' ) ) queriesTab.click();
					if ( open ) { var q = document.getElementById( 'forwp_positions_query' ); if ( q ) q.focus(); }
				} );
			}

			// SERP of the check behind a position cell, next to that cell.
			var pop = document.createElement( 'div' );
			pop.className = 'forwp-seo-rt-serp forwp-seo-positions-preview__panel';
			pop.hidden = true;
			document.body.appendChild( pop );
			var cache = {}, cur = null, hideTimer = null;
			var place = function ( cell ) {
				var r = cell.getBoundingClientRect();
				var w = pop.offsetWidth || 400, h = pop.offsetHeight || 300;
				var left = r.right + 6;
				if ( left + w > window.innerWidth - 8 ) left = Math.max( 8, r.left - w - 6 );
				var top = Math.max( 8, Math.min( r.top - 8, window.innerHeight - h - 8 ) );
				pop.style.left = left + 'px';
				pop.style.top = top + 'px';
			};
			var show = function ( cell ) {
				clearTimeout( hideTimer );
				var id = cell.getAttribute( 'data-rt-serp' );
				cur = id;
				pop.hidden = false;
				if ( cache[ id ] ) {
					pop.innerHTML = cache[ id ];
					place( cell );
					return;
				}
				pop.innerHTML = '<p class="forwp-seo-rt-serp__empty">…</p>';
				place( cell );
				var body = new FormData();
				body.append( 'action', c.serp );
				body.append( 'nonce', c.nonce );
				body.append( 'check_id', id );
				fetch( c.url, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						cache[ id ] = res && res.success ? res.data.html : '<p class="forwp-seo-rt-serp__empty">' + ( ( res && res.data && res.data.message ) || 'Error' ) + '</p>';
						if ( cur === id ) { pop.innerHTML = cache[ id ]; place( cell ); }
					} );
			};
			var hide = function () { hideTimer = setTimeout( function () { pop.hidden = true; cur = null; }, 200 ); };
			document.querySelectorAll( '[data-rt-serp]' ).forEach( function ( cell ) {
				cell.addEventListener( 'mouseenter', function () { show( cell ); } );
				cell.addEventListener( 'focus', function () { show( cell ); } );
				cell.addEventListener( 'mouseleave', hide );
				cell.addEventListener( 'blur', hide );
			} );
			pop.addEventListener( 'mouseenter', function () { clearTimeout( hideTimer ); } );
			pop.addEventListener( 'mouseleave', hide );
			document.querySelector( '.forwp-seo-rt-scroll' ) && document.querySelector( '.forwp-seo-rt-scroll' ).addEventListener( 'scroll', function () { pop.hidden = true; cur = null; } );
			sync();
		}( <?php echo wp_json_encode( $config ); ?> ) );
		</script>
		<?php
	}

	/**
	 * Lookup data for idea rows: source queries, tracked phrases, Focus keywords.
	 *
	 * @return array{queries: array<int, array<string, mixed>>, tracked: array<string, bool>, focus: array<string, bool>}
	 */
	private static function ideas_context(): array {
		$queries = [];
		$tracked = [];
		foreach ( Repository::list_tracked() as $row ) {
			$queries[ (int) $row['id'] ] = $row;
			$tracked[ FocusKeyphrases::normalize_key( (string) $row['query_text'] ) ] = true;
		}

		$focus = [];
		if ( FocusSchema::tables_exist() ) {
			global $wpdb;
			$table = FocusSchema::keywords_table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $wpdb->get_col( "SELECT phrase_key FROM {$table}" ) as $key ) {
				$focus[ (string) $key ] = true;
			}
		}

		return [
			'queries' => $queries,
			'tracked' => $tracked,
			'focus'   => $focus,
		];
	}

	/**
	 * @param array<string, mixed> $idea
	 * @param array<string, mixed> $ctx
	 * @return array{tracked: bool, focus: bool, hidden: bool, new: bool}
	 */
	private static function idea_status( array $idea, array $ctx ): array {
		$key     = FocusKeyphrases::normalize_key( (string) $idea['phrase'] );
		$tracked = isset( $ctx['tracked'][ $key ] );
		$focus   = isset( $ctx['focus'][ $key ] );
		$hidden  = ! empty( $idea['hidden'] );

		return [
			'tracked' => $tracked,
			'focus'   => $focus,
			'hidden'  => $hidden,
			'new'     => ! $tracked && ! $focus && ! $hidden,
		];
	}

	/**
	 * @param list<array<string, mixed>> $rows Unused; kept for the render() call.
	 */
	private static function render_related_panel( array $rows ): void {
		unset( $rows );
		$ctx   = self::ideas_context();
		$ideas = Ideas::list_all();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$f_type   = isset( $_GET['ri_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['ri_type'] ) ) : '';
		$f_status = isset( $_GET['ri_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['ri_status'] ) ) : 'new';
		$f_source = isset( $_GET['ri_source'] ) ? absint( $_GET['ri_source'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $f_type, [ '', Ideas::KIND_PAA, Ideas::KIND_RELATED ], true ) ) {
			$f_type = '';
		}
		$statuses = [
			'new'     => __( 'New', '4wp-seo-helper' ),
			'tracked' => __( 'In Rank Tracker', '4wp-seo-helper' ),
			'focus'   => __( 'In Focus keywords', '4wp-seo-helper' ),
			'hidden'  => __( 'Hidden', '4wp-seo-helper' ),
			'all'     => __( 'All', '4wp-seo-helper' ),
		];
		if ( ! isset( $statuses[ $f_status ] ) ) {
			$f_status = 'new';
		}

		$counts  = array_fill_keys( array_keys( $statuses ), 0 );
		$visible = [];
		foreach ( $ideas as $idea ) {
			if ( '' !== $f_type && $f_type !== $idea['kind'] ) {
				continue;
			}
			if ( $f_source > 0 && ! in_array( $f_source, $idea['source_ids'], true ) ) {
				continue;
			}
			$st = self::idea_status( $idea, $ctx );
			++$counts['all'];
			foreach ( [ 'new', 'tracked', 'focus', 'hidden' ] as $k ) {
				if ( $st[ $k ] ) {
					++$counts[ $k ];
				}
			}
			if ( 'all' === $f_status || $st[ $f_status ] ) {
				$visible[] = $idea;
			}
		}
		?>
		<form method="get" class="forwp-seo-ri-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : 'forwp-seo-positions' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>" />
			<input type="hidden" name="tab" value="related" />
			<select name="ri_status" aria-label="<?php esc_attr_e( 'Status', '4wp-seo-helper' ); ?>">
				<?php foreach ( $statuses as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $f_status, $value ); ?>><?php echo esc_html( $label . ' (' . $counts[ $value ] . ')' ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="ri_type" aria-label="<?php esc_attr_e( 'Type', '4wp-seo-helper' ); ?>">
				<option value=""><?php esc_html_e( 'All types', '4wp-seo-helper' ); ?></option>
				<option value="<?php echo esc_attr( Ideas::KIND_PAA ); ?>" <?php selected( $f_type, Ideas::KIND_PAA ); ?>><?php esc_html_e( 'People also ask', '4wp-seo-helper' ); ?></option>
				<option value="<?php echo esc_attr( Ideas::KIND_RELATED ); ?>" <?php selected( $f_type, Ideas::KIND_RELATED ); ?>><?php esc_html_e( 'Related searches', '4wp-seo-helper' ); ?></option>
			</select>
			<select name="ri_source" aria-label="<?php esc_attr_e( 'Source query', '4wp-seo-helper' ); ?>">
				<option value="0"><?php esc_html_e( 'All source queries', '4wp-seo-helper' ); ?></option>
				<?php foreach ( $ctx['queries'] as $qid => $q ) : ?>
					<option value="<?php echo esc_attr( (string) $qid ); ?>" <?php selected( $f_source, $qid ); ?>><?php echo esc_html( $q['query_text'] . ' · ' . strtoupper( (string) $q['gl'] ) . ' ' . $q['hl'] ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', '4wp-seo-helper' ); ?></button>
		</form>

		<?php if ( [] === $visible ) : ?>
			<p class="forwp-seo-admin-muted">
				<?php
				echo 0 === $counts['all']
					? esc_html__( 'Nothing yet. Update a query to collect People also ask and Related searches.', '4wp-seo-helper' )
					: esc_html__( 'No ideas match this filter.', '4wp-seo-helper' );
				?>
			</p>
		<?php else : ?>
			<div class="forwp-seo-ri-scroll">
				<table class="widefat forwp-seo-ri-table" data-ri-filter="<?php echo esc_attr( $f_status ); ?>">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Phrase', '4wp-seo-helper' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', '4wp-seo-helper' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Source', '4wp-seo-helper' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Seen', '4wp-seo-helper' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', '4wp-seo-helper' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', '4wp-seo-helper' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $visible as $idea ) {
							self::render_idea_row( $idea, $ctx );
						}
						?>
					</tbody>
				</table>
			</div>
			<?php self::print_ideas_script(); ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param array<string, mixed> $idea
	 * @param array<string, mixed> $ctx
	 */
	private static function render_idea_row( array $idea, array $ctx ): void {
		$st      = self::idea_status( $idea, $ctx );
		$is_paa  = Ideas::KIND_PAA === $idea['kind'];
		$sources = [];
		foreach ( (array) $idea['source_ids'] as $sid ) {
			if ( isset( $ctx['queries'][ (int) $sid ] ) ) {
				$sources[] = $ctx['queries'][ (int) $sid ];
			}
		}
		$first     = $sources[0] ?? null;
		$last_seen = (string) ( $idea['last_seen_at'] ?? '' );
		?>
		<tr data-ri-id="<?php echo esc_attr( (string) (int) $idea['id'] ); ?>" class="<?php echo $st['new'] ? 'is-new' : ''; ?>">
			<td class="forwp-seo-ri-phrase"><?php echo esc_html( (string) $idea['phrase'] ); ?></td>
			<td><span class="forwp-seo-ri-type forwp-seo-ri-type--<?php echo esc_attr( (string) $idea['kind'] ); ?>"><?php echo esc_html( $is_paa ? 'PAA' : __( 'Related', '4wp-seo-helper' ) ); ?></span></td>
			<td class="forwp-seo-ri-source">
				<?php if ( null === $first ) : ?>
					<span class="forwp-seo-admin-muted">—</span>
				<?php else : ?>
					<?php
					$more_titles = [];
					foreach ( array_slice( $sources, 1 ) as $src ) {
						$more_titles[] = $src['query_text'] . ' · ' . strtoupper( (string) $src['gl'] ) . ' ' . $src['hl'];
					}
					?>
					<span><?php echo esc_html( (string) $first['query_text'] ); ?></span>
					<span class="forwp-seo-ri-geo" title="<?php echo esc_attr( SerperLocales::country_label( (string) $first['gl'] ) . ' · ' . SerperLocales::language_label( (string) $first['hl'] ) ); ?>"><?php echo esc_html( SerperLocales::flag( (string) $first['gl'] ) ); ?><sup class="forwp-seo-rt-hl"><?php echo esc_html( (string) $first['hl'] ); ?></sup></span>
					<?php if ( [] !== $more_titles ) : ?>
						<span class="forwp-seo-ri-more" title="<?php echo esc_attr( implode( "\n", $more_titles ) ); ?>">+<?php echo esc_html( (string) count( $more_titles ) ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
			</td>
			<td class="forwp-seo-ri-seen" title="<?php echo esc_attr( $last_seen ); ?>">
				<?php echo esc_html( (int) $idea['seen_count'] . '× · ' . ( '' !== $last_seen ? mysql2date( 'm.d', $last_seen ) : '—' ) ); ?>
			</td>
			<td class="forwp-seo-ri-status">
				<?php if ( $st['new'] ) : ?>
					<span class="forwp-seo-ri-badge forwp-seo-ri-badge--new"><?php esc_html_e( 'new', '4wp-seo-helper' ); ?></span>
				<?php endif; ?>
				<?php if ( $st['tracked'] ) : ?>
					<span class="forwp-seo-ri-badge"><?php esc_html_e( 'Rank Tracker', '4wp-seo-helper' ); ?></span>
				<?php endif; ?>
				<?php if ( $st['focus'] ) : ?>
					<span class="forwp-seo-ri-badge"><?php esc_html_e( 'Focus', '4wp-seo-helper' ); ?></span>
				<?php endif; ?>
				<?php if ( $st['hidden'] ) : ?>
					<span class="forwp-seo-ri-badge forwp-seo-ri-badge--hidden"><?php esc_html_e( 'hidden', '4wp-seo-helper' ); ?></span>
				<?php endif; ?>
			</td>
			<td class="forwp-seo-ri-actions">
				<?php if ( ! $st['tracked'] ) : ?>
					<?php
					$gl = null !== $first ? (string) $first['gl'] : PositionsSettings::get_gl();
					$hl = null !== $first ? (string) $first['hl'] : PositionsSettings::get_hl();
					?>
					<button type="button" class="button button-small" data-ri-op="track" title="<?php echo esc_attr( sprintf( /* translators: 1: country code, 2: language code */ __( 'Add to Rank Tracker: %1$s · %2$s', '4wp-seo-helper' ), strtoupper( $gl ), $hl ) ); ?>"><?php esc_html_e( '+ Rank Tracker', '4wp-seo-helper' ); ?></button>
				<?php endif; ?>
				<?php if ( ! $st['focus'] ) : ?>
					<button type="button" class="button button-small" data-ri-op="focus"><?php esc_html_e( '+ Focus', '4wp-seo-helper' ); ?></button>
				<?php endif; ?>
				<?php if ( $st['hidden'] ) : ?>
					<button type="button" class="button-link" data-ri-op="unhide"><?php esc_html_e( 'Show', '4wp-seo-helper' ); ?></button>
				<?php elseif ( ! $st['tracked'] && ! $st['focus'] ) : ?>
					<button type="button" class="button-link" data-ri-op="hide"><?php esc_html_e( 'Hide', '4wp-seo-helper' ); ?></button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	public static function ajax_idea(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::AJAX_NONCE, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', '4wp-seo-helper' ) ], 403 );
		}
		$idea = Ideas::get( isset( $_POST['idea_id'] ) ? absint( $_POST['idea_id'] ) : 0 );
		if ( ! $idea ) {
			wp_send_json_error( [ 'message' => __( 'Idea not found.', '4wp-seo-helper' ) ] );
		}
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		$ctx = self::ideas_context();

		if ( 'track' === $op ) {
			$first = null;
			foreach ( (array) $idea['source_ids'] as $sid ) {
				if ( isset( $ctx['queries'][ (int) $sid ] ) ) {
					$first = $ctx['queries'][ (int) $sid ];
					break;
				}
			}
			$id = Repository::add_query(
				(string) $idea['phrase'],
				null !== $first ? (string) $first['gl'] : PositionsSettings::get_gl(),
				null !== $first ? (string) $first['hl'] : PositionsSettings::get_hl()
			);
			if ( is_wp_error( $id ) ) {
				wp_send_json_error( [ 'message' => $id->get_error_message() ] );
			}
		} elseif ( 'focus' === $op ) {
			Bank::upsert_phrases( [ (string) $idea['phrase'] ] );
		} elseif ( 'hide' === $op || 'unhide' === $op ) {
			Ideas::set_hidden( (int) $idea['id'], 'hide' === $op );
		} else {
			wp_send_json_error( [ 'message' => __( 'Unknown action.', '4wp-seo-helper' ) ] );
		}

		$idea = Ideas::get( (int) $idea['id'] );
		$ctx  = self::ideas_context();
		$st   = self::idea_status( (array) $idea, $ctx );
		ob_start();
		self::render_idea_row( (array) $idea, $ctx );
		wp_send_json_success(
			[
				'row'    => (string) ob_get_clean(),
				'status' => $st,
			]
		);
	}

	private static function print_ideas_script(): void {
		$config = [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'action'  => self::AJAX_IDEA,
			'nonce'   => wp_create_nonce( self::AJAX_NONCE ),
		];
		?>
		<script>
		( function ( cfg ) {
			var table = document.querySelector( '.forwp-seo-ri-table' );
			if ( ! table ) { return; }
			var filter = table.getAttribute( 'data-ri-filter' );
			table.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest( '[data-ri-op]' );
				if ( ! btn ) { return; }
				var tr = btn.closest( 'tr' );
				var body = new FormData();
				body.append( 'action', cfg.action );
				body.append( 'nonce', cfg.nonce );
				body.append( 'op', btn.getAttribute( 'data-ri-op' ) );
				body.append( 'idea_id', tr.getAttribute( 'data-ri-id' ) );
				tr.querySelectorAll( 'button' ).forEach( function ( b ) { b.disabled = true; } );
				fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( ! res || ! res.success ) {
							tr.querySelectorAll( 'button' ).forEach( function ( b ) { b.disabled = false; } );
							window.console && console.warn( res && res.data && res.data.message );
							btn.title = ( res && res.data && res.data.message ) || 'Error';
							btn.classList.add( 'is-error' );
							return;
						}
						var tmp = document.createElement( 'tbody' );
						tmp.innerHTML = res.data.row.trim();
						var fresh = tmp.firstElementChild;
						var keep = 'all' === filter || res.data.status[ filter ];
						if ( ! keep ) { fresh.classList.add( 'is-done' ); }
						tr.replaceWith( fresh );
					} );
			} );
		}( <?php echo wp_json_encode( $config ); ?> ) );
		</script>
		<?php
	}

	private static function render_target_card(): void {
		$property = Target::property();
		$host     = Target::host();
		$url      = Target::settings_url();
		?>
		<div class="forwp-seo-positions-target <?php echo '' === $property ? 'is-missing' : ''; ?>">
			<?php if ( '' === $property ) : ?>
				<p>
					<?php esc_html_e( 'No Search Console property selected — we do not know which domain to find in the SERP.', '4wp-seo-helper' ); ?>
					<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Set property', '4wp-seo-helper' ); ?></a>
				</p>
			<?php else : ?>
				<p>
					<?php esc_html_e( 'Looking for', '4wp-seo-helper' ); ?>
					<code title="<?php echo esc_attr( $property ); ?>"><?php echo esc_html( '' !== $host ? $host : $property ); ?></code>
					<span class="forwp-seo-admin-muted"><?php echo esc_html( $property ); ?></span>
					<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Search Console', '4wp-seo-helper' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_depth_select( string $name, int $selected, string $class ): void {
		$selected = Client::normalize_pages( $selected );
		?>
		<select name="<?php echo esc_attr( $name ); ?>" class="<?php echo esc_attr( $class ); ?>" title="<?php esc_attr_e( 'SERP depth. Extra pages are requested only if this site is missing from the previous page.', '4wp-seo-helper' ); ?>">
			<?php for ( $pages = 1; $pages <= Client::MAX_PAGES; $pages++ ) : ?>
				<option value="<?php echo esc_attr( (string) $pages ); ?>" <?php selected( $selected, $pages ); ?>>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: last rank included (10, 20, … 50) */
							__( 'Top %d', '4wp-seo-helper' ),
							$pages * Client::PAGE_SIZE
						)
					);
					?>
				</option>
			<?php endfor; ?>
		</select>
		<?php
	}

	/**
	 * @param list<array{rank: int, title: string, link: string, snippet: string, ours: bool}> $organic
	 * @param mixed $fallback Stored first site_position.
	 */
	private static function render_site_positions( array $organic, $fallback ): void {
		$hits = Client::ours_hits( $organic );
		if ( [] === $hits ) {
			$rank = (int) $fallback;
			echo $rank > 0 ? esc_html( (string) $rank ) : '—';
			return;
		}

		echo '<ul class="forwp-seo-positions-ours">';
		foreach ( $hits as $hit ) {
			$path = (string) ( $hit['path'] ?? '/' );
			$link = (string) ( $hit['link'] ?? '' );
			echo '<li>';
			echo '<span class="forwp-seo-positions-ours__rank">' . esc_html( (string) (int) $hit['rank'] ) . '</span>';
			if ( '' !== $link ) {
				echo ' <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $path ) . '</a>';
			} else {
				echo ' <span>' . esc_html( $path ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	private static function process_post(): void {
		$action = isset( $_POST['forwp_positions_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['forwp_positions_action'] ) ) : '';
		if ( '' === $action ) {
			return;
		}

		if ( 'add' === $action ) {
			check_admin_referer( 'forwp_positions_add', 'forwp_positions_add_nonce' );
			$result = Repository::add_query(
				(string) wp_unslash( $_POST['forwp_positions_query'] ?? '' ),
				(string) wp_unslash( $_POST['forwp_positions_gl'] ?? PositionsSettings::get_gl() ),
				(string) wp_unslash( $_POST['forwp_positions_hl'] ?? PositionsSettings::get_hl() )
			);
			if ( is_wp_error( $result ) ) {
				self::set_notice( 'error', $result->get_error_message() );
			} else {
				self::set_notice( 'success', __( 'Query added.', '4wp-seo-helper' ) );
			}
			wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::POSITIONS_PAGE_SLUG ) );
			exit;
		}

		if ( 'check' === $action ) {
			check_admin_referer( 'forwp_positions_check', 'forwp_positions_check_nonce' );
			$query_id = isset( $_POST['query_id'] ) ? (int) $_POST['query_id'] : 0;
			$row      = Repository::get( $query_id );
			if ( ! $row ) {
				self::set_notice( 'error', __( 'Query not found.', '4wp-seo-helper' ) );
				wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::POSITIONS_PAGE_SLUG ) );
				exit;
			}

			$result = Client::check_query(
				(string) $row['query_text'],
				(string) $row['gl'],
				(string) $row['hl'],
				(int) ( $_POST['forwp_positions_depth'] ?? Client::DEFAULT_PAGES )
			);
			Repository::save_check( $query_id, $result );

			$when   = mysql2date( 'Y-m-d H:i', (string) $result['checked_at'] ) ?: (string) $result['checked_at'];
			$target = (string) ( $result['target_property'] ?? Target::property() );
			if ( ! empty( $result['ok'] ) ) {
				self::set_notice(
					'success',
					'' !== $target
						? sprintf(
							/* translators: 1: datetime, 2: GSC property, 3: max rank searched */
							__( 'Checked %1$s for %2$s (top %3$d).', '4wp-seo-helper' ),
							$when,
							$target,
							(int) ( $result['depth'] ?? Client::PAGE_SIZE )
						)
						: sprintf(
							/* translators: %s: datetime */
							__( 'Checked %s.', '4wp-seo-helper' ),
							$when
						)
				);
			} else {
				self::set_notice(
					'error',
					sprintf(
						/* translators: 1: datetime, 2: error */
						__( 'Check at %1$s failed: %2$s', '4wp-seo-helper' ),
						$when,
						(string) ( $result['error'] ?? '' )
					)
				);
			}

			wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::POSITIONS_PAGE_SLUG ) );
			exit;
		}

		if ( 'delete' === $action ) {
			check_admin_referer( 'forwp_positions_delete', 'forwp_positions_delete_nonce' );
			$query_id = isset( $_POST['query_id'] ) ? (int) $_POST['query_id'] : 0;
			if ( Repository::delete_query( $query_id ) ) {
				self::set_notice( 'success', __( 'Query deleted.', '4wp-seo-helper' ) );
			} else {
				self::set_notice( 'error', __( 'Could not delete the query.', '4wp-seo-helper' ) );
			}
			wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::POSITIONS_PAGE_SLUG ) );
			exit;
		}
	}

	private static function set_notice( string $type, string $message ): void {
		set_transient(
			'forwp_positions_notice_' . get_current_user_id(),
			[
				'type'    => $type,
				'message' => $message,
			],
			MINUTE_IN_SECONDS
		);
	}
}
