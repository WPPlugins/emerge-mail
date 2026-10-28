/**
 * Emerge Subscribe — progressive-enhancement submit.
 *
 * Hijacks .emerge-subscribe__form submits, POSTs the payload to the REST
 * endpoint, and renders the result inline. Vanilla JS, no jQuery, no
 * dependencies.
 *
 * Graceful fallback: if this script fails to load or errors out, the
 * form still works via the classic POST → init-hook → 302 path that's
 * registered in Subscribe_Handler::maybe_handle().
 *
 * Multi-form pages work — submit listener is delegated from the document
 * and scopes its DOM lookups to the closest .emerge-subscribe container.
 */
( function () {
	var settings = window.emergeCampaignsSubscribe;
	if ( ! settings || ! settings.restUrl ) {
		return;
	}

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! ( form instanceof HTMLFormElement ) || ! form.classList.contains( 'emerge-subscribe__form' ) ) {
			return;
		}
		event.preventDefault();
		submit( form );
	} );

	function submit( form ) {
		var container = form.closest( '.emerge-subscribe' );
		if ( ! container ) {
			return;
		}
		var button = form.querySelector( '.emerge-subscribe__button' );
		var originalLabel = button ? button.textContent : '';

		setSubmitting( button, settings.submittingLabel, true );

		var data = new FormData( form );
		var payload = {
			email: data.get( 'emerge_campaigns_subscribe_email' ) || '',
			first_name: data.get( 'emerge_campaigns_subscribe_first_name' ) || '',
			last_name: data.get( 'emerge_campaigns_subscribe_last_name' ) || '',
			honeypot: data.get( 'emerge_campaigns_subscribe_url' ) || '',
			nonce: data.get( '_emerge_campaigns_subscribe_nonce' ) || ''
		};

		fetch( settings.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'Accept': 'application/json'
			},
			body: JSON.stringify( payload )
		} )
			.then( function ( response ) {
				return response.json().catch( function () {
					return { ok: false, code: 'error', message: settings.networkErrorLabel };
				} );
			} )
			.catch( function () {
				return { ok: false, code: 'error', message: settings.networkErrorLabel };
			} )
			.then( function ( result ) {
				renderNotice( container, form, result );
				if ( result && result.ok ) {
					form.reset();
				}
				setSubmitting( button, originalLabel, false );
			} );
	}

	function setSubmitting( button, label, busy ) {
		if ( ! button ) {
			return;
		}
		button.disabled = !! busy;
		if ( label ) {
			button.textContent = label;
		}
	}

	function renderNotice( container, form, result ) {
		var existing = container.querySelector( '.emerge-subscribe__notice' );
		if ( existing ) {
			existing.remove();
		}
		var notice = document.createElement( 'div' );
		var ok = result && result.ok;
		notice.className = 'emerge-subscribe__notice emerge-subscribe__notice--' + ( ok ? 'success' : 'error' );
		notice.setAttribute( 'role', 'status' );
		notice.textContent = ( result && result.message ) ? result.message : ( ok ? settings.successLabel : settings.errorLabel );
		container.insertBefore( notice, form );
	}
} )();
