/**
 * WP Post Expires — block editor document setting panel.
 *
 * Vanilla JavaScript: no JSX, no build step, no npm dependency, no remote
 * resource. The script is shipped exactly as written here.
 *
 * The panel edits a single meta, `_wppe_ui`, which holds a JSON payload
 * expressed in the site time zone. The conversion to the UTC timestamp stored
 * in `_wppe_expire_at` is always performed server side, never here.
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data || ! wp.i18n ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var components = wp.components || {};
	var useSelect = wp.data.useSelect;
	var useEntityProp = wp.coreData && wp.coreData.useEntityProp;

	var PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	if ( ! PluginDocumentSettingPanel || ! useEntityProp || ! useSelect || ! components.TextControl ) {
		return;
	}

	var UI_META = '_wppe_ui';

	var actions = config.actions || {};
	var actionArgs = config.actionArgs || {};
	var argFields = config.argFields || {};
	var supported = config.postTypes || [];
	var defaultAction = config.defaultAction || '';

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
	 * The panel.
	 *
	 * @return {Object|null} Element.
	 */
	function ExpirationPanel() {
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

		/**
		 * Write a partial change back to the meta.
		 *
		 * @param {Object} patch Partial payload.
		 * @return {void}
		 */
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

		/**
		 * Update a single action argument.
		 *
		 * @param {string} name  Argument name.
		 * @param {*}      value Value.
		 * @return {void}
		 */
		function updateArg( name, value ) {
			var args = {};

			Object.keys( payload.args ).forEach( function ( key ) {
				args[ key ] = payload.args[ key ];
			} );

			args[ name ] = value;
			update( { args: args } );
		}

		var children = [
			el( components.TextControl, {
				key: 'date',
				type: 'datetime-local',
				className: 'wppe-panel__date',
				label: __( 'Expiration date and time', 'wp-post-expires' ),
				value: payload.date,
				help: __( 'Site time zone:', 'wp-post-expires' ) + ' ' + String( config.timezone || 'UTC' ),
				onChange: function ( next ) {
					update( { date: next || '' } );
				},
			} ),
		];

		if ( payload.date ) {
			children.push(
				el( components.SelectControl, {
					key: 'action',
					label: __( 'Action on expiration', 'wp-post-expires' ),
					value: payload.action,
					options: toOptions( actions ),
					onChange: function ( next ) {
						update( { action: next } );
					},
				} )
			);

			( actionArgs[ payload.action ] || [] ).forEach( function ( name ) {
				var definition = argFields[ name ] || { type: 'text', label: name, options: {} };
				var value = Object.prototype.hasOwnProperty.call( payload.args, name )
					? payload.args[ name ]
					: definition[ 'default' ];

				if ( definition.type === 'select' ) {
					children.push(
						el( components.SelectControl, {
							key: 'arg-' + name,
							label: String( definition.label ),
							help: definition.help,
							value: value === undefined || value === null ? '' : String( value ),
							options: toOptions( definition.options ),
							onChange: function ( next ) {
								updateArg( name, next );
							},
						} )
					);
					return;
				}

				if ( definition.type === 'terms' ) {
					children.push(
						el( components.SelectControl, {
							key: 'arg-' + name,
							label: String( definition.label ),
							multiple: true,
							value: Array.isArray( value ) ? value.map( String ) : [],
							options: toOptions( definition.options ),
							onChange: function ( next ) {
								updateArg( name, Array.isArray( next ) ? next : [ next ] );
							},
						} )
					);
					return;
				}

				children.push(
					el( components.TextControl, {
						key: 'arg-' + name,
						label: String( definition.label ),
						help: definition.help,
						value: value === undefined || value === null ? '' : String( value ),
						onChange: function ( next ) {
							updateArg( name, next );
						},
					} )
				);
			} );

			if ( components.Button ) {
				children.push(
					el(
						components.Button,
						{
							key: 'clear',
							variant: 'link',
							isLink: true,
							isDestructive: true,
							className: 'wppe-panel__clear',
							onClick: function () {
								update( { date: '' } );
							},
						},
						__( 'Remove the expiration date', 'wp-post-expires' )
					)
				);
			}
		} else {
			children.push(
				el(
					'p',
					{ key: 'none', className: 'wppe-panel__none', role: 'status' },
					__( 'This content never expires.', 'wp-post-expires' )
				)
			);
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: 'wppe-expiration',
				title: __( 'Expiration', 'wp-post-expires' ),
				className: 'wppe-panel',
				icon: 'clock',
			},
			el( Fragment, {}, children )
		);
	}

	wp.plugins.registerPlugin( 'wp-post-expires', {
		render: ExpirationPanel,
		icon: 'clock',
	} );
} )( window.wp, window.wppeAdmin || {} );
