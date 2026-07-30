<?php
/**
 * Koalab Sync — Movement capture (P4).
 *
 * Optional engine that captures price/stock changes made ON THE STORE SIDE (sales, returns,
 * direct edits, third-party plugins) and sends them to Koalab so they appear in the Movements
 * screen. It never blocks the admin: events are coalesced per request and delivered in the
 * background via Action Scheduler (bundled with WooCommerce), batched and signed with HMAC.
 *
 * @package Koalab_Sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Koalab API base (filterable for self-hosted / staging). */
if ( ! defined( 'KOALAB_SYNC_API_URL' ) ) {
	define( 'KOALAB_SYNC_API_URL', KOALAB_SYNC_APP_URL . '/api/v1' );
}

const KOALAB_SYNC_COLLAPSE_THRESHOLD = 1000; // Above this in one request → single "bulk" summary.
const KOALAB_SYNC_DELIVER_CHUNK      = 200;   // Events per delivery batch.
const KOALAB_SYNC_FIELDS             = array( 'regular_price', 'sale_price', 'stock_quantity', 'stock_status' );

/* -------------------------------------------------------------------------
 * Connection state (options)
 * ---------------------------------------------------------------------- */

function koalab_sync_is_connected() {
	return (bool) get_option( 'koalab_sync_connected' ) && get_option( 'koalab_sync_secret' );
}

function koalab_sync_secret() {
	return (string) get_option( 'koalab_sync_secret', '' );
}

function koalab_sync_store_id() {
	return (string) get_option( 'koalab_sync_store_id', '' );
}

function koalab_sync_ingest_url() {
	return (string) get_option( 'koalab_sync_ingest_url', '' );
}

function koalab_sync_clear_connection() {
	delete_option( 'koalab_sync_connected' );
	delete_option( 'koalab_sync_secret' );
	delete_option( 'koalab_sync_store_id' );
	delete_option( 'koalab_sync_ingest_url' );
	delete_option( 'koalab_sync_site' );
}

/* -------------------------------------------------------------------------
 * Pairing — exchange a token for { storeId, ingestSecret, ingestUrl }
 * ---------------------------------------------------------------------- */

function koalab_sync_api_pair( $token ) {
	$res = wp_remote_post(
		KOALAB_SYNC_API_URL . '/plugin/pair',
		array(
			'timeout' => 20,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode(
				array(
					'token'   => $token,
					'siteUrl' => home_url(),
				)
			),
		)
	);

	if ( is_wp_error( $res ) ) {
		return array(
			'ok'    => false,
			'error' => $res->get_error_message(),
		);
	}

	$code = wp_remote_retrieve_response_code( $res );
	$body = json_decode( wp_remote_retrieve_body( $res ), true );

	if ( 200 === (int) $code && ! empty( $body['success'] ) && ! empty( $body['data']['ingestSecret'] ) ) {
		update_option( 'koalab_sync_store_id', sanitize_text_field( $body['data']['storeId'] ) );
		update_option( 'koalab_sync_secret', sanitize_text_field( $body['data']['ingestSecret'] ) );
		update_option( 'koalab_sync_ingest_url', esc_url_raw( $body['data']['ingestUrl'] ) );
		update_option( 'koalab_sync_connected', 1 );
		update_option( 'koalab_sync_site', home_url() );
		return array( 'ok' => true );
	}

	$msg = isset( $body['error']['message'] ) ? $body['error']['message'] : __( 'Pairing failed. Check the code and try again.', 'koalab-sync' );
	return array(
		'ok'    => false,
		'error' => $msg,
	);
}

/* -------------------------------------------------------------------------
 * Anti-echo: ignore changes triggered by Koalab's own writes.
 * Koalab signs its WooCommerce writes with the header X-Koalab-Sync = "t=<unix>,s=<hmac>".
 * ---------------------------------------------------------------------- */

function koalab_sync_is_suppressed() {
	static $cached = null;
	if ( null !== $cached ) {
		return $cached;
	}
	$cached = false;

	if ( empty( $_SERVER['HTTP_X_KOALAB_SYNC'] ) || ! koalab_sync_is_connected() ) {
		return $cached;
	}
	$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_KOALAB_SYNC'] ) );
	if ( ! preg_match( '/t=(\d+),s=(.+)$/', $header, $m ) ) {
		return $cached;
	}
	$ts  = (int) $m[1];
	$sig = $m[2];
	if ( abs( time() - $ts ) > 600 ) {
		return $cached;
	}
	$expected = base64_encode( hash_hmac( 'sha256', 'koalab-sync:' . $ts, koalab_sync_secret(), true ) );
	if ( hash_equals( $expected, $sig ) ) {
		$cached = true;
	}
	return $cached;
}

/* -------------------------------------------------------------------------
 * Origin context — best-effort classification of who made the change.
 * ---------------------------------------------------------------------- */

function koalab_sync_ctx_open( $origin, $order_id = 0 ) {
	$GLOBALS['koalab_sync_ctx']      = $origin;
	$GLOBALS['koalab_sync_order_id'] = (int) $order_id;
}

function koalab_sync_ctx_close() {
	unset( $GLOBALS['koalab_sync_ctx'], $GLOBALS['koalab_sync_order_id'] );
}

function koalab_sync_detect_origin() {
	if ( ! empty( $GLOBALS['koalab_sync_ctx'] ) ) {
		return $GLOBALS['koalab_sync_ctx'];
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return 'api';
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return 'import';
	}
	if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
		return 'scheduled_sale';
	}
	if ( is_admin() ) {
		return 'manual';
	}
	return 'unknown';
}

/* -------------------------------------------------------------------------
 * Event buffer (in-request coalescing)
 * ---------------------------------------------------------------------- */

function koalab_sync_push_event( $product, $field, $old, $new ) {
	if ( ! koalab_sync_is_connected() || koalab_sync_is_suppressed() ) {
		return;
	}
	if ( (string) $old === (string) $new ) {
		return;
	}
	$is_variation = $product->is_type( 'variation' );

	$GLOBALS['koalab_sync_pending'][] = array(
		'eventId'     => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'ev_', true ),
		'wcProductId' => $is_variation ? $product->get_parent_id() : $product->get_id(),
		'variationId' => $is_variation ? $product->get_id() : null,
		'sku'         => $product->get_sku(),
		'name'        => $product->get_name(),
		'field'       => $field,
		'oldValue'    => is_null( $old ) ? null : (string) $old,
		'newValue'    => is_null( $new ) ? null : (string) $new,
		'origin'      => koalab_sync_detect_origin(),
		'orderId'     => ! empty( $GLOBALS['koalab_sync_order_id'] ) ? (int) $GLOBALS['koalab_sync_order_id'] : null,
		'occurredAt'  => time(),
	);
}

/* -------------------------------------------------------------------------
 * Capture hooks
 * ---------------------------------------------------------------------- */

/**
 * Full CRUD save (admin, REST, WP-CLI, third-party plugins, scheduled sales).
 * Prices always; stock/status only when NOT inside an order operation (those are
 * captured with precise old→new + origin by the order hooks below, avoiding double count).
 */
function koalab_sync_capture_product_save( $product ) {
	if ( ! is_a( $product, 'WC_Product' ) ) {
		return;
	}
	$changes = $product->get_changes();
	if ( empty( $changes ) ) {
		return;
	}
	$data       = $product->get_data(); // Values BEFORE the pending changes are applied.
	$in_order   = ! empty( $GLOBALS['koalab_sync_ctx'] );

	foreach ( KOALAB_SYNC_FIELDS as $field ) {
		if ( ! array_key_exists( $field, $changes ) ) {
			continue;
		}
		if ( $in_order && ( 'stock_quantity' === $field || 'stock_status' === $field ) ) {
			continue; // Handled by the order hooks.
		}
		$old = isset( $data[ $field ] ) ? $data[ $field ] : null;
		koalab_sync_push_event( $product, $field, $old, $changes[ $field ] );
	}
}

/** Sale → stock reduced. Reconstruct old from the ordered quantity. */
function koalab_sync_capture_reduce_order_stock( $order ) {
	koalab_sync_emit_order_stock( $order, 'sale', -1 );
}

/** Cancellation → stock restored. */
function koalab_sync_capture_restore_order_stock( $order ) {
	koalab_sync_emit_order_stock( $order, 'return', 1 );
}

function koalab_sync_emit_order_stock( $order, $origin, $direction ) {
	if ( ! is_a( $order, 'WC_Order' ) ) {
		return;
	}
	$GLOBALS['koalab_sync_order_id'] = $order->get_id();
	foreach ( $order->get_items() as $item ) {
		$product = $item->get_product();
		if ( ! $product || ! $product->managing_stock() ) {
			continue;
		}
		$qty = (float) $item->get_quantity();
		if ( $qty <= 0 ) {
			continue;
		}
		$new = $product->get_stock_quantity();          // Already applied at this point.
		$old = null === $new ? null : $new - ( $direction * $qty ); // direction: sale=-1, return=+1.
		koalab_sync_ctx_open( $origin, $order->get_id() );
		koalab_sync_push_event( $product, 'stock_quantity', $old, $new );
	}
	koalab_sync_ctx_close();
}

/** Refund restock → gives old and new directly. */
function koalab_sync_capture_restock_refunded( $product_id, $old_stock, $new_stock, $item_qty = 0, $order = null ) {
	$product = wc_get_product( $product_id );
	if ( ! $product ) {
		return;
	}
	koalab_sync_ctx_open( 'refund', is_a( $order, 'WC_Order' ) ? $order->get_id() : 0 );
	koalab_sync_push_event( $product, 'stock_quantity', $old_stock, $new_stock );
	koalab_sync_ctx_close();
}

/* -------------------------------------------------------------------------
 * Delivery (Action Scheduler → HMAC-signed POST)
 * ---------------------------------------------------------------------- */

function koalab_sync_flush_pending() {
	if ( empty( $GLOBALS['koalab_sync_pending'] ) ) {
		return;
	}
	$events = $GLOBALS['koalab_sync_pending'];
	$GLOBALS['koalab_sync_pending'] = array();

	// Collapse a massive operation into a single summary event.
	if ( count( $events ) > KOALAB_SYNC_COLLAPSE_THRESHOLD ) {
		$events = array(
			array(
				'eventId'     => function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'bulk_', true ),
				'wcProductId' => 0,
				'variationId' => null,
				'sku'         => '',
				'name'        => sprintf(
					/* translators: %d: number of products changed */
					__( 'Bulk update — %d products', 'koalab-sync' ),
					count( $events )
				),
				'field'       => 'stock_quantity',
				'oldValue'    => null,
				'newValue'    => null,
				'origin'      => 'bulk',
				'orderId'     => null,
				'occurredAt'  => time(),
			),
		);
	}

	// Entrega DIRECTA en el shutdown, sin depender de Action Scheduler / WP-Cron (que en muchas
	// tiendas no corre). Con PHP-FPM cerramos primero la respuesta al navegador para no demorar el
	// guardado del admin; luego entregamos en segundo plano (bloqueante + reintentos). Sin FPM,
	// entregamos no-bloqueante (fire-and-forget) para no demorar la respuesta.
	$has_fastcgi = function_exists( 'fastcgi_finish_request' );
	if ( $has_fastcgi ) {
		fastcgi_finish_request();
	}
	foreach ( array_chunk( $events, KOALAB_SYNC_DELIVER_CHUNK ) as $chunk ) {
		koalab_sync_deliver( $chunk, 1, $has_fastcgi );
	}
}

const KOALAB_SYNC_MAX_ATTEMPTS = 5;

function koalab_sync_enqueue_delivery( $events, $attempt = 1, $delay = 0 ) {
	// Entrega inmediata (delay 0): acción ASÍNCRONA de Action Scheduler — corre vía loopback en el
	// shutdown, en segundos, SIN depender de WP-Cron (clave en tiendas de bajo tráfico). Los
	// reintentos usan una acción programada con backoff.
	if ( $delay <= 0 && function_exists( 'as_enqueue_async_action' ) ) {
		as_enqueue_async_action( 'koalab_sync_deliver', array( $events, $attempt ), 'koalab-sync' );
		return;
	}
	$when = time() + (int) $delay;
	if ( function_exists( 'as_schedule_single_action' ) ) {
		as_schedule_single_action( $when, 'koalab_sync_deliver', array( $events, $attempt ), 'koalab-sync' );
	} else {
		wp_schedule_single_event( $when, 'koalab_sync_deliver', array( $events, $attempt ) );
	}
}

/**
 * Deliver a batch to Koalab. On a retryable failure (429/5xx/network) it reschedules itself
 * with exponential backoff, up to KOALAB_SYNC_MAX_ATTEMPTS. Action Scheduler does not retry
 * failed actions on its own, so we drive the backoff explicitly.
 */
function koalab_sync_deliver( $events, $attempt = 1, $blocking = true ) {
	if ( empty( $events ) || ! koalab_sync_is_connected() ) {
		return;
	}
	$url = koalab_sync_ingest_url();
	if ( empty( $url ) ) {
		return;
	}

	$body      = wp_json_encode( array( 'events' => $events ) );
	$timestamp = (string) time();
	$signature = base64_encode( hash_hmac( 'sha256', $timestamp . '.' . $body, koalab_sync_secret(), true ) );

	$res = wp_remote_post(
		$url,
		array(
			'timeout'  => $blocking ? 20 : 0.01,
			'blocking' => (bool) $blocking,
			'headers'  => array(
				'Content-Type'          => 'application/json',
				'X-Koalab-Store'        => koalab_sync_store_id(),
				'X-Koalab-Timestamp'    => $timestamp,
				'X-Koalab-Signature'    => $signature,
				'X-Koalab-Site'         => home_url(),
				'X-Koalab-Plugin-Version' => defined( 'KOALAB_SYNC_VERSION' ) ? KOALAB_SYNC_VERSION : '',
			),
			'body'     => $body,
		)
	);

	// No-bloqueante (fire-and-forget): no podemos comprobar la respuesta ni reintentar.
	if ( ! $blocking ) {
		return;
	}

	$retryable = false;
	if ( is_wp_error( $res ) ) {
		$retryable = true;
	} else {
		$code = (int) wp_remote_retrieve_response_code( $res );
		// 200/202 = ok. 429/5xx = retry. Other 4xx = permanent → drop.
		if ( 429 === $code || $code >= 500 ) {
			$retryable = true;
		}
	}

	if ( $retryable && $attempt < KOALAB_SYNC_MAX_ATTEMPTS ) {
		$delay = min( 3600, 30 * $attempt * $attempt ); // 30s, 120s, 270s, 480s …
		koalab_sync_enqueue_delivery( $events, $attempt + 1, $delay );
	}
}
add_action( 'koalab_sync_deliver', 'koalab_sync_deliver', 10, 2 );

/* -------------------------------------------------------------------------
 * Register capture hooks (only when connected)
 * ---------------------------------------------------------------------- */

add_action(
	'init',
	function () {
		if ( ! koalab_sync_is_connected() ) {
			return;
		}

		// Universal CRUD save (prices always; stock/status when not in an order op).
		// Simple products fire `..._product_object_save`; variations use object_type
		// `product_variation` and fire `..._product_variation_object_save` — hay que enganchar
		// ambos o los cambios de las variaciones nunca se capturan.
		add_action( 'woocommerce_before_product_object_save', 'koalab_sync_capture_product_save', 20, 1 );
		add_action( 'woocommerce_before_product_variation_object_save', 'koalab_sync_capture_product_save', 20, 1 );

		// Order-driven stock: precise old→new + origin.
		add_action( 'woocommerce_reduce_order_stock', 'koalab_sync_capture_reduce_order_stock', 20, 1 );
		add_action( 'woocommerce_restore_order_stock', 'koalab_sync_capture_restore_order_stock', 20, 1 );
		add_action( 'woocommerce_restock_refunded_item', 'koalab_sync_capture_restock_refunded', 20, 5 );

		// Bracket order operations so the CRUD-save handler skips stock (avoids double count).
		$open_sale = function ( $order_id ) {
			koalab_sync_ctx_open( 'sale', $order_id );
		};
		add_action( 'woocommerce_payment_complete', $open_sale, 1, 1 );
		foreach ( array( 'processing', 'completed', 'on-hold' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, $open_sale, 1, 1 );
		}
		add_action( 'woocommerce_order_status_cancelled', function ( $order_id ) {
			koalab_sync_ctx_open( 'return', $order_id );
		}, 1, 1 );
		add_action( 'woocommerce_create_refund', function () {
			koalab_sync_ctx_open( 'refund', 0 );
		}, 1, 0 );

		// Flush the coalesced buffer at the end of the request.
		add_action( 'shutdown', 'koalab_sync_flush_pending', 100 );
	}
);
