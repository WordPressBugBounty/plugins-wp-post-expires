/**
 * WP Post Expires — date helpers shared by the editor scripts.
 *
 * Dates travel as "wire" strings, `YYYY-MM-DDTHH:MM`, expressed in the site
 * time zone (the value of a `datetime-local` field). They are handled here as
 * naive local dates: nothing is converted, the server does the UTC maths.
 *
 * Vanilla JavaScript, no dependency, no remote resource.
 */
( function ( window, config ) {
	'use strict';

	var strings = config.strings || {};
	var sentences = config.sentences || {};
	var icons = config.icons || {};
	var actions = config.actions || {};
	var locale = String( config.locale || document.documentElement.lang || 'en' );

	/**
	 * Translated string.
	 *
	 * @param {string} key Key.
	 * @return {string} Text.
	 */
	function t( key ) {
		return Object.prototype.hasOwnProperty.call( strings, key ) ? String( strings[ key ] ) : key;
	}

	/**
	 * Parse a wire string.
	 *
	 * @param {string} wire Wire string.
	 * @return {Date|null} Naive date.
	 */
	function parse( wire ) {
		var match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec( String( wire || '' ) );

		if ( ! match ) {
			return null;
		}

		return new Date( +match[ 1 ], +match[ 2 ] - 1, +match[ 3 ], +match[ 4 ], +match[ 5 ], 0, 0 );
	}

	/**
	 * Two digits.
	 *
	 * @param {number} n Number.
	 * @return {string} Padded.
	 */
	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	/**
	 * Wire string of a naive date.
	 *
	 * @param {Date} date Date.
	 * @return {string} Wire string.
	 */
	function toWire( date ) {
		return (
			date.getFullYear() + '-' + pad( date.getMonth() + 1 ) + '-' + pad( date.getDate() ) +
			'T' + pad( date.getHours() ) + ':' + pad( date.getMinutes() )
		);
	}

	// Gap between the site clock and the browser clock, measured once.
	var siteNow = parse( config.siteNow );
	var offset = siteNow ? siteNow.getTime() - Date.now() : 0;

	/**
	 * Current time in the site time zone, as a naive date.
	 *
	 * @return {Date} Now.
	 */
	function now() {
		return new Date( Date.now() + offset );
	}

	/**
	 * Whether a wire date has already passed.
	 *
	 * @param {string} wire Wire string.
	 * @return {boolean} Past.
	 */
	function isPast( wire ) {
		var date = parse( wire );

		return !! date && date.getTime() <= now().getTime();
	}

	/**
	 * Localised date and time.
	 *
	 * @param {string} wire Wire string.
	 * @return {string} Text.
	 */
	function format( wire ) {
		var date = parse( wire );

		if ( ! date ) {
			return String( wire || '' );
		}

		try {
			return new Intl.DateTimeFormat( locale, {
				weekday: 'short',
				day: 'numeric',
				month: 'long',
				year: 'numeric',
				hour: '2-digit',
				minute: '2-digit',
			} ).format( date );
		} catch ( error ) {
			return date.toLocaleString();
		}
	}

	/**
	 * Short localised date and time ("10 Jan 2027, 08:00").
	 *
	 * @param {string} wire Wire string.
	 * @return {string} Text.
	 */
	function formatShort( wire ) {
		var date = parse( wire );

		if ( ! date ) {
			return String( wire || '' );
		}

		try {
			return new Intl.DateTimeFormat( locale, {
				day: 'numeric',
				month: 'short',
				year: 'numeric',
				hour: '2-digit',
				minute: '2-digit',
			} ).format( date );
		} catch ( error ) {
			return date.toLocaleString();
		}
	}

	/**
	 * "in 3 days" / "2 hours ago".
	 *
	 * @param {string} wire Wire string.
	 * @return {string} Text, empty when unsupported.
	 */
	function relative( wire ) {
		var date = parse( wire );

		if ( ! date || ! window.Intl || ! Intl.RelativeTimeFormat ) {
			return '';
		}

		var seconds = Math.round( ( date.getTime() - now().getTime() ) / 1000 );
		var abs = Math.abs( seconds );
		var units = [
			[ 'year', 31536000 ],
			[ 'month', 2592000 ],
			[ 'week', 604800 ],
			[ 'day', 86400 ],
			[ 'hour', 3600 ],
			[ 'minute', 60 ],
		];

		try {
			var rtf = new Intl.RelativeTimeFormat( locale, { numeric: 'auto' } );

			for ( var i = 0; i < units.length; i++ ) {
				if ( abs >= units[ i ][ 1 ] ) {
					return rtf.format( Math.round( seconds / units[ i ][ 1 ] ), units[ i ][ 0 ] );
				}
			}

			return rtf.format( 0, 'minute' );
		} catch ( error ) {
			return '';
		}
	}

	/**
	 * Date of a shortcut button.
	 *
	 * @param {string} key week|month|eom.
	 * @return {string} Wire string.
	 */
	function shortcut( key ) {
		var base = now();
		var date;

		if ( key === 'eom' ) {
			date = new Date( base.getFullYear(), base.getMonth() + 1, 0, 23, 59, 0, 0 );

			// Already the last evening of the month: take the next month.
			if ( date.getTime() <= base.getTime() ) {
				date = new Date( base.getFullYear(), base.getMonth() + 2, 0, 23, 59, 0, 0 );
			}

			return toWire( date );
		}

		date = new Date( base.getTime() );
		date.setSeconds( 0, 0 );

		// Round up to the next full hour: "in 1 week" reads better at 15:00 than at 14:37.
		if ( date.getMinutes() > 0 ) {
			date.setHours( date.getHours() + 1, 0 );
		}

		if ( key === 'month' ) {
			var day = date.getDate();
			date.setMonth( date.getMonth() + 1 );

			// 31 January + 1 month must not land on 3 March.
			if ( date.getDate() !== day ) {
				date.setDate( 0 );
			}
		} else {
			date.setDate( date.getDate() + 7 );
		}

		return toWire( date );
	}

	/**
	 * Everything needed to describe an expiration in one sentence.
	 *
	 * @param {string} wire   Wire string, empty when there is no date.
	 * @param {string} action Action slug.
	 * @return {Object} { tone, icon, text, relative }.
	 */
	function describe( wire, action ) {
		if ( ! parse( wire ) ) {
			return { tone: 'empty', icon: 'clock', text: t( 'none' ), relative: '' };
		}

		var sentence = sentences[ action ] ||
			t( 'generic' ).replace( '%s', actions[ action ] ? String( actions[ action ] ) : String( action ) );
		var text = t( 'summary' ).replace( '%1$s', sentence ).replace( '%2$s', format( wire ) );
		var past = isPast( wire );

		return {
			tone: past ? 'past' : 'set',
			icon: icons[ action ] || 'clock',
			text: text,
			relative: past ? t( 'past_short' ) : relative( wire ),
		};
	}

	window.wppeShared = {
		parse: parse,
		toWire: toWire,
		now: now,
		isPast: isPast,
		format: format,
		formatShort: formatShort,
		relative: relative,
		shortcut: shortcut,
		describe: describe,
		t: t,
	};
} )( window, window.wppeAdmin || {} );
