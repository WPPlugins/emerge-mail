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

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			bindDisconnectConfirm();
			bindDeactivateConfirm();
		} );
	} else {
		bindDisconnectConfirm();
		bindDeactivateConfirm();
	}
} )();
