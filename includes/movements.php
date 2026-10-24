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
/**
 * «This product does not keep an inventory count», said with a word.
 *
 * When `manage_stock` is switched off WooCommerce empties `stock_quantity` (`validate_props()`), so the
 * change used to travel as «12 → (nothing)», which Koalab cannot tell apart from a value nobody knows and
 * dropped as noise. Since 1.3.0 the plugin says it explicitly, in both directions, with the same token
 * Koalab uses everywhere else (`UNTRACKED_STOCK` in the API). Koalab 14 Oct 2026 also reads the old form.
 */
const KOALAB_SYNC_UNTRACKED          = 'untracked';
/**
 * The product fields whose changes travel to Koalab.
 *
 * Scalar only, and on purpose. A movement is a ledger line — «this went from X to Y» — and it is
 * read in a table next to hundreds of others. A full description or a gallery has no readable
 * before/after in that shape, so those changes belong to the catalogue reconciliation, not here.
 *
 * `sku` is first for a reason: it is the key Koalab matches products by. Changing it in the store
 * silently detaches the product from its catalogue entry, and until now nothing said so.
 */
const KOALAB_SYNC_FIELDS             = array(
	'regular_price',
	'sale_price',
	'stock_quantity',
	'stock_status',
	'sku',
	'name',
	'status',
	'manage_stock',
	'weight',
);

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

/**
 * Flattens a field value into something a ledger line can hold.
 *
 * `manage_stock` arrives as a real boolean and `(string) false` is an empty string — which reads as
 * «the value was removed» instead of «it was off». Anything that is not a scalar is refused
 * outright rather than serialised into noise.
 */
function koalab_sync_scalar( $value ) {
	if ( is_bool( $value ) ) {
		return $value ? 'yes' : 'no';
	}
	if ( is_null( $value ) || is_scalar( $value ) ) {
		return $value;
	}
	return null;
}

function koalab_sync_push_event( $product, $field, $old, $new ) {
	if ( ! koalab_sync_is_connected() || koalab_sync_is_suppressed() ) {
		return;
	}
	if ( (string) $old === (string) $new ) {
		return;
	}
	// A non-scalar that `koalab_sync_scalar` refused. Sending it would put `Array` in the ledger.
	if ( ! is_null( $old ) && ! is_scalar( $old ) ) {
		return;
	}
	if ( ! is_null( $new ) && ! is_scalar( $new ) ) {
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

	if ( array_key_exists( 'stock_quantity', $changes ) ) {
		// This save already reports its stock: the `..._set_stock` hooks below must not report it again.
		$GLOBALS['koalab_sync_stock_seen'][ $product->get_id() ] = true;
	}

	foreach ( KOALAB_SYNC_FIELDS as $field ) {
		if ( ! array_key_exists( $field, $changes ) ) {
			continue;
		}
		if ( $in_order && ( 'stock_quantity' === $field || 'stock_status' === $field ) ) {
			continue; // Handled by the order hooks.
		}
		$old = isset( $data[ $field ] ) ? $data[ $field ] : null;
		$new = $changes[ $field ];
		if ( 'stock_quantity' === $field ) {
			list( $old, $new ) = koalab_sync_stock_pair( $product, $data, $old, $new );
		}
		koalab_sync_push_event( $product, $field, koalab_sync_scalar( $old ), koalab_sync_scalar( $new ) );
	}
}

/**
 * The stock's before/after, with «no inventory control» named instead of left blank.
 *
 * - Switched off: WooCommerce has just emptied the quantity → «N → untracked».
 * - Switched on, on a product that already existed: the quantity appears from nothing → «untracked → N».
 *   A brand-new product also starts from nothing, and that is not a switch, so it keeps its blank.
 */
function koalab_sync_stock_pair( $product, $data, $old, $new ) {
	$was_managed = ! empty( $data['manage_stock'] ) && 'no' !== $data['manage_stock'];
	$is_managed  = (bool) $product->get_manage_stock( 'edit' );
	if ( ! $is_managed && ( null === $new || '' === $new ) ) {
		$new = KOALAB_SYNC_UNTRACKED;
	}
	if ( $is_managed && ! $was_managed && ( null === $old || '' === $old ) && $product->get_id() ) {
		$old = KOALAB_SYNC_UNTRACKED;
	}
	return array( $old, $new );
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

/**
 * Refund restock → gives old and new directly.
 *
 * WooCommerce calls it with `( $product_id, $old_stock, $new_stock, $order, $product )`. Up to 1.2.0 the
 * fourth argument was read as a quantity and the fifth as the order, so the order was never found and the
 * refund reached Koalab without its order number. Whichever of the two is the order is used.
 */
function koalab_sync_capture_restock_refunded( $product_id, $old_stock, $new_stock, $arg4 = null, $arg5 = null ) {
	$product = wc_get_product( $product_id );
	if ( ! $product ) {
		return;
	}
	$order = is_a( $arg4, 'WC_Order' ) ? $arg4 : ( is_a( $arg5, 'WC_Order' ) ? $arg5 : null );
	// WooCommerce restocks a refund item by item and calls this after each one. Closing the context
	// here left the NEXT item's stock write without it, so the `..._set_stock` hooks would report it a
	// second time as a hand edit. The context the refund opened is restored instead.
	$prev_ctx   = isset( $GLOBALS['koalab_sync_ctx'] ) ? $GLOBALS['koalab_sync_ctx'] : null;
	$prev_order = isset( $GLOBALS['koalab_sync_order_id'] ) ? $GLOBALS['koalab_sync_order_id'] : 0;
	koalab_sync_ctx_open( 'refund', $order ? $order->get_id() : 0 );
	koalab_sync_push_event( $product, 'stock_quantity', $old_stock, $new_stock );
	if ( $prev_ctx ) {
		koalab_sync_ctx_open( $prev_ctx, $prev_order );
	} else {
		koalab_sync_ctx_close();
	}
}

/**
 * Stock written straight to the database by `wc_update_product_stock()`.
 *
 * That function updates the quantity with SQL and then loads it into the product as already READ, not as
 * a pending change, so the save that follows has no stock change in it and the CRUD hook above saw
 * nothing. It is the path of WooCommerce's own bulk edit («Products → Bulk actions → Edit → Stock qty»),
 * of the order-item quantity edits in the admin, and of most ERP and stock-sync plugins. Up to 1.2.0
 * those changes never reached Koalab. Read in WooCommerce 11.2.1 (`wc-stock-functions.php`,
 * `class-wc-admin-post-types.php`).
 *
 * The same pair of actions also fires inside an ordinary save that does carry a stock change, and inside
 * every order operation: the first is already reported by the CRUD hook (`koalab_sync_stock_seen`), the
 * second by the order hooks (an open context). Both are skipped, so nothing is counted twice.
 */
function koalab_sync_capture_before_set_stock( $product ) {
	if ( ! is_a( $product, 'WC_Product' ) || ! empty( $GLOBALS['koalab_sync_ctx'] ) ) {
		return;
	}
	if ( ! empty( $GLOBALS['koalab_sync_stock_seen'][ $product->get_id() ] ) ) {
		return;
	}
	$GLOBALS['koalab_sync_stock_before'][ $product->get_id() ] = $product->get_stock_quantity( 'edit' );
}

function koalab_sync_capture_set_stock( $product ) {
	if ( ! is_a( $product, 'WC_Product' ) ) {
		return;
	}
	$id = $product->get_id();
	unset( $GLOBALS['koalab_sync_stock_seen'][ $id ] );
	if ( ! isset( $GLOBALS['koalab_sync_stock_before'] ) || ! array_key_exists( $id, $GLOBALS['koalab_sync_stock_before'] ) ) {
		return;
	}
	$old = $GLOBALS['koalab_sync_stock_before'][ $id ];
	unset( $GLOBALS['koalab_sync_stock_before'][ $id ] );
	if ( ! empty( $GLOBALS['koalab_sync_ctx'] ) ) {
		return;
	}
	koalab_sync_push_event( $product, 'stock_quantity', $old, $product->get_stock_quantity( 'edit' ) );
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

/**
 * Schedules a retry of a batch.
 *
 * The batch itself is parked in an option and only its key travels as the action's argument. Action
 * Scheduler refuses arguments longer than 8,000 characters once JSON-encoded —it logs the exception and
 * schedules nothing— and one event is ~350 characters, so up to 1.2.0 the retry of any batch of more than
 * about twenty events was silently never scheduled: exactly the batches that matter (a sale with many
 * lines, a bulk edit) were lost when Koalab answered with a 5xx.
 */
function koalab_sync_enqueue_delivery( $events, $attempt = 1, $delay = 0 ) {
	$key = 'koalab_sync_retry_' . md5( wp_json_encode( $events ) . '|' . $attempt . '|' . microtime( true ) );
	update_option( $key, $events, false );
	$args = array( $key, $attempt );

	if ( $delay <= 0 && function_exists( 'as_enqueue_async_action' ) ) {
		as_enqueue_async_action( 'koalab_sync_deliver_parked', $args, 'koalab-sync' );
		return;
	}
	$when = time() + (int) $delay;
	if ( function_exists( 'as_schedule_single_action' ) ) {
		as_schedule_single_action( $when, 'koalab_sync_deliver_parked', $args, 'koalab-sync' );
	} else {
		wp_schedule_single_event( $when, 'koalab_sync_deliver_parked', $args );
	}
}

/** Runs a parked retry: takes the batch out of its option (once) and delivers it. */
function koalab_sync_deliver_parked( $key, $attempt = 1 ) {
	if ( ! is_string( $key ) || 0 !== strpos( $key, 'koalab_sync_retry_' ) ) {
		return;
	}
	$events = get_option( $key, null );
	delete_option( $key );
	if ( is_array( $events ) ) {
		koalab_sync_deliver( $events, (int) $attempt );
	}
}
add_action( 'koalab_sync_deliver_parked', 'koalab_sync_deliver_parked', 10, 2 );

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
// Kept for retries scheduled by 1.1.0/1.2.0 before the update, which carry the batch itself.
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

		// Stock written by `wc_update_product_stock()` outside an order: bulk edit, ERPs, other plugins.
		add_action( 'woocommerce_product_before_set_stock', 'koalab_sync_capture_before_set_stock', 20, 1 );
		add_action( 'woocommerce_variation_before_set_stock', 'koalab_sync_capture_before_set_stock', 20, 1 );
		add_action( 'woocommerce_product_set_stock', 'koalab_sync_capture_set_stock', 20, 1 );
		add_action( 'woocommerce_variation_set_stock', 'koalab_sync_capture_set_stock', 20, 1 );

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
		// Every status in which WooCommerce gives a reduced order's units back
		// (`wc_maybe_increase_stock_levels`): cancelled, pending and —since WooCommerce 11.0— failed.
		foreach ( array( 'cancelled', 'pending', 'failed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, function ( $order_id ) {
				koalab_sync_ctx_open( 'return', $order_id );
			}, 1, 1 );
		}
		add_action( 'woocommerce_create_refund', function () {
			koalab_sync_ctx_open( 'refund', 0 );
		}, 1, 0 );

		// Flush the coalesced buffer at the end of the request.
		add_action( 'shutdown', 'koalab_sync_flush_pending', 100 );
	}
);
