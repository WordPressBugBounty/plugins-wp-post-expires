/**
 * WP Post Expires — list screens.
 *
 * Two small responsibilities:
 *  1. the Bulk Edit panel: show only the fields the selected operation needs;
 *  2. confirmation of the destructive row actions on the plugin screens.
 *
 * Vanilla JavaScript, no dependency.
 */
( function ( document, config ) {
	'use strict';

	var ACTION_ARGS = config.actionArgs || {};

	/**
	 * Apply the visibility rules of the bulk edit panel.
	 *
	 * @param {HTMLElement} scope Panel root.
	 * @return {void}
	 */
	function sync( scope ) {
		var mode = scope.querySelector( '[name="wppe_bulk_mode"]' );

		if ( ! mode ) {
			return;
		}

		Array.prototype.forEach.call( scope.querySelectorAll( '[data-wppe-bulk-field]' ), function ( row ) {
			var visible = row.getAttribute( 'data-wppe-bulk-field' ) === mode.value;

			row.hidden = ! visible;

			Array.prototype.forEach.call( row.querySelectorAll( 'input, select, textarea' ), function ( field ) {
				field.disabled = ! visible;
			} );
		} );

		var select = scope.querySelector( '.wppe-action' );
		var required = select && mode.value === 'set' ? ACTION_ARGS[ select.value ] || [] : [];

		Array.prototype.forEach.call( scope.querySelectorAll( '[data-wppe-arg]' ), function ( row ) {
			var visible = required.indexOf( row.getAttribute( 'data-wppe-arg' ) ) !== -1;

			row.hidden = ! visible;

			Array.prototype.forEach.call( row.querySelectorAll( 'input, select, textarea' ), function ( field ) {
				field.disabled = ! visible;
			} );
		} );
	}

	/**
	 * Wire the bulk edit panel.
	 *
	 * @param {HTMLElement} scope Panel root.
	 * @return {void}
	 */
	function bind( scope ) {
		if ( scope.getAttribute( 'data-wppe-bound' ) === '1' ) {
			return;
		}

		scope.setAttribute( 'data-wppe-bound', '1' );

		var mode = scope.querySelector( '[name="wppe_bulk_mode"]' );
		var select = scope.querySelector( '.wppe-action' );

		if ( mode ) {
			mode.addEventListener( 'change', function () {
				sync( scope );
			} );
		}

		if ( select ) {
			select.addEventListener( 'change', function () {
				sync( scope );
			} );
		}

		sync( scope );
	}

	/**
	 * Ask for confirmation before following a destructive link.
	 *
	 * @param {Event} event Click event.
	 * @return {void}
	 */
	function onClick( event ) {
		var target = event.target;

		while ( target && target !== document ) {
			if ( target.nodeType === 1 && target.hasAttribute( 'data-wppe-confirm' ) ) {
				if ( ! window.confirm( target.getAttribute( 'data-wppe-confirm' ) ) ) {
					event.preventDefault();
				}

				return;
			}

			target = target.parentNode;
		}
	}

	/**
	 * Boot.
	 *
	 * @return {void}
	 */
	function boot() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-wppe-bulk-edit]' ), bind );
		document.addEventListener( 'click', onClick );
		bindReminders();
	}

	/**
	 * Settings screen: show the reminder options only when reminders are on.
	 *
	 * @return void
	 */
	function bindReminders() {
		var toggle = document.getElementById( 'wppe-notify-enabled' );

		if ( ! toggle ) {
			return;
		}

		function apply() {
			Array.prototype.forEach.call( document.querySelectorAll( '.wppe-notify-dependent' ), function ( row ) {
				row.hidden = ! toggle.checked;
			} );
		}

		toggle.addEventListener( 'change', apply );
		apply();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )( document, window.wppeAdmin || {} );
