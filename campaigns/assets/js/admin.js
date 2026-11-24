( function () {
	'use strict';

	const data = window.emergeCampaignsAdmin || {};

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		bindConfirmActions();
		bindAutomationEditor();
	} );

	function bindConfirmActions() {
		document.querySelectorAll( '[data-emerge-confirm]' ).forEach( function ( el ) {
			el.addEventListener( 'click', function ( e ) {
				const msg = el.getAttribute( 'data-emerge-confirm' );
				const prompt = ( msg && '1' !== msg ) ? msg : ( data.confirmDelete || 'Are you sure?' );
				if ( ! window.confirm( prompt ) ) {
					e.preventDefault();
				}
			} );
		} );
	}

	function bindAutomationEditor() {
		const wrapper = document.querySelector( '.emerge-automation-edit' );
		if ( ! wrapper ) {
			return;
		}
		bindTermSuggest( wrapper );

		// Trigger select toggles which `[data-pane]` blocks show — Audience/
		// Categories/Taxonomies + "Send now" for "new post published" vs. the
		// read-only "Self" row for "new user registered". Same [data-pane]
		// convention as the segment editor's static/dynamic toggle, just keyed
		// off a select instead of radios.
		const triggerSelect = wrapper.querySelector( '#trigger_type' );
		if ( triggerSelect ) {
			const toggleAutomationPanes = function () {
				wrapper.querySelectorAll( '.emerge-automation-pane' ).forEach( function ( pane ) {
					const visible = ( pane.getAttribute( 'data-pane' ) === triggerSelect.value );
					pane.hidden = ! visible;
					// A hidden-but-still-required field (e.g. the Audience select)
					// fails native form validation with an unfocusable-control
					// error and silently blocks submit — toggle `required` in step
					// with visibility for anything marked [data-required-pane].
					pane.querySelectorAll( '[data-required-pane]' ).forEach( function ( field ) {
						field.required = visible;
					} );
				} );
			};
			triggerSelect.addEventListener( 'change', toggleAutomationPanes );
			toggleAutomationPanes();
		}
	}

	// Type-to-search taxonomy term picker — same interaction as WordPress's
	// own post-edit Tags box (type, pick a live suggestion or press Enter/
	// comma to add as-is, remove via the chip's × button), fed by the same
	// core `ajax-tag-search` admin-ajax action that box itself uses. One
	// instance per <div class="emerge-term-suggest" data-taxonomy="...">;
	// the hidden `.emerge-term-suggest-value` input is the canonical,
	// comma-separated value that submits with the form.
	function bindTermSuggest( wrapper ) {
		wrapper.querySelectorAll( '.emerge-term-suggest' ).forEach( function ( box ) {
			const taxonomy = box.getAttribute( 'data-taxonomy' );
			const input    = box.querySelector( '.emerge-term-suggest-input' );
			const hidden   = box.querySelector( '.emerge-term-suggest-value' );
			const chips    = box.querySelector( '.emerge-term-suggest-chips' );
			if ( ! taxonomy || ! input || ! hidden || ! chips ) {
				return;
			}

			let timer = null;
			let list  = null;

			function currentNames() {
				return hidden.value.split( ',' ).map( function ( s ) { return s.trim(); } ).filter( Boolean );
			}
			function persist( names ) {
				hidden.value = names.join( ',' );
			}
			function renderChips() {
				chips.innerHTML = currentNames().map( function ( name ) {
					return '<li>' + escapeHtml( name )
						+ ' <button type="button" class="ntdelbutton" data-name="' + escapeAttr( name ) + '">&times;</button></li>';
				} ).join( '' );
			}
			function addName( name ) {
				name = name.trim();
				if ( ! name ) {
					return;
				}
				const names = currentNames();
				if ( names.indexOf( name ) === -1 ) {
					names.push( name );
					persist( names );
					renderChips();
				}
			}
			function removeName( name ) {
				persist( currentNames().filter( function ( n ) { return n !== name; } ) );
				renderChips();
			}
			function closeList() {
				if ( list ) {
					list.remove();
					list = null;
				}
			}
			function showSuggestions( names ) {
				closeList();
				const existing = currentNames();
				const items = names.filter( function ( name ) { return existing.indexOf( name ) === -1; } );
				if ( ! items.length ) {
					return;
				}
				list = document.createElement( 'ul' );
				list.className = 'emerge-term-suggest-results';
				items.forEach( function ( name ) {
					const li = document.createElement( 'li' );
					li.textContent = name;
					li.addEventListener( 'mousedown', function ( e ) {
						e.preventDefault();
						addName( name );
						input.value = '';
						closeList();
					} );
					list.appendChild( li );
				} );
				box.appendChild( list );
			}

			chips.addEventListener( 'click', function ( e ) {
				const btn = e.target.closest( '.ntdelbutton' );
				if ( ! btn ) {
					return;
				}
				e.preventDefault();
				removeName( btn.getAttribute( 'data-name' ) );
			} );

			input.addEventListener( 'input', function () {
				window.clearTimeout( timer );
				const q = input.value.trim();
				if ( q.length < 2 ) {
					closeList();
					return;
				}
				timer = window.setTimeout( function () {
					const url = ( data.ajaxUrl || '/wp-admin/admin-ajax.php' )
						+ '?action=ajax-tag-search&tax=' + encodeURIComponent( taxonomy )
						+ '&q=' + encodeURIComponent( q );
					window.fetch( url, { credentials: 'same-origin' } )
						.then( function ( r ) { return r.text(); } )
						.then( function ( text ) {
							// wp_ajax_ajax_tag_search() wp_die()s with a bare "0"
							// or "-1" on a bad/unauthorized request — never treat
							// those as a real suggested term name.
							if ( '0' === text || '-1' === text ) {
								closeList();
								return;
							}
							showSuggestions( text.split( '\n' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ) );
						} )
						.catch( function () { /* ignore */ } );
				}, 300 );
			} );

			input.addEventListener( 'keydown', function ( e ) {
				if ( 'Enter' === e.key || ',' === e.key ) {
					e.preventDefault();
					addName( input.value.replace( /,$/, '' ) );
					input.value = '';
					closeList();
				}
			} );

			input.addEventListener( 'blur', function () {
				window.setTimeout( closeList, 150 );
			} );

			renderChips();
		} );
	}

	function escapeHtml( str ) {
		return String( str || '' ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function escapeAttr( str ) {
		return escapeHtml( str ).replace( /\n/g, ' ' );
	}

} )();
