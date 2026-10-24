<?php
/**
 * Uninstall cleanup for Koalab Sync.
 *
 * Removes the plugin's options. The connection with Koalab (API keys created
 * via wc-auth) lives in WooCommerce's own API keys table and can be revoked
 * from WooCommerce → Settings → Advanced → REST API, or from the Koalab panel.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Tell Koalab before the secret goes (1.3.0): the connection ends here, and Koalab goes back to
// WooCommerce's own webhooks. Nothing is sent if movement sync was never connected.
require_once __DIR__ . '/includes/signals.php';
koalab_sync_signal_off( 'uninstalled' );
wp_clear_scheduled_hook( KOALAB_SYNC_HEARTBEAT_HOOK );

$koalab_sync_options = array(
	'koalab_sync_show_notice',
	'koalab_sync_connected',
	'koalab_sync_secret',
	'koalab_sync_store_id',
	'koalab_sync_ingest_url',
	'koalab_sync_site',
	'koalab_sync_pair_nonce',
	'koalab_sync_last_error',
	'koalab_sync_last_beat',
);

foreach ( $koalab_sync_options as $koalab_sync_option ) {
	delete_option( $koalab_sync_option );
}

// Batches parked for a retry (1.3.0+), and their scheduled actions.
global $wpdb;
$koalab_sync_parked = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'koalab_sync_retry_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
foreach ( $koalab_sync_parked as $koalab_sync_option ) {
	delete_option( $koalab_sync_option );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'koalab_sync_deliver_parked' );
	as_unschedule_all_actions( 'koalab_sync_deliver' );
}
