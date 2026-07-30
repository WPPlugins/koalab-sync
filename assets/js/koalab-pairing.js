( function () {
	var data = window.koalabSyncPairing || {};
	var btn    = document.getElementById( 'koalab-open-koalab' );
	var status = document.getElementById( 'koalab-pair-status' );
	if ( ! btn || ! status ) { return; }
	var polling = false;
	function startPolling() {
		if ( polling ) { return; }
		polling = true;
		status.textContent = data.waiting;
		var tries = 0;
		var iv = setInterval( function () {
			tries++;
			fetch( data.ajaxUrl + '?action=koalab_sync_check_pairing&_wpnonce=' + data.nonce, { credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( d ) {
					if ( d && d.connected ) {
						clearInterval( iv );
						status.textContent = data.connected;
						location.reload();
					}
				} )
				.catch( function () {} );
			if ( tries >= 40 ) { clearInterval( iv ); polling = false; status.textContent = ''; }
		}, 3000 );
	}
	btn.addEventListener( 'click', function () { setTimeout( startPolling, 1500 ); } );
} )();
