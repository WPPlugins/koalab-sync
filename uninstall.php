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

$koalab_sync_options = array(
	'koalab_sync_show_notice',
	'koalab_sync_connected',
	'koalab_sync_secret',
	'koalab_sync_store_id',
	'koalab_sync_ingest_url',
	'koalab_sync_site',
	'koalab_sync_pair_nonce',
	'koalab_sync_last_error',
);

foreach ( $koalab_sync_options as $koalab_sync_option ) {
	delete_option( $koalab_sync_option );
}
