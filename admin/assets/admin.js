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

	function bindConnectFormToggles() {
		var toggles = document.querySelectorAll( '[data-emerge-toggle-form]' );
		if ( ! toggles.length ) {
			return;
		}
		Array.prototype.forEach.call( toggles, function ( btn ) {
			btn.addEventListener( 'click', function () {
				var targetId = btn.getAttribute( 'data-emerge-toggle-form' );
				if ( ! targetId ) {
					return;
				}
				var target = document.getElementById( targetId );
				if ( ! target ) {
					return;
				}
				// Close any other open connect form before opening this one
				// so only one credential sheet is on screen at a time.
				var forms = document.querySelectorAll( '.emerge-connect-form' );
				var isCurrentlyHidden = ( 'none' === target.style.display || '' === target.style.display );
				Array.prototype.forEach.call( forms, function ( form ) {
					if ( form !== target ) {
						form.style.display = 'none';
					}
				} );
				target.style.display = isCurrentlyHidden ? '' : 'none';
			} );
		} );
	}

	function bindScriptToggles() {
		var buttons = document.querySelectorAll( '[data-emerge-toggle-script]' );
		if ( ! buttons.length ) {
			return;
		}
		Array.prototype.forEach.call( buttons, function ( btn ) {
			var labelEl   = btn.querySelector( '.emerge-toggle-label' );
			var showLabel = btn.getAttribute( 'data-emerge-show-label' ) || ( labelEl ? labelEl.textContent.trim() : '' );
			var hideLabel = btn.getAttribute( 'data-emerge-hide-label' ) || showLabel;
			btn.addEventListener( 'click', function () {
				var target = document.getElementById( btn.getAttribute( 'data-emerge-toggle-script' ) );
				if ( ! target ) {
					return;
				}
				// Drive state off aria-expanded, not the inline display value:
				// once shown we set display to '' (not a sentinel), so reading
				// display back can't reliably tell shown from hidden.
				var expanded = ( 'true' !== btn.getAttribute( 'aria-expanded' ) );
				target.style.display = expanded ? '' : 'none';
				btn.setAttribute( 'aria-expanded', expanded ? 'true' : 'false' );
				if ( labelEl ) {
					labelEl.textContent = expanded ? hideLabel : showLabel;
				}
			} );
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

	function bindCopyButtons() {
		var buttons = document.querySelectorAll( '[data-emerge-copy-target]' );
		if ( ! buttons.length ) {
			return;
		}
		Array.prototype.forEach.call( buttons, function ( btn ) {
			btn.addEventListener( 'click', function () {
				var target = document.getElementById( btn.getAttribute( 'data-emerge-copy-target' ) );
				if ( ! target ) {
					return;
				}
				var value = target.value;
				var done = function () {
					var original = btn.getAttribute( 'title' );
					btn.classList.add( 'updated-message' );
					btn.setAttribute( 'title', 'Copied' );
					window.setTimeout( function () {
						btn.classList.remove( 'updated-message' );
						if ( original ) {
							btn.setAttribute( 'title', original );
						}
					}, 1500 );
				};
				if ( window.navigator && window.navigator.clipboard ) {
					window.navigator.clipboard.writeText( value ).then( done, function () {
						target.select();
						document.execCommand( 'copy' );
						done();
					} );
				} else {
					target.select();
					document.execCommand( 'copy' );
					done();
				}
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			bindDisconnectConfirm();
			bindDeactivateConfirm();
			bindConnectFormToggles();
			bindOAuthPopupLaunchers();
			bindOAuthCompletionListener();
			bindScriptToggles();
			bindCopyButtons();
			bindRevealToggles();
		} );
	} else {
		bindDisconnectConfirm();
		bindDeactivateConfirm();
		bindConnectFormToggles();
		bindOAuthPopupLaunchers();
		bindOAuthCompletionListener();
		bindScriptToggles();
		bindCopyButtons();
		bindRevealToggles();
	}
} )();
