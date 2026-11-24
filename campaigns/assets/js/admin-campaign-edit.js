/**
 * Campaign edit screen — recurrence UI sync.
 *
 * Shows the right inline day selector (weekday for weekly, monthday for
 * monthly) when the user picks a recurrence frequency. (Cadence is only on
 * newsletters, whose send time is part of it — broadcasts have the separate
 * date+time field.)
 *
 * Self-gates on the presence of `#recurrence`; safe to load on any
 * admin page (no-ops when the element isn't there).
 */
( function () {
	var sel = document.getElementById( 'recurrence' );
	if ( ! sel ) {
		return;
	}
	var weekdaySpan  = document.querySelector( '.emerge-recurrence-weekday' );
	var monthdaySpan = document.querySelector( '.emerge-recurrence-monthday' );

	function sync() {
		if ( weekdaySpan ) {
			weekdaySpan.style.display = ( 'weekly' === sel.value || 'biweekly' === sel.value ) ? '' : 'none';
		}
		if ( monthdaySpan ) {
			monthdaySpan.style.display = ( 'monthly' === sel.value ) ? '' : 'none';
		}
	}
	sel.addEventListener( 'change', sync );
	sync();
} )();

/**
 * Per-issue Activity tabs (Failed / Opens / Clicks / Unsubscribes). All panes
 * are rendered server-side; this just toggles which one is visible. Self-gates
 * on the presence of `.emerge-activity-tabs`.
 */
( function () {
	var tabBar = document.querySelector( '.emerge-activity-tabs' );
	if ( ! tabBar ) {
		return;
	}
	var tabs  = tabBar.querySelectorAll( '.nav-tab' );
	var panes = document.querySelectorAll( '.emerge-activity-pane' );

	tabBar.addEventListener( 'click', function ( e ) {
		var tab = e.target.closest( '.nav-tab' );
		if ( ! tab ) {
			return;
		}
		e.preventDefault();
		var target = tab.getAttribute( 'data-emerge-tab' );
		tabs.forEach( function ( t ) {
			t.classList.toggle( 'nav-tab-active', t === tab );
		} );
		panes.forEach( function ( pane ) {
			pane.hidden = ( pane.getAttribute( 'data-emerge-pane' ) !== target );
		} );
	} );
} )();
