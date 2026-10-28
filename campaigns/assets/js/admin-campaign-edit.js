/**
 * Campaign edit screen — recurrence UI sync.
 *
 * Shows the right inline day selector (weekday for weekly, monthday for
 * monthly) when the user picks a recurrence frequency, and toggles the
 * Send time field's `required` state. The recurrence sweep uses
 * scheduled_at's time-of-day as the daily fire time, so a recurring
 * campaign without a Send time can't actually fire — hence the
 * conditional required.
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
	var sendTime     = document.getElementById( 'scheduled_at' );
	var requiredMark = document.querySelector( '.emerge-send-time-required-marker' );

	function sync() {
		var isRecurring = '' !== sel.value;
		if ( weekdaySpan ) {
			weekdaySpan.style.display = ( 'weekly' === sel.value || 'biweekly' === sel.value ) ? '' : 'none';
		}
		if ( monthdaySpan ) {
			monthdaySpan.style.display = ( 'monthly' === sel.value ) ? '' : 'none';
		}
		if ( sendTime ) {
			if ( isRecurring ) {
				sendTime.setAttribute( 'required', 'required' );
			} else {
				sendTime.removeAttribute( 'required' );
			}
		}
		if ( requiredMark ) {
			requiredMark.style.display = isRecurring ? '' : 'none';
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
