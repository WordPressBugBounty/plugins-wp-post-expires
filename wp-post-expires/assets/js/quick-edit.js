/**
 * WP Post Expires — Quick Edit.
 *
 * WordPress never passes custom field values to the inline edit form, so the
 * current expiration is read back from the `data-wppe-*` attributes rendered in
 * the "Expires" column, then written into the inline form.
 *
 * jQuery is used only where `inlineEditPost` requires it; everything else is
 * plain DOM.
 */
( function ( window, document, $, config ) {
	'use strict';

	var ACTION_ARGS = config.actionArgs || {};

	/**
	 * Show or hide the argument fields of a form.
	 *
	 * @param {HTMLElement} scope Form root.
	 * @return {void}
	 */
	function sync( scope ) {
		var select = scope.querySelector( '.wppe-action' );
		var dateField = scope.querySelector( '.wppe-datetime' );

		if ( ! select ) {
			return;
		}

		var required = ACTION_ARGS[ select.value ] || [];
		var hasDate = !! ( dateField && dateField.value );

		Array.prototype.forEach.call( scope.querySelectorAll( '[data-wppe-arg]' ), function ( row ) {
			var visible = hasDate && required.indexOf( row.getAttribute( 'data-wppe-arg' ) ) !== -1;

			row.hidden = ! visible;

			Array.prototype.forEach.call( row.querySelectorAll( 'input, select, textarea' ), function ( field ) {
				field.disabled = ! visible;
			} );
		} );
	}

	/**
	 * Fill a field with a value.
	 *
	 * @param {HTMLElement} scope Form root.
	 * @param {string}      name  Argument name.
	 * @param {*}           value Value.
	 * @return {void}
	 */
	function fillArg( scope, name, value ) {
		var row = scope.querySelector( '[data-wppe-arg="' + name + '"]' );

		if ( ! row ) {
			return;
		}

		var field = row.querySelector( 'input, select, textarea' );

		if ( ! field ) {
			return;
		}

		if ( field.multiple && Array.isArray( value ) ) {
			var wanted = value.map( String );

			Array.prototype.forEach.call( field.options, function ( option ) {
				option.selected = wanted.indexOf( option.value ) !== -1;
			} );

			return;
		}

		field.value = value === undefined || value === null ? '' : String( value );
	}

	/**
	 * Copy the stored values of a row into the inline form.
	 *
	 * @param {number} postId Post id.
	 * @return {void}
	 */
	function populate( postId ) {
		var row = document.getElementById( 'post-' + postId );
		var form = document.getElementById( 'edit-' + postId );

		if ( ! row || ! form ) {
			return;
		}

		var cell = row.querySelector( '.wppe-cell' );
		var scope = form.querySelector( '[data-wppe-quick-edit]' );

		if ( ! cell || ! scope ) {
			return;
		}

		var dateField = scope.querySelector( '.wppe-datetime' );
		var select = scope.querySelector( '.wppe-action' );

		if ( dateField ) {
			dateField.value = cell.getAttribute( 'data-wppe-date' ) || '';
		}

		var action = cell.getAttribute( 'data-wppe-action' ) || config.defaultAction || '';

		if ( select && action ) {
			select.value = action;

			if ( select.value !== action ) {
				select.value = config.defaultAction || select.value;
			}
		}

		var args = {};

		try {
			args = JSON.parse( cell.getAttribute( 'data-wppe-args' ) || '{}' ) || {};
		} catch ( error ) {
			args = {};
		}

		Object.keys( args ).forEach( function ( name ) {
			fillArg( scope, name, args[ name ] );
		} );

		if ( select ) {
			select.addEventListener( 'change', function () {
				sync( scope );
			} );
		}

		if ( dateField ) {
			dateField.addEventListener( 'input', function () {
				sync( scope );
			} );
			dateField.addEventListener( 'change', function () {
				sync( scope );
			} );
		}

		sync( scope );
	}

	if ( ! $ || ! window.inlineEditPost || typeof window.inlineEditPost.edit !== 'function' ) {
		return;
	}

	var original = window.inlineEditPost.edit;

	window.inlineEditPost.edit = function ( id ) {
		var result = original.apply( this, arguments );
		var postId = 0;

		if ( typeof id === 'object' && typeof this.getId === 'function' ) {
			postId = parseInt( this.getId( id ), 10 );
		} else {
			postId = parseInt( id, 10 );
		}

		if ( postId ) {
			// Let WordPress finish building the row before touching it.
			window.setTimeout( function () {
				populate( postId );
			}, 0 );
		}

		return result;
	};
} )( window, document, window.jQuery, window.wppeAdmin || {} );
