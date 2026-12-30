/**
 * WP Post Expires — block editor document setting panel.
 *
 * Vanilla JavaScript: no JSX, no build step, no npm dependency, no remote
 * resource. The script is shipped exactly as written here.
 *
 * The panel edits a single meta, `_wppe_ui`, which holds a JSON payload
 * expressed in the site time zone. The conversion to the UTC timestamp stored
 * in `_wppe_expire_at` is always performed server side, never here.
 *
 * Every visible string comes from `window.wppeAdmin.strings`, translated by
 * PHP, so no extra translation file is needed.
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var components = wp.components || {};
	var useSelect = wp.data.useSelect;
	var useEntityProp = wp.coreData && wp.coreData.useEntityProp;
	var shared = window.wppeShared;

	var PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	var PluginPostStatusInfo =
		( wp.editor && wp.editor.PluginPostStatusInfo ) ||
		( wp.editPost && wp.editPost.PluginPostStatusInfo );

	if ( ! PluginDocumentSettingPanel || ! useEntityProp || ! useSelect || ! components.TextControl || ! shared ) {
		return;
	}

	var UI_META = '_wppe_ui';
	var PANEL = 'wppe-expiration';

	var strings = config.strings || {};
	var actions = config.actions || {};
	var groups = config.groups || [];
	var actionArgs = config.actionArgs || {};
	var argFields = config.argFields || {};
	var supported = config.postTypes || [];
	var defaultAction = config.defaultAction || '';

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
	 * Convert a slug => label map into SelectControl options.
	 *
	 * @param {Object} map Map.
	 * @return {Array} Options.
	 */
	function toOptions( map ) {
		return Object.keys( map || {} ).map( function ( key ) {
			return { label: String( map[ key ] ), value: String( key ) };
		} );
	}

	/**
	 * Read the stored payload.
	 *
	 * @param {string} raw Raw meta value.
	 * @return {Object} Payload.
	 */
	function decode( raw ) {
		var payload = { date: '', action: defaultAction, args: {} };

		if ( ! raw ) {
			return payload;
		}

		try {
			var parsed = JSON.parse( raw );

			if ( parsed && typeof parsed === 'object' ) {
				payload.date = typeof parsed.date === 'string' ? parsed.date : '';
				payload.action = typeof parsed.action === 'string' && parsed.action ? parsed.action : defaultAction;
				payload.args = parsed.args && typeof parsed.args === 'object' ? parsed.args : {};
			}
		} catch ( error ) {
			return payload;
		}

		return payload;
	}

	/**
	 * Grouped `<option>` elements of the action picker.
	 *
	 * @return {Array} Elements.
	 */
	function actionOptionElements() {
		var list = groups.length ? groups : [ { label: '', options: actions } ];

		return list.map( function ( group, index ) {
			var options = Object.keys( group.options || {} ).map( function ( slug ) {
				return el( 'option', { key: slug, value: slug }, String( group.options[ slug ] ) );
			} );

			return group.label
				? el( 'optgroup', { key: 'g' + index, label: String( group.label ) }, options )
				: el( Fragment, { key: 'g' + index }, options );
		} );
	}

	/**
	 * Hook reading and writing the payload of the current post.
	 *
	 * @return {Object|null} { payload, update, updateArg } or null when the post type is not supported.
	 */
	function useExpiration() {
		var postType = useSelect( function ( select ) {
			var editor = select( 'core/editor' );

			return editor ? editor.getCurrentPostType() : null;
		}, [] );

		var entity = useEntityProp( 'postType', postType || 'post', 'meta' );
		var meta = entity[ 0 ] || {};
		var setMeta = entity[ 1 ];

		if ( ! postType || supported.indexOf( postType ) === -1 || typeof setMeta !== 'function' ) {
			return null;
		}

		var payload = decode( meta[ UI_META ] );

		function update( patch ) {
			var next = {
				date: Object.prototype.hasOwnProperty.call( patch, 'date' ) ? patch.date : payload.date,
				action: Object.prototype.hasOwnProperty.call( patch, 'action' ) ? patch.action : payload.action,
				args: Object.prototype.hasOwnProperty.call( patch, 'args' ) ? patch.args : payload.args,
			};

			var metaPatch = {};
			metaPatch[ UI_META ] = JSON.stringify( next );
			setMeta( metaPatch );
		}

		function updateArg( name, value ) {
			var args = {};

			Object.keys( payload.args ).forEach( function ( key ) {
				args[ key ] = payload.args[ key ];
			} );

			args[ name ] = value;
			update( { args: args } );
		}

		return { payload: payload, update: update, updateArg: updateArg };
	}

	/**
	 * Argument fields of the selected action.
	 *
	 * @param {Object} state Hook state.
	 * @return {Array} Elements.
	 */
	function argControls( state ) {
		var payload = state.payload;
		var out = [];

		( actionArgs[ payload.action ] || [] ).forEach( function ( name ) {
			var definition = argFields[ name ] || { type: 'text', label: name, options: {} };
			var value = Object.prototype.hasOwnProperty.call( payload.args, name )
				? payload.args[ name ]
				: definition[ 'default' ];

			if ( definition.type === 'select' ) {
				out.push(
					el( components.SelectControl, {
						key: 'arg-' + name,
						label: String( definition.label ),
						help: definition.help,
						value: value === undefined || value === null ? '' : String( value ),
						options: toOptions( definition.options ),
						onChange: function ( next ) {
							state.updateArg( name, next );
						},
						__nextHasNoMarginBottom: true,
					} )
				);
				return;
			}

			if ( definition.type === 'terms' ) {
				out.push(
					el( components.SelectControl, {
						key: 'arg-' + name,
						label: String( definition.label ),
						multiple: true,
						value: Array.isArray( value ) ? value.map( String ) : [],
						options: toOptions( definition.options ),
						onChange: function ( next ) {
							state.updateArg( name, Array.isArray( next ) ? next : [ next ] );
						},
						__nextHasNoMarginBottom: true,
					} )
				);
				return;
			}

			out.push(
				el( components.TextControl, {
					key: 'arg-' + name,
					label: String( definition.label ),
					help: definition.help,
					value: value === undefined || value === null ? '' : String( value ),
					onChange: function ( next ) {
						state.updateArg( name, next );
					},
					__nextHasNoMarginBottom: true,
				} )
			);
		} );

		return out;
	}

	/**
	 * Natural language summary at the top of the panel.
	 *
	 * @param {Object} payload Payload.
	 * @return {Object} Element.
	 */
	function Summary( payload ) {
		var info = shared.describe( payload.date, payload.action );

		return el(
			'div',
			{ className: 'wppe-summary is-' + info.tone, role: 'status', 'aria-live': 'polite' },
			el( 'span', { className: 'wppe-summary__icon dashicons dashicons-' + info.icon, 'aria-hidden': 'true' } ),
			el(
				'span',
				{ className: 'wppe-summary__body' },
				el( 'span', { className: 'wppe-summary__text' }, info.text ),
				info.relative ? el( 'span', { className: 'wppe-summary__meta' }, info.relative ) : null
			)
		);
	}

	/**
	 * The panel.
	 *
	 * @return {Object|null} Element.
	 */
	function ExpirationPanel() {
		var state = useExpiration();

		if ( ! state ) {
			return null;
		}

		var payload = state.payload;
		var hasDate = !! payload.date;
		var past = hasDate && shared.isPast( payload.date );
		var Button = components.Button;

		var shortcuts = Button
			? el(
					'div',
					{ className: 'wppe-shortcuts', role: 'group', 'aria-label': t( 'shortcuts' ) },
					[ 'week', 'month', 'eom' ].map( function ( key ) {
						return el(
							Button,
							{
								key: key,
								variant: 'secondary',
								isSecondary: true,
								size: 'small',
								isSmall: true,
								onClick: function () {
									state.update( { date: shared.shortcut( key ) } );
								},
							},
							t( 'shortcut_' + key )
						);
					} )
			  )
			: null;

		var children = [
			el( Fragment, { key: 'summary' }, Summary( payload ) ),
			el( components.TextControl, {
				key: 'date',
				type: 'datetime-local',
				className: 'wppe-panel__date',
				label: t( 'date' ),
				value: payload.date,
				help: t( 'timezone' ),
				onChange: function ( next ) {
					state.update( { date: next || '' } );
				},
				__nextHasNoMarginBottom: true,
			} ),
			el( Fragment, { key: 'shortcuts' }, shortcuts ),
		];

		if ( past ) {
			children.push(
				el( 'p', { key: 'past', className: 'wppe-inline-warning' }, t( 'past' ) )
			);
		}

		if ( hasDate ) {
			children.push(
				el(
					components.SelectControl,
					{
						key: 'action',
						label: t( 'action' ),
						value: payload.action,
						onChange: function ( next ) {
							state.update( { action: next } );
						},
						__nextHasNoMarginBottom: true,
					},
					actionOptionElements()
				)
			);

			argControls( state ).forEach( function ( control ) {
				children.push( control );
			} );

			if ( Button ) {
				children.push(
					el(
						Button,
						{
							key: 'clear',
							variant: 'link',
							isLink: true,
							isDestructive: true,
							className: 'wppe-panel__clear',
							onClick: function () {
								state.update( { date: '' } );
							},
						},
						t( 'remove' )
					)
				);
			}
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: PANEL,
				title: t( 'panel' ),
				className: 'wppe-panel',
				icon: 'clock',
			},
			el( 'div', { className: 'wppe-panel__inner' }, children )
		);
	}

	/**
	 * One line in the "Summary / Status" panel, next to Visibility and Publish.
	 *
	 * @return {Object|null} Element.
	 */
	function StatusRow() {
		var state = useExpiration();

		if ( ! state || ! PluginPostStatusInfo ) {
			return null;
		}

		var info = shared.describe( state.payload.date, state.payload.action );
		var label = state.payload.date ? shared.formatShort( state.payload.date ) : t( 'never' );
		var Button = components.Button;

		/**
		 * Open the Expiration panel and bring it into view.
		 *
		 * @return {void}
		 */
		function reveal() {
			var name = 'wp-post-expires/' + PANEL;
			var editor = wp.data.select( 'core/editor' );
			var store = editor && editor.isEditorPanelOpened ? 'core/editor' : 'core/edit-post';
			var selectors = wp.data.select( store );

			if ( selectors && selectors.isEditorPanelOpened && ! selectors.isEditorPanelOpened( name ) ) {
				wp.data.dispatch( store ).toggleEditorPanelOpened( name );
			}

			window.setTimeout( function () {
				var panel = document.querySelector( '.wppe-panel' );

				if ( panel ) {
					panel.scrollIntoView( { block: 'start', behavior: 'smooth' } );
					var field = panel.querySelector( 'input' );

					if ( field ) {
						field.focus();
					}
				}
			}, 50 );
		}

		return el(
			PluginPostStatusInfo,
			{ className: 'wppe-status-row' },
			el( 'span', { className: 'wppe-status-row__label' }, t( 'expires' ) ),
			Button
				? el(
						Button,
						{
							className: 'wppe-status-row__value is-' + info.tone,
							variant: 'tertiary',
							label: state.payload.date ? info.text : t( 'none' ),
							showTooltip: false,
							onClick: reveal,
						},
						label
				  )
				: el( 'span', { className: 'wppe-status-row__value is-' + info.tone }, label )
		);
	}

	wp.plugins.registerPlugin( 'wp-post-expires', {
		render: function () {
			return el( Fragment, {}, el( ExpirationPanel ), el( StatusRow ) );
		},
		icon: 'clock',
	} );
} )( window.wp, window.wppeAdmin || {} );
