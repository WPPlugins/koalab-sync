<?php
/**
 * Plugin Name:       Koalab Sync for WooCommerce
 * Plugin URI:        https://koalab.tech
 * Description:       Optional companion for Koalab Sync: sends your store's price and stock changes to Koalab in seconds, each with its cause. Koalab works without it, through WooCommerce's own webhooks.
 * Version:           1.3.1
 * Author:            Koalab
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       koalab-sync
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:  11.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'KOALAB_SYNC_VERSION', '1.3.1' );

/**
 * A dónde habla el plugin. Producción por defecto, que es lo que instala un comerciante.
 *
 * Se puede fijar antes desde `wp-config.php` para apuntarlo a QA o a una API local. Sin esta
 * guarda no se podía: el valor estaba escrito en duro, así que el plugin sólo sabía hablar con
 * producción y no había forma de probarlo de punta a punta sin editar su código. Definirlo fuera
 * además provocaba un aviso de PHP por redefinir una constante.
 *
 * No cambia nada para quien lo instala desde WordPress.org: si nadie lo define antes, vale lo mismo
 * que valía.
 */
if ( ! defined( 'KOALAB_SYNC_APP_URL' ) ) {
	define( 'KOALAB_SYNC_APP_URL', 'https://koalab.tech' );
}

// Movement capture engine (P4) — optional store-side change tracking.
require_once plugin_dir_path( __FILE__ ) . 'includes/movements.php';
// Heartbeat and «I am being switched off», while movement sync is connected (1.3.0).
require_once plugin_dir_path( __FILE__ ) . 'includes/signals.php';

/**
 * Spanish and Portuguese, bundled, for sites whose locale has no language pack yet.
 *
 * WordPress loads the language pack from translate.wordpress.org by itself (WP 4.6+, matched by the plugin slug), and
 * that stays the main channel: it reaches every site without a release. A pack only exists once a locale's Stable
 * strings are 90% approved, and every Spanish locale is its own (es_CO, es_MX, es_AR…, with no fallback between
 * them), so a Colombian store saw the plugin in English. This steps in only when the site's locale has no pack, and
 * maps every Spanish locale to one file and every Portuguese one to Brazil's. The same .po files are what gets imported
 * into translate.wordpress.org (`languages/`).
 */
add_action( 'init', 'koalab_sync_load_bundled_translations', 1 );
function koalab_sync_load_bundled_translations() {
	$locale = determine_locale();
	$lang   = strtolower( substr( $locale, 0, 2 ) );
	if ( 'es' !== $lang && 'pt' !== $lang ) {
		return;
	}
	// An official language pack for this locale wins.
	foreach ( array( 'mo', 'l10n.php' ) as $ext ) {
		if ( is_readable( WP_LANG_DIR . '/plugins/koalab-sync-' . $locale . '.' . $ext ) ) {
			return;
		}
	}
	$file = 'es' === $lang ? 'koalab-sync-es.mo' : 'koalab-sync-pt_BR.mo';
	load_textdomain( 'koalab-sync', plugin_dir_path( __FILE__ ) . 'languages/' . $file, $locale );
}

/**
 * Declare compatibility with WooCommerce HPOS (custom order tables).
 */
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

/**
 * On activation: flag the welcome notice.
 */
register_activation_hook( __FILE__, function () {
	update_option( 'koalab_sync_show_notice', 1 );
	koalab_sync_on_activate();
} );

/**
 * On deactivation: tell Koalab, so it goes back to WooCommerce's own webhooks at once instead of waiting
 * for a heartbeat that will not come. See includes/signals.php.
 */
register_deactivation_hook( __FILE__, 'koalab_sync_on_deactivate' );

add_action( KOALAB_SYNC_HEARTBEAT_HOOK, 'koalab_sync_heartbeat' );
add_action( 'init', 'koalab_sync_schedule_heartbeat' );
add_action( 'admin_init', 'koalab_sync_heartbeat_fallback' );

/**
 * Map the site locale to a Koalab landing locale path (es / en / pt).
 */
function koalab_sync_locale_path() {
	$locale = get_locale();
	if ( 0 === strpos( $locale, 'es' ) ) {
		return 'es';
	}
	if ( 0 === strpos( $locale, 'pt' ) ) {
		return 'pt';
	}
	return 'en';
}

/**
 * Build the URL to create an account (store domain prefilled + UTM).
 */
function koalab_sync_signup_url() {
	return add_query_arg(
		array(
			'utm_source' => 'wp-plugin',
			'utm_medium' => 'referral',
			'domain'     => rawurlencode( home_url() ),
		),
		KOALAB_SYNC_APP_URL . '/signup'
	);
}

/**
 * Build the URL to connect this store for existing accounts.
 */
function koalab_sync_connect_url() {
	return add_query_arg(
		array(
			'utm_source' => 'wp-plugin',
			'domain'     => rawurlencode( home_url() ),
		),
		KOALAB_SYNC_APP_URL . '/channels'
	);
}

/**
 * Admin menu: page under WooCommerce.
 */
add_action( 'admin_menu', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	add_submenu_page(
		'woocommerce',
		__( 'Koalab Sync', 'koalab-sync' ),
		__( 'Koalab Sync', 'koalab-sync' ),
		'manage_woocommerce',
		'koalab-sync',
		'koalab_sync_render_admin_page'
	);
}, 60 );

/**
 * Enqueue the pairing script (and its dynamic data) only on our admin page.
 */
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'woocommerce_page_koalab-sync' !== $hook ) {
		return;
	}
	wp_enqueue_script(
		'koalab-sync-pairing',
		plugins_url( 'assets/js/koalab-pairing.js', __FILE__ ),
		array(),
		KOALAB_SYNC_VERSION,
		true
	);
	wp_localize_script(
		'koalab-sync-pairing',
		'koalabSyncPairing',
		array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'koalab_sync_check' ),
			'waiting'   => __( 'Waiting for confirmation in Koalab…', 'koalab-sync' ),
			'connected' => __( 'Connected! Reloading…', 'koalab-sync' ),
		)
	);
} );

/**
 * "Connect store" quick link on the plugins list row.
 */
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	$url   = admin_url( 'admin.php?page=koalab-sync' );
	$extra = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Connect store', 'koalab-sync' ) . '</a>';
	array_unshift( $links, $extra );
	return $links;
} );

/**
 * Welcome notice after activation (persistently dismissible).
 */
add_action( 'admin_notices', function () {
	if ( ! get_option( 'koalab_sync_show_notice' ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	// Don't show the notice on our own page.
	if ( isset( $_GET['page'] ) && 'koalab-sync' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}
	$dismiss_url = wp_nonce_url(
		add_query_arg( 'koalab_sync_dismiss_notice', '1' ),
		'koalab_sync_dismiss_notice'
	);
	?>
	<div class="notice notice-info">
		<p>
			<strong><?php esc_html_e( 'Koalab Sync is ready.', 'koalab-sync' ); ?></strong>
			<?php esc_html_e( 'Connect your store to update prices and stock in bulk from your supplier price lists.', 'koalab-sync' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=koalab-sync' ) ); ?>">
				<?php esc_html_e( 'Connect my store', 'koalab-sync' ); ?>
			</a>
			&nbsp;|&nbsp;
			<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'koalab-sync' ); ?></a>
		</p>
	</div>
	<?php
} );

/**
 * Handle the persistent dismissal of the welcome notice.
 */
add_action( 'admin_init', function () {
	if ( ! isset( $_GET['koalab_sync_dismiss_notice'] ) ) {
		return;
	}
	check_admin_referer( 'koalab_sync_dismiss_notice' );
	if ( current_user_can( 'manage_woocommerce' ) ) {
		delete_option( 'koalab_sync_show_notice' );
	}
	wp_safe_redirect( remove_query_arg( array( 'koalab_sync_dismiss_notice', '_wpnonce' ) ) );
	exit;
} );

/**
 * Handle the movement-sync pairing actions (code, deep link, check, disconnect).
 */
add_action( 'admin_init', function () {
	if ( empty( $_REQUEST['koalab_sync_action'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	check_admin_referer( 'koalab_sync_movements' );

	$action   = sanitize_text_field( wp_unslash( $_REQUEST['koalab_sync_action'] ) );
	$redirect = admin_url( 'admin.php?page=koalab-sync' );

	if ( 'pair_code' === $action ) {
		$code = isset( $_POST['koalab_code'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['koalab_code'] ) ) ) : '';
		$res  = koalab_sync_api_pair( $code );
		if ( ! $res['ok'] ) {
			update_option( 'koalab_sync_last_error', $res['error'] );
		}
		$redirect = add_query_arg( 'koalab_paired', $res['ok'] ? '1' : '0', $redirect );
	} elseif ( 'pair_link_start' === $action ) {
		$nonce = wp_generate_password( 24, false, false );
		update_option( 'koalab_sync_pair_nonce', $nonce );
		$deep = add_query_arg(
			array(
				'pair'       => $nonce,
				'domain'     => rawurlencode( home_url() ),
				'utm_source' => 'wp-plugin',
			),
			KOALAB_SYNC_APP_URL . '/channels'
		);
		// External redirect to the Koalab app: whitelist its host so wp_safe_redirect() allows it.
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) {
				$host = wp_parse_url( KOALAB_SYNC_APP_URL, PHP_URL_HOST );
				if ( $host ) {
					$hosts[] = $host;
				}
				return $hosts;
			}
		);
		wp_safe_redirect( $deep );
		exit;
	} elseif ( 'pair_link_check' === $action ) {
		$nonce = get_option( 'koalab_sync_pair_nonce', '' );
		$res   = $nonce ? koalab_sync_api_pair( $nonce ) : array( 'ok' => false, 'error' => __( 'No pending connection.', 'koalab-sync' ) );
		if ( ! $res['ok'] ) {
			update_option( 'koalab_sync_last_error', $res['error'] );
		}
		$redirect = add_query_arg( 'koalab_paired', $res['ok'] ? '1' : 'pending', $redirect );
	} elseif ( 'disconnect' === $action ) {
		// Up to 1.2.0 Koalab never heard about this and kept ignoring WooCommerce's own webhooks.
		koalab_sync_signal_off( 'disconnected' );
		koalab_sync_clear_connection();
		wp_clear_scheduled_hook( KOALAB_SYNC_HEARTBEAT_HOOK );
		delete_option( 'koalab_sync_pair_nonce' );
		$redirect = add_query_arg( 'koalab_disconnected', '1', $redirect );
	}

	wp_safe_redirect( $redirect );
	exit;
} );

/**
 * AJAX: comprueba/canjea el emparejamiento pendiente (usado por el auto-poll de la Opción B).
 * Devuelve { connected: bool }. El canje real ocurre en Koalab; aquí solo se intenta con el nonce.
 */
add_action( 'wp_ajax_koalab_sync_check_pairing', function () {
	check_ajax_referer( 'koalab_sync_check' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json( array( 'connected' => false ) );
	}
	if ( koalab_sync_is_connected() ) {
		wp_send_json( array( 'connected' => true ) );
	}
	$nonce = get_option( 'koalab_sync_pair_nonce', '' );
	if ( $nonce ) {
		$res = koalab_sync_api_pair( $nonce );
		wp_send_json( array( 'connected' => ! empty( $res['ok'] ) ) );
	}
	wp_send_json( array( 'connected' => false ) );
} );

/**
 * Render the "Movement sync" section (optional plugin capture) inside the admin page.
 */
function koalab_sync_render_movements_section() {
	$connected = koalab_sync_is_connected();
	$nonce     = get_option( 'koalab_sync_pair_nonce', '' );
	$paired    = isset( $_GET['koalab_paired'] ) ? sanitize_text_field( wp_unslash( $_GET['koalab_paired'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	?>
	<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:24px 32px;margin-top:16px;">
		<h2 style="margin-top:0;font-size:1.2em;">
			<?php esc_html_e( 'Movement sync (optional)', 'koalab-sync' ); ?>
		</h2>
		<p style="font-size:14px;color:#50575e;max-width:620px;">
			<?php esc_html_e( 'Koalab keeps working without this: WooCommerce\'s own webhooks already tell it about sales and price and stock edits within minutes. With movement sync, every change made in your store arrives in seconds, labelled with its exact time and cause — sale, refund, hand edit, import or another plugin — and SKU, name, status and weight changes are recorded too.', 'koalab-sync' ); ?>
		</p>

		<?php if ( '1' === $paired ) : ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Store connected for movement sync.', 'koalab-sync' ); ?></p></div>
		<?php elseif ( 'pending' === $paired ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Not confirmed yet. Approve the connection in Koalab, then click “Check connection”.', 'koalab-sync' ); ?></p></div>
		<?php elseif ( '0' === $paired ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( get_option( 'koalab_sync_last_error', __( 'Could not connect. Try again.', 'koalab-sync' ) ) ); ?></p></div>
		<?php endif; ?>

		<?php if ( $connected ) : ?>
			<p style="font-size:14px;color:#1d2327;margin-top:16px;">
				<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#22c55e;margin-right:6px;"></span>
				<strong><?php esc_html_e( 'Connected', 'koalab-sync' ); ?></strong>
				&nbsp;·&nbsp; <?php echo esc_html( koalab_sync_store_id() ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'koalab_sync_action', 'disconnect', admin_url( 'admin.php?page=koalab-sync' ) ), 'koalab_sync_movements' ) ); ?>"
				   class="button button-secondary"
				   onclick="return confirm('<?php echo esc_js( __( 'Disconnect movement sync?', 'koalab-sync' ) ); ?>');">
					<?php esc_html_e( 'Disconnect', 'koalab-sync' ); ?>
				</a>
			</p>
		<?php else : ?>
			<div style="display:flex;flex-wrap:wrap;gap:24px;margin-top:16px;">
				<!-- Option A: one-time code -->
				<div style="flex:1;min-width:260px;">
					<h3 style="font-size:1em;margin:0 0 8px;"><?php esc_html_e( 'Option A — Enter a code', 'koalab-sync' ); ?></h3>
					<p style="font-size:13px;color:#50575e;margin:0 0 8px;">
						<?php esc_html_e( 'In Koalab, go to Channels → Configure → Plugin tab, generate a connection code and paste it here.', 'koalab-sync' ); ?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=koalab-sync' ) ); ?>">
						<?php wp_nonce_field( 'koalab_sync_movements' ); ?>
						<input type="hidden" name="koalab_sync_action" value="pair_code" />
						<input type="text" name="koalab_code" placeholder="XXXX-XXXX" required
						       style="text-transform:uppercase;letter-spacing:1px;width:160px;" />
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Connect', 'koalab-sync' ); ?></button>
					</form>
				</div>

				<!-- Option B: deep link (new tab + auto-detect) -->
				<div style="flex:1;min-width:260px;">
					<h3 style="font-size:1em;margin:0 0 8px;"><?php esc_html_e( 'Option B — Connect from Koalab', 'koalab-sync' ); ?></h3>
					<p style="font-size:13px;color:#50575e;margin:0 0 8px;">
						<?php esc_html_e( 'Opens Koalab in a new tab. Just confirm the store there — this page detects it automatically, no need to come back and click anything.', 'koalab-sync' ); ?>
					</p>
					<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'koalab_sync_action', 'pair_link_start', admin_url( 'admin.php?page=koalab-sync' ) ), 'koalab_sync_movements' ) ); ?>"
					   id="koalab-open-koalab" target="_blank" rel="noopener"
					   class="button button-primary"><?php esc_html_e( 'Open Koalab', 'koalab-sync' ); ?></a>
					<span id="koalab-pair-status" style="margin-left:10px;font-size:13px;color:#50575e;"></span>
					<p style="margin-top:10px;">
						<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'koalab_sync_action', 'pair_link_check', admin_url( 'admin.php?page=koalab-sync' ) ), 'koalab_sync_movements' ) ); ?>"
						   style="font-size:12px;color:#787c82;"><?php esc_html_e( 'Already confirmed? Check now', 'koalab-sync' ); ?></a>
					</p>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Render the admin page.
 */
function koalab_sync_render_admin_page() {
	$signup_url  = koalab_sync_signup_url();
	$connect_url = koalab_sync_connect_url();
	$site_url    = home_url();
	?>
	<div class="wrap" style="max-width: 760px;">
		<h1 style="display:flex;align-items:center;gap:8px;">
			<?php esc_html_e( 'Koalab Sync', 'koalab-sync' ); ?>
		</h1>

		<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:28px 32px;margin-top:16px;">
			<h2 style="margin-top:0;font-size:1.35em;">
				<?php esc_html_e( 'Update your entire catalog from your supplier\'s price list', 'koalab-sync' ); ?>
			</h2>
			<p style="font-size:14px;color:#50575e;max-width:560px;">
				<?php esc_html_e( 'Upload the Excel or CSV file your supplier sends you, apply your profit margin automatically, preview every change and update hundreds of products in minutes. If something goes wrong, revert everything with one click.', 'koalab-sync' ); ?>
			</p>

			<ul style="font-size:14px;color:#1d2327;line-height:2;margin:16px 0;">
				<li>✓ <?php esc_html_e( 'Bulk update prices, sale prices and stock from Excel/CSV', 'koalab-sync' ); ?></li>
				<li>✓ <?php esc_html_e( 'Automatic markup, rounding and min/max price rules', 'koalab-sync' ); ?></li>
				<li>✓ <?php esc_html_e( 'Preview and alerts before anything touches your store', 'koalab-sync' ); ?></li>
				<li>✓ <?php esc_html_e( 'One-click revert of any update', 'koalab-sync' ); ?></li>
				<li>✓ <?php esc_html_e( 'Runs in the cloud — zero load added to your site', 'koalab-sync' ); ?></li>
			</ul>

			<h3 style="font-size:1.05em;"><?php esc_html_e( 'How it works', 'koalab-sync' ); ?></h3>
			<ol style="font-size:14px;color:#50575e;line-height:1.9;">
				<li><?php esc_html_e( 'Create your free Koalab account (no credit card required).', 'koalab-sync' ); ?></li>
				<li><?php esc_html_e( 'Authorize access to your store — one click, no copying API keys.', 'koalab-sync' ); ?></li>
				<li><?php esc_html_e( 'Upload your price list and update your catalog.', 'koalab-sync' ); ?></li>
			</ol>

			<p style="margin-top:24px;">
				<a href="<?php echo esc_url( $signup_url ); ?>" target="_blank" rel="noopener"
				   class="button button-primary button-hero">
					<?php esc_html_e( 'Create free account & connect', 'koalab-sync' ); ?>
				</a>
				&nbsp;
				<a href="<?php echo esc_url( $connect_url ); ?>" target="_blank" rel="noopener"
				   class="button button-secondary button-hero">
					<?php esc_html_e( 'I already have an account', 'koalab-sync' ); ?>
				</a>
			</p>

			<p style="font-size:12px;color:#787c82;margin-top:16px;">
				<?php
				printf(
					/* translators: %s: store URL */
					esc_html__( 'Your store (%s) will be connected securely using WooCommerce\'s official authorization flow. Koalab never sees your WordPress password.', 'koalab-sync' ),
					esc_html( $site_url )
				);
				?>
			</p>
		</div>

		<?php koalab_sync_render_movements_section(); ?>

		<p style="font-size:12px;color:#787c82;margin-top:12px;">
			<a href="<?php echo esc_url( KOALAB_SYNC_APP_URL . '/' . koalab_sync_locale_path() ); ?>" target="_blank" rel="noopener">koalab.tech</a>
			· <?php esc_html_e( 'Questions? Write to us at', 'koalab-sync' ); ?> <a href="mailto:support@koalab.tech">support@koalab.tech</a>
		</p>
	</div>
	<?php
}
