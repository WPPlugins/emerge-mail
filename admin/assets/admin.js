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

	function bindOAuthCompletionListener() {
		window.addEventListener( 'message', function ( event ) {
			// Same-origin guard: the completion page postMessages with
			// `location.origin` as the target, so legitimate messages
			// always carry the matching origin. Anything else is foreign.
			if ( event.origin !== window.location.origin ) {
				return;
			}
			var data = event.data;
			if ( ! data || 'emerge-mail-oauth-complete' !== data.type ) {
				return;
			}
			// Reload to surface the success / error transient the
			// callback stashed during the OAuth round-trip. Strip any
			// stale `?updated=1` / OAuth params off the URL so the
			// reload lands on the clean settings page.
			var url = window.location.pathname + '?' + ( new URLSearchParams( { page: 'emerge-mail' } ).toString() );
			window.location.replace( url );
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
			var iconEl    = btn.querySelector( '.dashicons' );
			var showLabel = btn.getAttribute( 'data-emerge-show-label' ) || ( labelEl ? labelEl.textContent.trim() : '' );
			var hideLabel = btn.getAttribute( 'data-emerge-hide-label' ) || showLabel;
			var showIcon  = btn.getAttribute( 'data-emerge-show-icon' ) || '';
			var hideIcon  = btn.getAttribute( 'data-emerge-hide-icon' ) || showIcon;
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
				if ( iconEl && showIcon && hideIcon ) {
					iconEl.classList.remove( showIcon, hideIcon );
					iconEl.classList.add( expanded ? hideIcon : showIcon );
				}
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
		} );
	} else {
		bindDisconnectConfirm();
		bindDeactivateConfirm();
		bindConnectFormToggles();
		bindOAuthPopupLaunchers();
		bindOAuthCompletionListener();
		bindScriptToggles();
		bindCopyButtons();
	}
} )();
