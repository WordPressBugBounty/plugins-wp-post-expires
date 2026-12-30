/**
 * WP Post Expires — classic editor meta box.
 *
 * Keeps the one-line summary in sync with the fields, wires the date
 * shortcuts, and shows or hides the argument fields depending on the selected
 * action. The date value is never converted here: the server does it on save.
 *
 * Vanilla JavaScript, no jQuery, no remote resource.
 */
( function ( config ) {
	'use strict';

	var ACTION_ARGS = config.actionArgs || {};
	var shared = window.wppeShared;

	/**
	 * Refresh the summary line.
	 *
	 * @param {HTMLElement} box Meta box root.
	 * @return {void}
	 */
	function summarize( box ) {
		var summary = box.querySelector( '[data-wppe-summary]' );
		var select = box.querySelector( '.wppe-action' );
		var dateField = box.querySelector( '.wppe-datetime' );

		if ( ! summary || ! shared ) {
			return;
		}

		var info = shared.describe( dateField ? dateField.value : '', select ? select.value : '' );
		var icon = summary.querySelector( '.wppe-summary__icon' );
		var text = summary.querySelector( '.wppe-summary__text' );
		var meta = summary.querySelector( '.wppe-summary__meta' );

		summary.className = 'wppe-summary is-' + info.tone;

		if ( icon ) {
			icon.className = 'wppe-summary__icon dashicons dashicons-' + info.icon;
		}

		if ( text ) {
			text.textContent = info.text;
		}

		if ( meta ) {
			meta.textContent = info.relative;
			meta.hidden = ! info.relative;
		}

		var past = box.querySelector( '[data-wppe-past]' );

		if ( past ) {
			past.hidden = info.tone !== 'past';
		}
	}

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

		Array.prototype.forEach.call( box.querySelectorAll( '[data-wppe-when-date]' ), function ( row ) {
			row.hidden = ! hasDate;
		} );

		var clear = box.querySelector( '[data-wppe-shortcut="clear"]' );

		if ( clear ) {
			clear.hidden = ! hasDate;
		}

		summarize( box );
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
		var shortcuts = box.querySelector( '[data-wppe-shortcuts]' );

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

		if ( shortcuts && shared && dateField ) {
			shortcuts.hidden = false;
			shortcuts.addEventListener( 'click', function ( event ) {
				var button = event.target.closest ? event.target.closest( '[data-wppe-shortcut]' ) : null;

				if ( ! button ) {
					return;
				}

				event.preventDefault();

				var key = button.getAttribute( 'data-wppe-shortcut' );
				dateField.value = key === 'clear' ? '' : shared.shortcut( key );
				sync( box );

				if ( key === 'clear' ) {
					dateField.focus();
				}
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
