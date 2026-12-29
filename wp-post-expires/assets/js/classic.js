/**
 * WP Post Expires — classic editor meta box.
 *
 * Shows or hides the argument fields depending on the selected action, keeps a
 * live status message for screen readers, and never touches the date value:
 * the conversion to UTC is done server side on save.
 *
 * Vanilla JavaScript, no jQuery, no remote resource.
 */
( function ( config ) {
	'use strict';

	var ACTION_ARGS = config.actionArgs || {};

	/**
	 * Apply the visibility rules of one container.
	 *
	 * @param {HTMLElement} box Meta box root.
	 * @return {void}
	 */
	function sync( box ) {
		var select = box.querySelector( '.wppe-action' );
		var dateField = box.querySelector( '.wppe-datetime' );

		if ( ! select ) {
			return;
		}

		var required = ACTION_ARGS[ select.value ] || [];
		var hasDate = !! ( dateField && dateField.value );

		Array.prototype.forEach.call( box.querySelectorAll( '[data-wppe-arg]' ), function ( row ) {
			var name = row.getAttribute( 'data-wppe-arg' );
			var visible = hasDate && required.indexOf( name ) !== -1;

			row.hidden = ! visible;

			Array.prototype.forEach.call( row.querySelectorAll( 'input, select, textarea' ), function ( field ) {
				field.disabled = ! visible;
			} );
		} );

		var actionRow = select.closest ? select.closest( '.wppe-field' ) : null;

		if ( actionRow ) {
			actionRow.hidden = ! hasDate;
		}

		var status = box.querySelector( '.wppe-status' );

		if ( status ) {
			status.textContent = hasDate ? '' : ( config.strings && config.strings.never ) || '';
		}
	}

	/**
	 * Wire a container.
	 *
	 * @param {HTMLElement} box Meta box root.
	 * @return {void}
	 */
	function bind( box ) {
		if ( box.getAttribute( 'data-wppe-bound' ) === '1' ) {
			return;
		}

		box.setAttribute( 'data-wppe-bound', '1' );

		var select = box.querySelector( '.wppe-action' );
		var dateField = box.querySelector( '.wppe-datetime' );

		if ( select ) {
			select.addEventListener( 'change', function () {
				sync( box );
			} );
		}

		if ( dateField ) {
			dateField.addEventListener( 'change', function () {
				sync( box );
			} );
			dateField.addEventListener( 'input', function () {
				sync( box );
			} );
		}

		sync( box );
	}

	/**
	 * Boot.
	 *
	 * @return {void}
	 */
	function boot() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-wppe-box]' ), bind );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )( window.wppeAdmin || {} );
