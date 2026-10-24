<?php
/**
 * Koalab Sync — heartbeat and «I am being switched off» (1.3.0).
 *
 * While movement sync is connected, Koalab stops listening to WooCommerce's own webhooks for this store:
 * both together would count every change twice. Up to 1.2.0, a plugin deactivated or deleted without
 * disconnecting it first left Koalab believing it was still there, and the store went unheard until the
 * next catalogue import. So the plugin now tells Koalab:
 *
 * - once a day that it is still here (WP-Cron, and an admin visit as a fallback when WP-Cron does not run);
 * - when it is deactivated, deleted, or disconnected from its own page.
 *
 * Each message is signed with the same secret as the movement deliveries, carries nothing about products
 * or customers, and is sent only while movement sync is connected. A Koalab that does not know these
 * routes answers 404, and the plugin ignores it: nothing here may break the store.
 *
 * Self-contained on purpose: `uninstall.php` loads this file alone, without the rest of the plugin.
 *
 * @package Koalab_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'KOALAB_SYNC_HEARTBEAT_HOOK' ) ) {
	define( 'KOALAB_SYNC_HEARTBEAT_HOOK', 'koalab_sync_heartbeat' );
}
/** An admin visit sends the heartbeat itself when the daily one has not gone out for this long (26 h). */
if ( ! defined( 'KOALAB_SYNC_HEARTBEAT_FALLBACK' ) ) {
	define( 'KOALAB_SYNC_HEARTBEAT_FALLBACK', 26 * 3600 );
}

/**
 * The address of a signal, next to the ingest Koalab handed over at pairing (`…/plugin/movements`). Built
 * from it rather than from a constant so a store paired with QA or a local API talks to that same API.
 */
function koalab_sync_signal_url( $route ) {
	$ingest = (string) get_option( 'koalab_sync_ingest_url', '' );
	if ( ! preg_match( '#/movements/?$#', $ingest ) ) {
		return '';
	}
	return preg_replace( '#/movements/?$#', '/' . $route, $ingest );
}

/**
 * Sends one signed signal. Returns the HTTP status, or 0 when nothing was sent or nothing is known
 * (not connected, fire-and-forget, network error). Never throws and never retries.
 */
function koalab_sync_send_signal( $route, $payload, $blocking = true, $timeout = 5 ) {
	$secret = (string) get_option( 'koalab_sync_secret', '' );
	$store  = (string) get_option( 'koalab_sync_store_id', '' );
	$url    = koalab_sync_signal_url( $route );
	if ( ! get_option( 'koalab_sync_connected' ) || '' === $secret || '' === $store || '' === $url ) {
		return 0;
	}
	$body      = wp_json_encode( $payload );
	$timestamp = (string) time();
	$signature = base64_encode( hash_hmac( 'sha256', $timestamp . '.' . $body, $secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

	$res = wp_remote_post(
		$url,
		array(
			'timeout'  => $blocking ? $timeout : 0.01,
			'blocking' => (bool) $blocking,
			'headers'  => array(
				'Content-Type'            => 'application/json',
				'X-Koalab-Store'          => $store,
				'X-Koalab-Timestamp'      => $timestamp,
				'X-Koalab-Signature'      => $signature,
				'X-Koalab-Site'           => home_url(),
				'X-Koalab-Plugin-Version' => defined( 'KOALAB_SYNC_VERSION' ) ? KOALAB_SYNC_VERSION : '',
			),
			'body'     => $body,
		)
	);
	if ( ! $blocking || is_wp_error( $res ) ) {
		return 0;
	}
	return (int) wp_remote_retrieve_response_code( $res );
}

/** The daily «still here». Stamped before sending, so a Koalab that is down is not asked on every admin page. */
function koalab_sync_heartbeat() {
	update_option( 'koalab_sync_last_beat', time(), false );
	return koalab_sync_send_signal( 'heartbeat', array( 'event' => 'heartbeat' ), true, 10 );
}

/** `deactivated`, `uninstalled` or `disconnected`. Short and blocking: it runs once, in an admin action. */
function koalab_sync_signal_off( $reason ) {
	return koalab_sync_send_signal( 'deactivated', array( 'reason' => $reason ), true, 5 );
}

/** Keeps the daily event scheduled while connected —activation hooks do not run on updates— and gone otherwise. */
function koalab_sync_schedule_heartbeat() {
	$next = wp_next_scheduled( KOALAB_SYNC_HEARTBEAT_HOOK );
	if ( get_option( 'koalab_sync_connected' ) && get_option( 'koalab_sync_secret' ) ) {
		if ( ! $next ) {
			wp_schedule_event( time() + 300, 'daily', KOALAB_SYNC_HEARTBEAT_HOOK );
		}
	} elseif ( $next ) {
		wp_clear_scheduled_hook( KOALAB_SYNC_HEARTBEAT_HOOK );
	}
}

/**
 * The fallback for a site whose WP-Cron does not run: an admin page sends the heartbeat once the daily one
 * is 26 h late. After the page has been served when PHP-FPM allows it; otherwise fire-and-forget.
 */
function koalab_sync_heartbeat_fallback() {
	if ( ! get_option( 'koalab_sync_connected' ) || ! get_option( 'koalab_sync_secret' ) ) {
		return;
	}
	if ( time() - (int) get_option( 'koalab_sync_last_beat', 0 ) < KOALAB_SYNC_HEARTBEAT_FALLBACK ) {
		return;
	}
	update_option( 'koalab_sync_last_beat', time(), false );
	add_action( 'shutdown', 'koalab_sync_heartbeat_at_shutdown', 101 );
}

function koalab_sync_heartbeat_at_shutdown() {
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
		koalab_sync_send_signal( 'heartbeat', array( 'event' => 'heartbeat' ), true, 10 );
		return;
	}
	koalab_sync_send_signal( 'heartbeat', array( 'event' => 'heartbeat' ), false );
}

/**
 * Deactivation: the daily event goes, nothing captured in this same request may reach Koalab after the
 * «I am off» (it would read as a sign of life), and Koalab is told.
 */
function koalab_sync_on_deactivate() {
	wp_clear_scheduled_hook( KOALAB_SYNC_HEARTBEAT_HOOK );
	remove_action( 'shutdown', 'koalab_sync_flush_pending', 100 );
	// `admin_init` runs before the deactivation itself, so a late heartbeat may already be queued.
	remove_action( 'shutdown', 'koalab_sync_heartbeat_at_shutdown', 101 );
	$GLOBALS['koalab_sync_pending'] = array();
	koalab_sync_signal_off( 'deactivated' );
}

/** Activation (also after a deactivation): say so at once, so Koalab counts on the plugin again. */
function koalab_sync_on_activate() {
	if ( get_option( 'koalab_sync_connected' ) && get_option( 'koalab_sync_secret' ) ) {
		koalab_sync_heartbeat();
	}
}
