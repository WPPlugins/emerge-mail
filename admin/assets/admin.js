( function () {
	'use strict';

	var data = window.emergeMailAdmin || {};

	function bindDisconnectConfirm() {
		var buttons = document.querySelectorAll( '[data-emerge-confirm]' );
		if ( ! buttons.length ) {
			return;
		}
		Array.prototype.forEach.call( buttons, function ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				var message = btn.getAttribute( 'data-emerge-confirm' );
				if ( message && ! window.confirm( message ) ) {
					e.preventDefault();
				}
			} );
		} );
	}

	function bindDeactivateConfirm() {
		if ( ! data.basename || ! data.deactivateMessage ) {
			return;
		}
		var row = document.querySelector( 'tr[data-plugin="' + data.basename + '"]' );
		if ( ! row ) {
			return;
		}
		var link = row.querySelector( '.deactivate a' );
		if ( ! link ) {
			return;
		}
		link.addEventListener( 'click', function ( e ) {
			if ( ! window.confirm( data.deactivateMessage ) ) {
				e.preventDefault();
			}
		} );
	}

	function bindOAuthPopupLaunchers() {
		var links = document.querySelectorAll( '[data-emerge-oauth-popup]' );
		if ( ! links.length ) {
			return;
		}
		Array.prototype.forEach.call( links, function ( link ) {
			link.addEventListener( 'click', function ( e ) {
				var popupUrl = link.getAttribute( 'data-emerge-oauth-popup' );
				if ( ! popupUrl ) {
					return;
				}
				// Don't intercept middle-click / cmd+click / ctrl+click — let
				// the browser handle "open in new tab" using the regular href.
				if ( e.metaKey || e.ctrlKey || e.shiftKey || 1 === e.button ) {
					return;
				}
				e.preventDefault();
				var width  = 520;
				var height = 720;
				var left   = ( window.screen && window.screen.width  ? ( window.screen.width  - width  ) / 2 : 0 );
				var top    = ( window.screen && window.screen.height ? ( window.screen.height - height ) / 2 : 0 );
				var features = 'width=' + width
					+ ',height=' + height
					+ ',left=' + Math.max( 0, Math.round( left ) )
					+ ',top=' + Math.max( 0, Math.round( top ) )
					+ ',resizable=yes,scrollbars=yes,status=no,menubar=no,toolbar=no,location=no';
				var popup;
				try {
					popup = window.open( popupUrl, 'emerge-mail-oauth', features );
				} catch ( err ) {
					popup = null;
				}
				if ( ! popup || popup.closed ) {
					// Popup blocked — fall through to the regular href so
					// the user still gets a working OAuth flow.
					window.location.href = link.href;
					return;
				}
				try {
					popup.focus();
				} catch ( err ) {}
			} );
		} );
	}

	// Popup OAuth completion. The popup finishes on our OWN admin page (same
	// origin), where PHP exchanges the code, saves the connection, and renders a
	// self-closing page that signals this opener to reload. We listen two ways:
	//  - a same-origin `storage` event — robust, because it fires even when the
	//    provider consent screen's Cross-Origin-Opener-Policy has severed
	//    window.opener (so a direct postMessage never arrives);
	//  - a `message` from the completion page — the fast path when the opener
	//    link survived.
	function bindOAuthCompletionListener() {
		var reloaded = false;

		function reloadToSettings() {
			if ( reloaded ) {
				return;
			}
			reloaded = true;
			var url = window.location.pathname + '?' + ( new URLSearchParams( { page: 'emerge-mail' } ).toString() );
			window.location.replace( url );
		}

		// Clear any stale signal so an old value can't trigger a spurious reload.
		try { window.localStorage.removeItem( 'emerge-mail-oauth-complete' ); } catch ( e ) {}

		window.addEventListener( 'message', function ( event ) {
			if ( event.origin !== window.location.origin ) {
				return;
			}
			var msg = event.data;
			if ( ! msg || 'emerge-mail-oauth-complete' !== msg.type ) {
				return;
			}
			reloadToSettings();
		} );

		window.addEventListener( 'storage', function ( event ) {
			if ( 'emerge-mail-oauth-complete' !== event.key || ! event.newValue ) {
				return;
			}
			try { window.localStorage.removeItem( 'emerge-mail-oauth-complete' ); } catch ( e ) {}
			reloadToSettings();
		} );
	}

	// A checkbox with data-emerge-reveal="<id>" shows/hides that element as
	// it's toggled (e.g. Throttle → its "Always / Only when bulk sending"
	// options). The view renders the initial state server-side.
	function bindRevealToggles() {
		document.querySelectorAll( 'input[type="checkbox"][data-emerge-reveal]' ).forEach( function ( box ) {
			var target = document.getElementById( box.getAttribute( 'data-emerge-reveal' ) );
			if ( ! target ) {
				return;
			}
			box.addEventListener( 'change', function () {
				target.hidden = ! box.checked;
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			bindDisconnectConfirm();
			bindDeactivateConfirm();
			bindOAuthPopupLaunchers();
			bindOAuthCompletionListener();
			bindRevealToggles();
		} );
	} else {
		bindDisconnectConfirm();
		bindDeactivateConfirm();
		bindOAuthPopupLaunchers();
		bindOAuthCompletionListener();
		bindRevealToggles();
	}
} )();
