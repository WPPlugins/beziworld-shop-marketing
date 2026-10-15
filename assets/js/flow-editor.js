/**
 * Beziworld - Shop Marketing: flow editor.
 *
 * A React application built on the packages that ship with WordPress
 * (wp-element, wp-components, wp-api-fetch, wp-i18n). It is written without
 * JSX or a build step, so this file is both the source and the distributed
 * code.
 *
 * Model: the server stores a flow as a graph of steps linked by "next" (and
 * "yes"/"no" for conditions). The editor turns the graph into a tree of
 * sequences, where a condition ends its sequence and owns two branch
 * sequences, edits the tree and turns it back into a graph on save.
 */
( function ( wp, config ) {
	'use strict';

	if ( ! wp || ! wp.element || ! config ) {
		return;
	}

	var el = wp.element;
	var h = el.createElement;
	var Fragment = el.Fragment;
	var useState = el.useState;
	var useEffect = el.useEffect;
	var useMemo = el.useMemo;
	var c = wp.components;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var NS = '/' + config.namespace;

	/* ------------------------------------------------------------------ */
	/* Helpers                                                              */
	/* ------------------------------------------------------------------ */

	function clone( value ) {
		return JSON.parse( JSON.stringify( value ) );
	}

	function newId( prefix ) {
		return ( prefix || 'step' ) + '_' + Math.random().toString( 36 ).slice( 2, 8 );
	}

	function errorMessage( error ) {
		return ( error && error.message ) || __( 'Something went wrong. Please try again.', 'beziworld-shop-marketing' );
	}

	function money( amount ) {
		return Number( amount || 0 ).toLocaleString( document.documentElement.lang || undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 } ) + ( config.currency ? ' ' + config.currency : '' );
	}

	/**
	 * Replace {{tokens}} with the names of the fields they insert, for summaries.
	 */
	function humanize( text, labels ) {
		return String( text || '' ).replace( /\{\{\s*([A-Za-z0-9_.\-]+)\s*\}\}/g, function ( match, path ) {
			return labels && labels[ path ] ? labels[ path ] : match;
		} );
	}

	function percent( part, whole ) {
		if ( ! whole ) {
			return '';
		}
		return Math.round( ( part / whole ) * 100 ) + '%';
	}

	function findAction( catalog, key ) {
		return ( catalog.actions || [] ).find( function ( action ) {
			return action.key === key;
		} );
	}

	function findTrigger( catalog, key ) {
		return ( catalog.triggers || [] ).find( function ( trigger ) {
			return trigger.key === key;
		} );
	}

	function defaultsFor( action ) {
		var values = {};
		( action ? action.configFields : [] ).forEach( function ( field ) {
			if ( undefined !== field[ 'default' ] ) {
				values[ field.key ] = field[ 'default' ];
			} else {
				values[ field.key ] = 'checkbox' === field.type ? false : '';
			}
		} );
		return values;
	}

	/* ------------------------------------------------------------------ */
	/* Graph <-> tree                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Turn the stored graph into nested sequences of steps.
	 */
	function graphToTree( graph ) {
		var nodes = ( graph && graph.nodes ) || {};
		var seen = {};

		function sequence( startId ) {
			var out = [];
			var current = startId;

			while ( current && nodes[ current ] && ! seen[ current ] ) {
				seen[ current ] = true;
				var node = clone( nodes[ current ] );
				node.id = current;

				if ( 'condition' === node.type ) {
					node.yesSeq = sequence( node.yes );
					node.noSeq = sequence( node.no );
					out.push( node );
					break;
				}

				out.push( node );
				current = node.next;
			}

			return out;
		}

		var start = graph && graph.start ? graph.start : Object.keys( nodes )[ 0 ];
		return sequence( start );
	}

	/**
	 * Turn the nested sequences back into the stored graph.
	 */
	function treeToGraph( tree ) {
		var nodes = {};

		function emit( seq ) {
			seq.forEach( function ( node, index ) {
				var out = { type: node.type, config: node.config || {} };

				if ( 'action' === node.type ) {
					out.action = node.action;
				}

				if ( 'condition' === node.type ) {
					out.yes = emit( node.yesSeq || [] );
					out.no = emit( node.noSeq || [] );
				} else {
					out.next = seq[ index + 1 ] ? seq[ index + 1 ].id : '';
				}

				nodes[ node.id ] = out;
			} );

			return seq.length ? seq[ 0 ].id : '';
		}

		var start = emit( tree );
		return { start: start, nodes: nodes };
	}

	/**
	 * Return the sequence addressed by a path of [index, branch] pairs.
	 */
	function sequenceAt( tree, path ) {
		var seq = tree;
		path.forEach( function ( step ) {
			seq = seq[ step[ 0 ] ][ step[ 1 ] ];
		} );
		return seq;
	}

	/**
	 * Find a step by id; returns its sequence path and index.
	 */
	function locate( tree, id ) {
		var found = null;

		function walk( seq, path ) {
			seq.forEach( function ( node, index ) {
				if ( found ) {
					return;
				}
				if ( node.id === id ) {
					found = { path: path, index: index, node: node };
					return;
				}
				if ( 'condition' === node.type ) {
					walk( node.yesSeq || [], path.concat( [ [ index, 'yesSeq' ] ] ) );
					walk( node.noSeq || [], path.concat( [ [ index, 'noSeq' ] ] ) );
				}
			} );
		}

		walk( tree, [] );
		return found;
	}

	/**
	 * Action steps that run before a step, whose outputs it can use.
	 */
	function precedingActions( tree, id ) {
		var result = null;

		function walk( seq, before ) {
			var acc = before.slice();
			for ( var i = 0; i < seq.length; i++ ) {
				var node = seq[ i ];
				if ( node.id === id ) {
					result = acc;
					return true;
				}
				if ( 'condition' === node.type ) {
					if ( walk( node.yesSeq || [], acc ) || walk( node.noSeq || [], acc ) ) {
						return true;
					}
				}
				if ( 'action' === node.type ) {
					acc.push( node );
				}
			}
			return false;
		}

		walk( tree, [] );
		return result || [];
	}

	/* ------------------------------------------------------------------ */
	/* Summaries                                                            */
	/* ------------------------------------------------------------------ */

	function unitLabel( unit, amount ) {
		switch ( unit ) {
			case 'minutes':
				return _n( 'minute', 'minutes', amount, 'beziworld-shop-marketing' );
			case 'days':
				return _n( 'day', 'days', amount, 'beziworld-shop-marketing' );
			case 'weeks':
				return _n( 'week', 'weeks', amount, 'beziworld-shop-marketing' );
			default:
				return _n( 'hour', 'hours', amount, 'beziworld-shop-marketing' );
		}
	}

	function operatorLabel( op ) {
		var labels = {
			'==': __( 'equals', 'beziworld-shop-marketing' ),
			'!=': __( 'does not equal', 'beziworld-shop-marketing' ),
			'>': __( 'is greater than', 'beziworld-shop-marketing' ),
			'>=': __( 'is at least', 'beziworld-shop-marketing' ),
			'<': __( 'is less than', 'beziworld-shop-marketing' ),
			'<=': __( 'is at most', 'beziworld-shop-marketing' ),
			contains: __( 'contains', 'beziworld-shop-marketing' ),
			not_contains: __( 'does not contain', 'beziworld-shop-marketing' ),
			empty: __( 'is empty', 'beziworld-shop-marketing' ),
			not_empty: __( 'is not empty', 'beziworld-shop-marketing' ),
		};
		return labels[ op ] || op;
	}

	function stepTitle( catalog, node ) {
		if ( 'delay' === node.type ) {
			return __( 'Wait', 'beziworld-shop-marketing' );
		}
		if ( 'condition' === node.type ) {
			return __( 'Condition', 'beziworld-shop-marketing' );
		}
		var action = findAction( catalog, node.action );
		return action ? action.label : __( 'Choose an action', 'beziworld-shop-marketing' );
	}

	function stepSummary( catalog, node, labels ) {
		var cfg = node.config || {};

		if ( 'delay' === node.type ) {
			var amount = parseInt( cfg.amount, 10 ) || 0;
			return amount + ' ' + unitLabel( cfg.unit, amount );
		}

		if ( 'condition' === node.type ) {
			var rules = cfg.rules || [];
			if ( ! rules.length ) {
				return __( 'No rules: always "Yes".', 'beziworld-shop-marketing' );
			}
			var joiner = 'or' === cfg.logic ? ' ' + __( 'or', 'beziworld-shop-marketing' ) + ' ' : ' ' + __( 'and', 'beziworld-shop-marketing' ) + ' ';
			return rules
				.map( function ( rule ) {
					return [ humanize( rule.left, labels ), operatorLabel( rule.op ), 'empty' === rule.op || 'not_empty' === rule.op ? '' : humanize( rule.right, labels ) ].join( ' ' ).trim();
				} )
				.join( joiner );
		}

		if ( 'send_email' === node.action ) {
			return ( cfg.subject || __( '(no subject)', 'beziworld-shop-marketing' ) ) + ' · ' + humanize( cfg.to, labels );
		}

		if ( 'wc_create_coupon' === node.action ) {
			return ( cfg.amount || '' ) + ( 'percent' === cfg.discount_type ? '%' : '' ) + ' · ' + sprintf( __( 'valid %s days', 'beziworld-shop-marketing' ), cfg.expiry_days || '0' );
		}

		var action = findAction( catalog, node.action );
		return action ? action.description : '';
	}

	/* ------------------------------------------------------------------ */
	/* Flow list                                                            */
	/* ------------------------------------------------------------------ */

	function StatusBadge( props ) {
		var labels = {
			active: __( 'Active', 'beziworld-shop-marketing' ),
			inactive: __( 'Paused', 'beziworld-shop-marketing' ),
			draft: __( 'Draft', 'beziworld-shop-marketing' ),
		};
		return h( 'span', { className: 'bwsm-badge bwsm-badge--' + props.status }, labels[ props.status ] || props.status );
	}

	function RecipeGallery( props ) {
		return h(
			'div',
			{ className: 'bwsm-recipes' },
			props.recipes.map( function ( recipe ) {
				return h(
					c.Card,
					{ key: recipe.key, className: 'bwsm-recipe' + ( recipe.available ? '' : ' is-disabled' ) },
					h(
						c.CardBody,
						null,
						h( 'h3', null, recipe.name ),
						h( 'p', null, recipe.description ),
						recipe.available
							? h(
									c.Button,
									{
										variant: 'secondary',
										isBusy: props.busy === recipe.key,
										disabled: !! props.busy,
										onClick: function () {
											props.onUse( recipe.key );
										},
									},
									__( 'Use this recipe', 'beziworld-shop-marketing' )
							  )
							: h( 'p', { className: 'description' }, __( 'Requires WooCommerce.', 'beziworld-shop-marketing' ) )
					)
				);
			} )
		);
	}

	function FlowList( props ) {
		var catalog = props.catalog;
		var stateFlows = useState( null );
		var flows = stateFlows[ 0 ];
		var setFlows = stateFlows[ 1 ];
		var stateError = useState( '' );
		var stateBusy = useState( '' );

		function load() {
			apiFetch( { path: NS + '/flows' } )
				.then( setFlows )
				.catch( function ( e ) {
					stateError[ 1 ]( errorMessage( e ) );
				} );
		}

		useEffect( load, [] );

		function create( body, busyKey ) {
			stateBusy[ 1 ]( busyKey );
			apiFetch( { path: NS + '/flows', method: 'POST', data: body } )
				.then( function ( flow ) {
					props.onOpen( flow.id );
				} )
				.catch( function ( e ) {
					stateError[ 1 ]( errorMessage( e ) );
					stateBusy[ 1 ]( '' );
				} );
		}

		function setStatus( flow, active ) {
			apiFetch( { path: NS + '/flows/' + flow.id, method: 'PUT', data: { status: active ? 'active' : 'inactive' } } )
				.then( load )
				.catch( function ( e ) {
					stateError[ 1 ]( errorMessage( e ) );
				} );
		}

		function duplicate( flow ) {
			apiFetch( { path: NS + '/flows/' + flow.id + '/duplicate', method: 'POST' } )
				.then( load )
				.catch( function ( e ) {
					stateError[ 1 ]( errorMessage( e ) );
				} );
		}

		function remove( flow ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( sprintf( __( 'Delete "%s" with its statistics and run history?', 'beziworld-shop-marketing' ), flow.name ) ) ) {
				return;
			}
			apiFetch( { path: NS + '/flows/' + flow.id, method: 'DELETE' } )
				.then( load )
				.catch( function ( e ) {
					stateError[ 1 ]( errorMessage( e ) );
				} );
		}

		var header = h(
			'div',
			{ className: 'bwsm-toolbar' },
			h( 'p', { className: 'bwsm-lead' }, __( 'Automations that run on their own: when something happens in your shop, send the right email at the right time.', 'beziworld-shop-marketing' ) ),
			h(
				c.Button,
				{
					variant: 'primary',
					isBusy: 'blank' === stateBusy[ 0 ],
					disabled: !! stateBusy[ 0 ],
					onClick: function () {
						create( { name: __( 'New flow', 'beziworld-shop-marketing' ) }, 'blank' );
					},
				},
				__( 'Create a blank flow', 'beziworld-shop-marketing' )
			)
		);

		var notices = [];
		if ( config.cronWarning ) {
			notices.push(
				h(
					c.Notice,
					{ key: 'cron', status: 'info', isDismissible: false },
					__( 'WP-Cron is disabled on this site. Delays and reminders run only when a system cron job calls wp-cron.php.', 'beziworld-shop-marketing' )
				)
			);
		}
		if ( stateError[ 0 ] ) {
			notices.push(
				h(
					c.Notice,
					{
						key: 'error',
						status: 'error',
						onRemove: function () {
							stateError[ 1 ]( '' );
						},
					},
					stateError[ 0 ]
				)
			);
		}

		if ( null === flows ) {
			return h( Fragment, null, notices, h( c.Spinner ) );
		}

		var table = flows.length
			? h(
					'table',
					{ className: 'wp-list-table widefat striped bwsm-flows' },
					h(
						'thead',
						null,
						h(
							'tr',
							null,
							h( 'th', null, __( 'Flow', 'beziworld-shop-marketing' ) ),
							h( 'th', null, __( 'Active', 'beziworld-shop-marketing' ) ),
							h( 'th', { className: 'num' }, __( 'Sent', 'beziworld-shop-marketing' ) ),
							h( 'th', { className: 'num' }, __( 'Clicked', 'beziworld-shop-marketing' ) ),
							h( 'th', { className: 'num' }, __( 'Unsubscribed', 'beziworld-shop-marketing' ) ),
							h( 'th', { className: 'num' }, __( 'Orders', 'beziworld-shop-marketing' ) ),
							h( 'th', { className: 'num' }, __( 'In progress', 'beziworld-shop-marketing' ) ),
							h( 'th', null, '' )
						)
					),
					h(
						'tbody',
						null,
						flows.map( function ( flow ) {
							var stats = flow.stats || {};
							return h(
								'tr',
								{ key: flow.id },
								h(
									'td',
									null,
									h(
										'a',
										{
											href: '#',
											className: 'row-title',
											onClick: function ( event ) {
												event.preventDefault();
												props.onOpen( flow.id );
											},
										},
										flow.name || __( '(untitled)', 'beziworld-shop-marketing' )
									),
									' ',
									h( StatusBadge, { status: flow.status } ),
									h( 'div', { className: 'bwsm-muted' }, ( flow.triggerLabel || __( 'No trigger', 'beziworld-shop-marketing' ) ) + ' · ' + sprintf( _n( '%d step', '%d steps', flow.steps, 'beziworld-shop-marketing' ), flow.steps ) )
								),
								h(
									'td',
									null,
									h( c.ToggleControl, {
										__nextHasNoMarginBottom: true,
										checked: 'active' === flow.status,
										label: h( 'span', { className: 'screen-reader-text' }, sprintf( __( 'Activate %s', 'beziworld-shop-marketing' ), flow.name ) ),
										onChange: function ( value ) {
											setStatus( flow, value );
										},
									} )
								),
								h( 'td', { className: 'num' }, String( stats.sent || 0 ) ),
								h( 'td', { className: 'num' }, String( stats.clicked || 0 ), stats.sent ? h( 'span', { className: 'bwsm-muted' }, ' (' + percent( stats.clicked, stats.sent ) + ')' ) : null ),
								h( 'td', { className: 'num' }, String( stats.unsubscribed || 0 ) ),
								h(
									'td',
									{ className: 'num' },
									String( stats.conversions || 0 ),
									stats.revenue ? h( 'div', { className: 'bwsm-muted' }, money( stats.revenue ) ) : null
								),
								h( 'td', { className: 'num' }, String( ( flow.runs && flow.runs.active ) || 0 ) ),
								h(
									'td',
									{ className: 'bwsm-row-actions' },
									h(
										c.Button,
										{
											variant: 'tertiary',
											onClick: function () {
												props.onOpen( flow.id );
											},
										},
										__( 'Edit', 'beziworld-shop-marketing' )
									),
									h(
										c.Button,
										{
											variant: 'tertiary',
											onClick: function () {
												duplicate( flow );
											},
										},
										__( 'Duplicate', 'beziworld-shop-marketing' )
									),
									h(
										c.Button,
										{
											variant: 'tertiary',
											isDestructive: true,
											onClick: function () {
												remove( flow );
											},
										},
										__( 'Delete', 'beziworld-shop-marketing' )
									)
								)
							);
						} )
					)
			  )
			: h( 'div', { className: 'bwsm-empty' }, h( 'p', null, __( 'No flows yet. Start from a recipe below or create a blank flow.', 'beziworld-shop-marketing' ) ) );

		return h(
			Fragment,
			null,
			notices,
			header,
			table,
			h( 'h2', { className: 'bwsm-section-title' }, __( 'Recipes', 'beziworld-shop-marketing' ) ),
			h( RecipeGallery, {
				recipes: catalog.recipes || [],
				busy: stateBusy[ 0 ],
				onUse: function ( key ) {
					create( { recipe: key }, key );
				},
			} )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Inspector: step settings                                             */
	/* ------------------------------------------------------------------ */

	function TokenList( props ) {
		if ( ! props.groups.length ) {
			return null;
		}
		return h(
			'div',
			{ className: 'bwsm-tokens' },
			h( 'p', { className: 'bwsm-tokens__title' }, __( 'Insert data', 'beziworld-shop-marketing' ) ),
			h(
				'p',
				{ className: 'description' },
				props.target ? sprintf( __( 'Click a field to insert it into "%s".', 'beziworld-shop-marketing' ), props.target ) : __( 'Click into a text field first, then pick the data to insert.', 'beziworld-shop-marketing' )
			),
			props.groups.map( function ( group ) {
				return h(
					'div',
					{ key: group.title, className: 'bwsm-tokens__group' },
					h( 'strong', null, group.title ),
					h(
						'div',
						{ className: 'bwsm-tokens__chips' },
						Object.keys( group.fields ).map( function ( field ) {
							var token = '{{' + group.prefix + field + '}}';
							return h(
								'button',
								{
									key: field,
									type: 'button',
									className: 'bwsm-chip',
									title: token,
									disabled: ! props.target,
									onClick: function () {
										props.onInsert( token );
									},
								},
								group.fields[ field ]
							);
						} )
					)
				);
			} )
		);
	}

	/**
	 * Preview and test send of a "Send email" step. Both render the step's
	 * current, unsaved settings on the server with sample data.
	 */
	function EmailTools( props ) {
		var previewState = useState( null );
		var busyState = useState( '' );
		var toState = useState( '' );
		var messageState = useState( null );

		function payload() {
			return { trigger_key: props.triggerKey || '', config: props.config || {}, steps: props.steps || {} };
		}

		function preview() {
			busyState[ 1 ]( 'preview' );
			messageState[ 1 ]( null );
			apiFetch( { path: NS + '/email/preview', method: 'POST', data: payload() } )
				.then( previewState[ 1 ] )
				.catch( function ( e ) {
					messageState[ 1 ]( { status: 'error', text: errorMessage( e ) } );
				} )
				.then( function () {
					busyState[ 1 ]( '' );
				} );
		}

		function sendTest() {
			var data = payload();
			data.to = toState[ 0 ];
			busyState[ 1 ]( 'test' );
			messageState[ 1 ]( null );
			apiFetch( { path: NS + '/email/test', method: 'POST', data: data } )
				.then( function ( result ) {
					messageState[ 1 ]( { status: 'success', text: sprintf( __( 'Test email sent to %s.', 'beziworld-shop-marketing' ), result.to ) } );
				} )
				.catch( function ( e ) {
					messageState[ 1 ]( { status: 'error', text: errorMessage( e ) } );
				} )
				.then( function () {
					busyState[ 1 ]( '' );
				} );
		}

		var busy = busyState[ 0 ];
		var shown = previewState[ 0 ];

		return h(
			'div',
			{ className: 'bwsm-email-tools' },
			h( 'p', { className: 'bwsm-tokens__title' }, __( 'Check this email', 'beziworld-shop-marketing' ) ),
			h(
				'div',
				{ className: 'bwsm-inline' },
				h( c.Button, { variant: 'secondary', icon: 'visibility', isBusy: 'preview' === busy, disabled: '' !== busy, onClick: preview }, __( 'Preview', 'beziworld-shop-marketing' ) ),
				h( c.Button, { variant: 'secondary', icon: 'email-alt', isBusy: 'test' === busy, disabled: '' !== busy, onClick: sendTest }, __( 'Send test', 'beziworld-shop-marketing' ) )
			),
			h( c.TextControl, {
				label: __( 'Send test to', 'beziworld-shop-marketing' ),
				type: 'email',
				value: toState[ 0 ],
				placeholder: config.testEmail || '',
				help: __( 'Test emails are marked [Test], use sample data, skip the unsubscribe list and consent rules and are not counted in the statistics.', 'beziworld-shop-marketing' ),
				__nextHasNoMarginBottom: true,
				onChange: toState[ 1 ],
			} ),
			messageState[ 0 ]
				? h(
						c.Notice,
						{
							status: messageState[ 0 ].status,
							onRemove: function () {
								messageState[ 1 ]( null );
							},
						},
						messageState[ 0 ].text
				  )
				: null,
			shown
				? h(
						c.Modal,
						{
							title: sprintf( __( 'Preview: %s', 'beziworld-shop-marketing' ), shown.subject || __( '(no subject)', 'beziworld-shop-marketing' ) ),
							className: 'bwsm-preview',
							size: 'large',
							onRequestClose: function () {
								previewState[ 1 ]( null );
							},
						},
						h( 'p', { className: 'description' }, shown.source ),
						h( 'iframe', {
							className: 'bwsm-preview__frame',
							title: __( 'Email preview', 'beziworld-shop-marketing' ),
							sandbox: '',
							srcDoc: shown.html,
						} )
				  )
				: null
		);
	}

	/**
	 * Settings of a configurable trigger, shown when no step is selected.
	 */
	function TriggerSettings( props ) {
		var trigger = props.trigger;
		var cfg = props.config || {};

		if ( ! trigger || ! ( trigger.configFields || [] ).length ) {
			return null;
		}

		return h(
			'div',
			{ className: 'bwsm-trigger-settings' },
			trigger.configFields.map( function ( field ) {
				return h( c.SelectControl, {
					key: field.key,
					label: field.label,
					help: field.help,
					value: String( undefined === cfg[ field.key ] ? field.default || '' : cfg[ field.key ] ),
					options: Object.keys( field.options || {} ).map( function ( key ) {
						return { value: key, label: field.options[ key ] };
					} ),
					__nextHasNoMarginBottom: true,
					onChange: function ( value ) {
						var next = Object.assign( {}, cfg );
						next[ field.key ] = value;
						props.onChange( next );
					},
				} );
			} )
		);
	}

	function ActionSettings( props ) {
		var catalog = props.catalog;
		var node = props.node;
		var action = findAction( catalog, node.action );
		var cfg = node.config || {};
		var focusState = useState( '' );
		var focused = focusState[ 0 ];

		var options = [ { value: '', label: __( 'Choose an action', 'beziworld-shop-marketing' ) } ].concat(
			( catalog.actions || [] ).map( function ( item ) {
				return { value: item.key, label: item.group + ': ' + item.label };
			} )
		);

		function set( key, value ) {
			var next = Object.assign( {}, cfg );
			next[ key ] = value;
			props.onChange( Object.assign( {}, node, { config: next } ) );
		}

		var fields = action
			? action.configFields.map( function ( field ) {
					var value = undefined === cfg[ field.key ] ? '' : cfg[ field.key ];
					var common = {
						key: field.key,
						label: field.label + ( field.required ? ' *' : '' ),
						help: field.help,
						__nextHasNoMarginBottom: true,
					};

					if ( 'checkbox' === field.type ) {
						return h(
							c.CheckboxControl,
							Object.assign( common, {
								checked: !! value,
								onChange: function ( checked ) {
									set( field.key, checked );
								},
							} )
						);
					}

					if ( 'select' === field.type ) {
						return h(
							c.SelectControl,
							Object.assign( common, {
								value: String( value ),
								options: Object.keys( field.options || {} ).map( function ( key ) {
									return { value: key, label: field.options[ key ] };
								} ),
								onChange: function ( selected ) {
									set( field.key, selected );
								},
							} )
						);
					}

					var control = 'html' === field.type || 'textarea' === field.type ? c.TextareaControl : c.TextControl;

					return h(
						'div',
						{ key: field.key, className: 'bwsm-field' + ( focused === field.key ? ' is-target' : '' ) },
						h(
							control,
							Object.assign( common, {
								value: String( value ),
								rows: 'html' === field.type ? 12 : 4,
								type: 'number' === field.type ? 'text' : undefined,
								inputMode: 'number' === field.type ? 'decimal' : undefined,
								onFocus: function () {
									focusState[ 1 ]( field.key );
								},
								onChange: function ( text ) {
									set( field.key, text );
								},
							} )
						)
					);
			  } )
			: null;

		var targetField = action
			? action.configFields.find( function ( field ) {
					return field.key === focused;
			  } )
			: null;

		return h(
			Fragment,
			null,
			h( c.SelectControl, {
				label: __( 'Action', 'beziworld-shop-marketing' ),
				value: node.action || '',
				options: options,
				__nextHasNoMarginBottom: true,
				onChange: function ( key ) {
					props.onChange( Object.assign( {}, node, { action: key, config: defaultsFor( findAction( catalog, key ) ) } ) );
				},
			} ),
			action ? h( 'p', { className: 'description' }, action.description ) : null,
			fields,
			'send_email' === node.action ? h( EmailTools, { triggerKey: props.triggerKey, config: cfg, steps: props.precedingSteps } ) : null,
			action
				? h( TokenList, {
						groups: props.tokenGroups,
						target: targetField ? targetField.label : '',
						onInsert: function ( token ) {
							if ( targetField ) {
								set( targetField.key, String( cfg[ targetField.key ] || '' ) + token );
							}
						},
				  } )
				: null
		);
	}

	function DelaySettings( props ) {
		var cfg = props.node.config || {};

		function set( key, value ) {
			var next = Object.assign( {}, cfg );
			next[ key ] = value;
			props.onChange( Object.assign( {}, props.node, { config: next } ) );
		}

		return h(
			'div',
			{ className: 'bwsm-inline' },
			h( c.TextControl, {
				label: __( 'Wait for', 'beziworld-shop-marketing' ),
				type: 'number',
				min: 0,
				value: String( undefined === cfg.amount ? 1 : cfg.amount ),
				__nextHasNoMarginBottom: true,
				onChange: function ( value ) {
					set( 'amount', parseInt( value, 10 ) || 0 );
				},
			} ),
			h( c.SelectControl, {
				label: __( 'Unit', 'beziworld-shop-marketing' ),
				value: cfg.unit || 'hours',
				__nextHasNoMarginBottom: true,
				options: ( props.catalog.delayUnits || [] ).map( function ( unit ) {
					return { value: unit, label: unitLabel( unit, 2 ) };
				} ),
				onChange: function ( value ) {
					set( 'unit', value );
				},
			} )
		);
	}

	function ConditionSettings( props ) {
		var cfg = props.node.config || {};
		var rules = cfg.rules || [];

		function update( nextCfg ) {
			props.onChange( Object.assign( {}, props.node, { config: Object.assign( {}, cfg, nextCfg ) } ) );
		}

		function setRule( index, key, value ) {
			var next = clone( rules );
			next[ index ][ key ] = value;
			update( { rules: next } );
		}

		var tokenOptions = [ { value: '', label: __( 'Choose data', 'beziworld-shop-marketing' ) } ];
		props.tokenGroups.forEach( function ( group ) {
			Object.keys( group.fields ).forEach( function ( field ) {
				tokenOptions.push( { value: '{{' + group.prefix + field + '}}', label: group.title + ': ' + group.fields[ field ] } );
			} );
		} );

		return h(
			Fragment,
			null,
			h( c.SelectControl, {
				label: __( 'Continue on "Yes" when', 'beziworld-shop-marketing' ),
				value: cfg.logic || 'and',
				__nextHasNoMarginBottom: true,
				options: [
					{ value: 'and', label: __( 'all rules match', 'beziworld-shop-marketing' ) },
					{ value: 'or', label: __( 'any rule matches', 'beziworld-shop-marketing' ) },
				],
				onChange: function ( value ) {
					update( { logic: value } );
				},
			} ),
			rules.map( function ( rule, index ) {
				var known = tokenOptions.some( function ( option ) {
					return option.value === rule.left;
				} );
				return h(
					'div',
					{ key: index, className: 'bwsm-rule' },
					h( c.SelectControl, {
						label: __( 'Data', 'beziworld-shop-marketing' ),
						value: known ? rule.left : '',
						options: tokenOptions,
						__nextHasNoMarginBottom: true,
						onChange: function ( value ) {
							setRule( index, 'left', value );
						},
					} ),
					known ? null : h( c.TextControl, { label: __( 'Or a value with tokens', 'beziworld-shop-marketing' ), value: rule.left || '', __nextHasNoMarginBottom: true, onChange: function ( value ) { setRule( index, 'left', value ); } } ),
					h( c.SelectControl, {
						label: __( 'Comparison', 'beziworld-shop-marketing' ),
						value: rule.op || '==',
						__nextHasNoMarginBottom: true,
						options: ( props.catalog.operators || [] ).map( function ( op ) {
							return { value: op, label: operatorLabel( op ) };
						} ),
						onChange: function ( value ) {
							setRule( index, 'op', value );
						},
					} ),
					'empty' === rule.op || 'not_empty' === rule.op
						? null
						: h( c.TextControl, {
								label: __( 'Value', 'beziworld-shop-marketing' ),
								value: rule.right || '',
								__nextHasNoMarginBottom: true,
								onChange: function ( value ) {
									setRule( index, 'right', value );
								},
						  } ),
					h(
						c.Button,
						{
							variant: 'link',
							isDestructive: true,
							onClick: function () {
								var next = clone( rules );
								next.splice( index, 1 );
								update( { rules: next } );
							},
						},
						__( 'Remove rule', 'beziworld-shop-marketing' )
					)
				);
			} ),
			h(
				c.Button,
				{
					variant: 'secondary',
					onClick: function () {
						update( { rules: rules.concat( [ { left: '', op: '==', right: '' } ] ) } );
					},
				},
				__( 'Add rule', 'beziworld-shop-marketing' )
			)
		);
	}

	function Inspector( props ) {
		var node = props.node;

		if ( ! node ) {
			var trigger = findTrigger( props.catalog, props.triggerKey );
			return h(
				'div',
				{ className: 'bwsm-inspector__empty' },
				h( 'h2', null, trigger ? trigger.label : __( 'Choose a trigger', 'beziworld-shop-marketing' ) ),
				h( 'p', null, trigger ? trigger.description : __( 'Pick the event that starts this flow, then add steps below it.', 'beziworld-shop-marketing' ) ),
				h( TriggerSettings, { trigger: trigger, config: props.triggerConfig, onChange: props.onTriggerConfig } ),
				h( 'p', { className: 'description' }, __( 'Select a step to edit its settings.', 'beziworld-shop-marketing' ) )
			);
		}

		var body;
		if ( 'delay' === node.type ) {
			body = h( DelaySettings, props );
		} else if ( 'condition' === node.type ) {
			body = h( ConditionSettings, props );
		} else {
			body = h( ActionSettings, props );
		}

		return h( 'div', { className: 'bwsm-inspector__body' }, h( 'h2', null, stepTitle( props.catalog, node ) ), body );
	}

	/* ------------------------------------------------------------------ */
	/* Canvas                                                               */
	/* ------------------------------------------------------------------ */

	function AddStep( props ) {
		var open = useState( false );

		if ( ! open[ 0 ] ) {
			return h(
				'div',
				{ className: 'bwsm-add' },
				h(
					c.Button,
					{
						className: 'bwsm-add__button',
						icon: 'plus',
						label: __( 'Add a step', 'beziworld-shop-marketing' ),
						onClick: function () {
							open[ 1 ]( true );
						},
					}
				)
			);
		}

		function pick( type ) {
			open[ 1 ]( false );
			props.onAdd( type );
		}

		return h(
			'div',
			{ className: 'bwsm-add is-open' },
			h( c.Button, { variant: 'secondary', onClick: function () { pick( 'action' ); } }, __( 'Action', 'beziworld-shop-marketing' ) ),
			h( c.Button, { variant: 'secondary', onClick: function () { pick( 'delay' ); } }, __( 'Wait', 'beziworld-shop-marketing' ) ),
			props.allowCondition ? h( c.Button, { variant: 'secondary', onClick: function () { pick( 'condition' ); } }, __( 'Condition', 'beziworld-shop-marketing' ) ) : null,
			h( c.Button, { variant: 'tertiary', onClick: function () { open[ 1 ]( false ); } }, __( 'Cancel', 'beziworld-shop-marketing' ) )
		);
	}

	function StepCard( props ) {
		var node = props.node;
		var icons = { action: 'email-alt', delay: 'clock', condition: 'randomize' };
		var icon = 'action' === node.type && 'wc_create_coupon' === node.action ? 'tickets-alt' : icons[ node.type ];

		/*
		 * The card is a plain container. Selection happens through a real
		 * button holding the icon and the texts, a sibling of the tool
		 * buttons, so no interactive element is nested in another.
		 */
		return h(
			'div',
			{
				className: 'bwsm-step bwsm-step--' + node.type + ( props.selected ? ' is-selected' : '' ),
			},
			h(
				'button',
				{
					type: 'button',
					className: 'bwsm-step__select',
					'aria-pressed': props.selected ? 'true' : 'false',
					onClick: props.onSelect,
				},
				h( 'span', { className: 'bwsm-step__icon dashicons dashicons-' + icon, 'aria-hidden': 'true' } ),
				h(
					'span',
					{ className: 'bwsm-step__text' },
					h( 'span', { className: 'bwsm-step__title' }, stepTitle( props.catalog, node ) ),
					h( 'span', { className: 'bwsm-step__summary' }, stepSummary( props.catalog, node, props.labels ) )
				)
			),
			h(
				'span',
				{ className: 'bwsm-step__tools' },
				h( c.Button, {
					icon: 'arrow-up-alt2',
					label: __( 'Move up', 'beziworld-shop-marketing' ),
					size: 'small',
					disabled: ! props.canUp,
					onClick: function ( event ) {
						event.stopPropagation();
						props.onMove( -1 );
					},
				} ),
				h( c.Button, {
					icon: 'arrow-down-alt2',
					label: __( 'Move down', 'beziworld-shop-marketing' ),
					size: 'small',
					disabled: ! props.canDown,
					onClick: function ( event ) {
						event.stopPropagation();
						props.onMove( 1 );
					},
				} ),
				h( c.Button, {
					icon: 'trash',
					label: __( 'Delete step', 'beziworld-shop-marketing' ),
					size: 'small',
					isDestructive: true,
					onClick: function ( event ) {
						event.stopPropagation();
						props.onDelete();
					},
				} )
			)
		);
	}

	function Sequence( props ) {
		var seq = props.seq;
		var items = [];
		var last = seq[ seq.length - 1 ];

		seq.forEach( function ( node, index ) {
			items.push(
				h( AddStep, {
					key: 'add-' + node.id,
					allowCondition: false,
					onAdd: function ( type ) {
						props.onInsert( props.path, index, type );
					},
				} )
			);
			items.push(
				h( StepCard, {
					key: node.id,
					node: node,
					catalog: props.catalog,
					labels: props.labels,
					selected: props.selected === node.id,
					canUp: index > 0,
					canDown: index < seq.length - 1 && 'condition' !== seq[ index + 1 ].type,
					onSelect: function () {
						props.onSelect( node.id );
					},
					onMove: function ( direction ) {
						props.onMove( props.path, index, direction );
					},
					onDelete: function () {
						props.onDelete( props.path, index );
					},
				} )
			);

			if ( 'condition' === node.type ) {
				items.push(
					h(
						'div',
						{ key: 'branches-' + node.id, className: 'bwsm-branches' },
						[ 'yesSeq', 'noSeq' ].map( function ( branch ) {
							return h(
								'div',
								{ key: branch, className: 'bwsm-branch bwsm-branch--' + branch },
								h( 'span', { className: 'bwsm-branch__label' }, 'yesSeq' === branch ? __( 'Yes', 'beziworld-shop-marketing' ) : __( 'No', 'beziworld-shop-marketing' ) ),
								h(
									Sequence,
									Object.assign( {}, props, {
										seq: node[ branch ] || [],
										path: props.path.concat( [ [ index, branch ] ] ),
									} )
								)
							);
						} )
					)
				);
			}
		} );

		if ( ! last || 'condition' !== last.type ) {
			items.push(
				h( AddStep, {
					key: 'add-end',
					allowCondition: true,
					onAdd: function ( type ) {
						props.onInsert( props.path, seq.length, type );
					},
				} )
			);
			items.push( h( 'div', { key: 'end', className: 'bwsm-end' }, __( 'End', 'beziworld-shop-marketing' ) ) );
		}

		return h( 'div', { className: 'bwsm-sequence' }, items );
	}

	function RunHistory( props ) {
		var runsState = useState( null );
		var logsState = useState( {} );

		useEffect(
			function () {
				apiFetch( { path: NS + '/flows/' + props.flowId + '/runs' } ).then( runsState[ 1 ] ).catch( function () {
					runsState[ 1 ]( [] );
				} );
			},
			[ props.flowId ]
		);

		if ( null === runsState[ 0 ] ) {
			return h( c.Spinner );
		}
		if ( ! runsState[ 0 ].length ) {
			return h( 'p', { className: 'description' }, __( 'This flow has not run yet.', 'beziworld-shop-marketing' ) );
		}

		var statusLabels = {
			running: __( 'Running', 'beziworld-shop-marketing' ),
			waiting: __( 'Waiting', 'beziworld-shop-marketing' ),
			processing: __( 'Running', 'beziworld-shop-marketing' ),
			completed: __( 'Completed', 'beziworld-shop-marketing' ),
			failed: __( 'Failed', 'beziworld-shop-marketing' ),
			cancelled: __( 'Stopped', 'beziworld-shop-marketing' ),
		};

		return h(
			'table',
			{ className: 'wp-list-table widefat striped' },
			h(
				'thead',
				null,
				h( 'tr', null, h( 'th', null, __( 'Started (UTC)', 'beziworld-shop-marketing' ) ), h( 'th', null, __( 'Recipient', 'beziworld-shop-marketing' ) ), h( 'th', null, __( 'Status', 'beziworld-shop-marketing' ) ), h( 'th', null, __( 'Next step at (UTC)', 'beziworld-shop-marketing' ) ), h( 'th', null, '' ) )
			),
			h(
				'tbody',
				null,
				runsState[ 0 ].map( function ( run ) {
					var logs = logsState[ 0 ][ run.id ];
					return h(
						Fragment,
						{ key: run.id },
						h(
							'tr',
							null,
							h( 'td', null, run.created_at ),
							h( 'td', null, run.email || '' ),
							h( 'td', null, statusLabels[ run.status ] || run.status ),
							h( 'td', null, run.next_run_at || '' ),
							h(
								'td',
								null,
								h(
									c.Button,
									{
										variant: 'link',
										onClick: function () {
											apiFetch( { path: NS + '/runs/' + run.id + '/logs' } ).then( function ( entries ) {
												var next = Object.assign( {}, logsState[ 0 ] );
												next[ run.id ] = entries;
												logsState[ 1 ]( next );
											} );
										},
									},
									__( 'Show log', 'beziworld-shop-marketing' )
								)
							)
						),
						logs
							? h(
									'tr',
									null,
									h(
										'td',
										{ colSpan: 5 },
										h(
											'ul',
											{ className: 'bwsm-log' },
											logs.map( function ( entry, i ) {
												return h( 'li', { key: i, className: 'is-' + entry.level }, entry.created_at + ' · ' + entry.node_id + ' · ' + entry.message );
											} )
										)
									)
							  )
							: null
					);
				} )
			)
		);
	}

	function Editor( props ) {
		var catalog = props.catalog;
		var flowState = useState( null );
		var flow = flowState[ 0 ];
		var treeState = useState( [] );
		var tree = treeState[ 0 ];
		var selectedState = useState( '' );
		var dirtyState = useState( false );
		var savingState = useState( false );
		var noticeState = useState( null );
		var tabState = useState( 'design' );
		var triggerConfigState = useState( {} );

		useEffect(
			function () {
				apiFetch( { path: NS + '/flows/' + props.flowId } )
					.then( function ( data ) {
						flowState[ 1 ]( data );
						treeState[ 1 ]( graphToTree( data.graph ) );
						triggerConfigState[ 1 ]( ( data.graph && data.graph.trigger_config ) || {} );
					} )
					.catch( function ( e ) {
						noticeState[ 1 ]( { status: 'error', text: errorMessage( e ) } );
					} );
			},
			[ props.flowId ]
		);

		useEffect(
			function () {
				function warn( event ) {
					if ( dirtyState[ 0 ] ) {
						event.preventDefault();
						event.returnValue = '';
					}
				}
				window.addEventListener( 'beforeunload', warn );
				return function () {
					window.removeEventListener( 'beforeunload', warn );
				};
			},
			[ dirtyState[ 0 ] ]
		);

		var selectedInfo = useMemo(
			function () {
				return selectedState[ 0 ] ? locate( tree, selectedState[ 0 ] ) : null;
			},
			[ tree, selectedState[ 0 ] ]
		);

		var tokenGroups = useMemo(
			function () {
				if ( ! flow ) {
					return [];
				}
				var groups = [];
				var trigger = findTrigger( catalog, flow.trigger_key );
				if ( trigger ) {
					groups.push( { title: trigger.label, prefix: 'trigger.', fields: trigger.fields } );
				}
				if ( selectedState[ 0 ] ) {
					precedingActions( tree, selectedState[ 0 ] ).forEach( function ( node ) {
						var action = findAction( catalog, node.action );
						if ( action && Object.keys( action.fields || {} ).length ) {
							groups.push( { title: sprintf( __( 'Step: %s', 'beziworld-shop-marketing' ), action.label ), prefix: 'steps.' + node.id + '.', fields: action.fields } );
						}
					} );
				}
				return groups;
			},
			[ flow, tree, selectedState[ 0 ] ]
		);

		var precedingSteps = useMemo(
			function () {
				var steps = {};
				if ( selectedState[ 0 ] ) {
					precedingActions( tree, selectedState[ 0 ] ).forEach( function ( node ) {
						steps[ node.id ] = node.action;
					} );
				}
				return steps;
			},
			[ tree, selectedState[ 0 ] ]
		);

		var tokenLabels = useMemo(
			function () {
				var labels = {};
				if ( ! flow ) {
					return labels;
				}
				var trigger = findTrigger( catalog, flow.trigger_key );
				Object.keys( ( trigger && trigger.fields ) || {} ).forEach( function ( field ) {
					labels[ 'trigger.' + field ] = trigger.fields[ field ];
				} );
				( function collect( seq ) {
					seq.forEach( function ( node ) {
						var action = 'action' === node.type ? findAction( catalog, node.action ) : null;
						Object.keys( ( action && action.fields ) || {} ).forEach( function ( field ) {
							labels[ 'steps.' + node.id + '.' + field ] = action.fields[ field ];
						} );
						if ( 'condition' === node.type ) {
							collect( node.yesSeq || [] );
							collect( node.noSeq || [] );
						}
					} );
				} )( tree );
				return labels;
			},
			[ flow, tree ]
		);

		if ( ! flow ) {
			return noticeState[ 0 ] ? h( c.Notice, { status: 'error', isDismissible: false }, noticeState[ 0 ].text ) : h( c.Spinner );
		}

		function changeTree( mutate ) {
			var next = clone( tree );
			mutate( next );
			treeState[ 1 ]( next );
			dirtyState[ 1 ]( true );
		}

		function insert( path, index, type ) {
			var node = { id: newId( type ), type: type, config: {} };
			if ( 'delay' === type ) {
				node.config = { amount: 1, unit: 'days' };
			}
			if ( 'condition' === type ) {
				node.config = { logic: 'and', rules: [] };
				node.yesSeq = [];
				node.noSeq = [];
			}
			if ( 'action' === type ) {
				node.action = '';
			}
			changeTree( function ( draft ) {
				sequenceAt( draft, path ).splice( index, 0, node );
			} );
			selectedState[ 1 ]( node.id );
		}

		function move( path, index, direction ) {
			changeTree( function ( draft ) {
				var seq = sequenceAt( draft, path );
				var target = index + direction;
				if ( target < 0 || target >= seq.length ) {
					return;
				}
				var item = seq.splice( index, 1 )[ 0 ];
				seq.splice( target, 0, item );
			} );
		}

		function remove( path, index ) {
			var node = sequenceAt( tree, path )[ index ];
			// eslint-disable-next-line no-alert
			if ( 'condition' === node.type && ( ( node.yesSeq || [] ).length || ( node.noSeq || [] ).length ) && ! window.confirm( __( 'Delete this condition and every step in its branches?', 'beziworld-shop-marketing' ) ) ) {
				return;
			}
			changeTree( function ( draft ) {
				sequenceAt( draft, path ).splice( index, 1 );
			} );
			selectedState[ 1 ]( '' );
		}

		function updateNode( updated ) {
			changeTree( function ( draft ) {
				var info = locate( draft, updated.id );
				if ( info ) {
					sequenceAt( draft, info.path )[ info.index ] = updated;
				}
			} );
		}

		function save( status ) {
			savingState[ 1 ]( true );
			noticeState[ 1 ]( null );
			var data = { name: flow.name, trigger_key: flow.trigger_key, graph: treeToGraph( tree ) };
			data.graph.trigger_config = triggerConfigState[ 0 ];
			if ( status ) {
				data.status = status;
			}
			apiFetch( { path: NS + '/flows/' + flow.id, method: 'PUT', data: data } )
				.then( function ( saved ) {
					flowState[ 1 ]( saved );
					treeState[ 1 ]( graphToTree( saved.graph ) );
					triggerConfigState[ 1 ]( ( saved.graph && saved.graph.trigger_config ) || {} );
					dirtyState[ 1 ]( false );
					noticeState[ 1 ]( { status: 'success', text: 'active' === saved.status ? __( 'Saved. The flow is active.', 'beziworld-shop-marketing' ) : __( 'Saved.', 'beziworld-shop-marketing' ) } );
				} )
				.catch( function ( e ) {
					noticeState[ 1 ]( { status: 'error', text: errorMessage( e ) } );
				} )
				.then( function () {
					savingState[ 1 ]( false );
				} );
		}

		var triggerOptions = [ { value: '', label: __( 'Choose a trigger', 'beziworld-shop-marketing' ) } ].concat(
			( catalog.triggers || [] ).map( function ( trigger ) {
				return { value: trigger.key, label: trigger.group + ': ' + trigger.label };
			} )
		);
		var trigger = findTrigger( catalog, flow.trigger_key );

		var topbar = h(
			'div',
			{ className: 'bwsm-editor__top' },
			h(
				c.Button,
				{
					variant: 'tertiary',
					icon: 'arrow-left-alt2',
					onClick: function () {
						// eslint-disable-next-line no-alert
						if ( ! dirtyState[ 0 ] || window.confirm( __( 'Leave without saving your changes?', 'beziworld-shop-marketing' ) ) ) {
							props.onClose();
						}
					},
				},
				__( 'All flows', 'beziworld-shop-marketing' )
			),
			h( c.TextControl, {
				className: 'bwsm-editor__name',
				label: __( 'Flow name', 'beziworld-shop-marketing' ),
				hideLabelFromVision: true,
				value: flow.name,
				__nextHasNoMarginBottom: true,
				onChange: function ( value ) {
					flowState[ 1 ]( Object.assign( {}, flow, { name: value } ) );
					dirtyState[ 1 ]( true );
				},
			} ),
			h( StatusBadge, { status: flow.status } ),
			h( 'span', { className: 'bwsm-spacer' } ),
			h( c.Button, { variant: 'secondary', isBusy: savingState[ 0 ], disabled: savingState[ 0 ], onClick: function () { save( '' ); } }, __( 'Save', 'beziworld-shop-marketing' ) ),
			'active' === flow.status
				? h( c.Button, { variant: 'secondary', isDestructive: true, disabled: savingState[ 0 ], onClick: function () { save( 'inactive' ); } }, __( 'Pause', 'beziworld-shop-marketing' ) )
				: h( c.Button, { variant: 'primary', disabled: savingState[ 0 ], onClick: function () { save( 'active' ); } }, __( 'Save and activate', 'beziworld-shop-marketing' ) )
		);

		var notice = noticeState[ 0 ]
			? h(
					c.Notice,
					{
						status: noticeState[ 0 ].status,
						onRemove: function () {
							noticeState[ 1 ]( null );
						},
					},
					noticeState[ 0 ].text
			  )
			: null;

		var design = h(
			'div',
			{ className: 'bwsm-editor__layout' },
			h(
				'div',
				{ className: 'bwsm-canvas' },
				h(
					'div',
					{
						className: 'bwsm-trigger' + ( selectedState[ 0 ] ? '' : ' is-selected' ),
						onClick: function () {
							selectedState[ 1 ]( '' );
						},
					},
					h( 'span', { className: 'bwsm-trigger__label' }, __( 'When', 'beziworld-shop-marketing' ) ),
					h( c.SelectControl, {
						label: __( 'Trigger', 'beziworld-shop-marketing' ),
						hideLabelFromVision: true,
						value: flow.trigger_key || '',
						options: triggerOptions,
						__nextHasNoMarginBottom: true,
						onChange: function ( value ) {
							flowState[ 1 ]( Object.assign( {}, flow, { trigger_key: value } ) );
							dirtyState[ 1 ]( true );
						},
					} ),
					trigger ? h( 'p', { className: 'bwsm-trigger__desc' }, trigger.description ) : null
				),
				h( Sequence, {
					seq: tree,
					path: [],
					catalog: catalog,
					labels: tokenLabels,
					selected: selectedState[ 0 ],
					onSelect: selectedState[ 1 ],
					onInsert: insert,
					onMove: move,
					onDelete: remove,
				} )
			),
			h(
				'aside',
				{ className: 'bwsm-inspector' },
				h( Inspector, {
					key: selectedState[ 0 ] || 'trigger',
					catalog: catalog,
					node: selectedInfo ? selectedInfo.node : null,
					triggerKey: flow.trigger_key,
					triggerConfig: triggerConfigState[ 0 ],
					onTriggerConfig: function ( next ) {
						triggerConfigState[ 1 ]( next );
						dirtyState[ 1 ]( true );
					},
					precedingSteps: precedingSteps,
					tokenGroups: tokenGroups,
					onChange: updateNode,
				} )
			)
		);

		var stats = flow.stats || {};
		var statsBar = h(
			'div',
			{ className: 'bwsm-stats' },
			[
				[ __( 'Sent', 'beziworld-shop-marketing' ), stats.sent || 0 ],
				[ __( 'Opened', 'beziworld-shop-marketing' ), config.trackOpens ? ( stats.opened || 0 ) + ( stats.sent ? ' (' + percent( stats.opened, stats.sent ) + ')' : '' ) : __( 'Not tracked', 'beziworld-shop-marketing' ) ],
				[ __( 'Clicked', 'beziworld-shop-marketing' ), ( stats.clicked || 0 ) + ( stats.sent ? ' (' + percent( stats.clicked, stats.sent ) + ')' : '' ) ],
				[ __( 'Unsubscribed', 'beziworld-shop-marketing' ), stats.unsubscribed || 0 ],
				[ __( 'Orders', 'beziworld-shop-marketing' ), stats.conversions || 0 ],
				[ __( 'Revenue', 'beziworld-shop-marketing' ), money( stats.revenue ) ],
			].map( function ( item ) {
				return h( 'div', { key: item[ 0 ], className: 'bwsm-stat' }, h( 'span', { className: 'bwsm-stat__value' }, String( item[ 1 ] ) ), h( 'span', { className: 'bwsm-stat__label' }, item[ 0 ] ) );
			} )
		);

		return h(
			'div',
			{ className: 'bwsm-editor' },
			topbar,
			notice,
			statsBar,
			h( c.TabPanel, {
				className: 'bwsm-tabs',
				initialTabName: tabState[ 0 ],
				onSelect: tabState[ 1 ],
				tabs: [
					{ name: 'design', title: __( 'Steps', 'beziworld-shop-marketing' ) },
					{ name: 'runs', title: __( 'Run history', 'beziworld-shop-marketing' ) },
				],
				children: function ( tab ) {
					return 'runs' === tab.name ? h( RunHistory, { flowId: flow.id } ) : design;
				},
			} )
		);
	}

	/* ------------------------------------------------------------------ */
	/* App                                                                  */
	/* ------------------------------------------------------------------ */

	function App() {
		var catalogState = useState( null );
		var errorState = useState( '' );
		var openState = useState( function () {
			var match = /[?&]flow=(\d+)/.exec( window.location.search );
			return match ? parseInt( match[ 1 ], 10 ) : 0;
		} );

		useEffect( function () {
			apiFetch( { path: NS + '/catalog' } )
				.then( catalogState[ 1 ] )
				.catch( function ( e ) {
					errorState[ 1 ]( errorMessage( e ) );
				} );
		}, [] );

		function open( id ) {
			var url = new window.URL( window.location.href );
			if ( id ) {
				url.searchParams.set( 'flow', String( id ) );
			} else {
				url.searchParams.delete( 'flow' );
			}
			window.history.pushState( {}, '', url.toString() );
			openState[ 1 ]( id );
		}

		useEffect( function () {
			function onPop() {
				var match = /[?&]flow=(\d+)/.exec( window.location.search );
				openState[ 1 ]( match ? parseInt( match[ 1 ], 10 ) : 0 );
			}
			window.addEventListener( 'popstate', onPop );
			return function () {
				window.removeEventListener( 'popstate', onPop );
			};
		}, [] );

		if ( errorState[ 0 ] ) {
			return h( c.Notice, { status: 'error', isDismissible: false }, errorState[ 0 ] );
		}
		if ( ! catalogState[ 0 ] ) {
			return h( c.Spinner );
		}

		return openState[ 0 ]
			? h( Editor, {
					key: openState[ 0 ],
					flowId: openState[ 0 ],
					catalog: catalogState[ 0 ],
					onClose: function () {
						open( 0 );
					},
			  } )
			: h( FlowList, { catalog: catalogState[ 0 ], onOpen: open } );
	}

	function mount() {
		var root = document.getElementById( 'bwsm-app' );
		if ( ! root ) {
			return;
		}
		if ( el.createRoot ) {
			el.createRoot( root ).render( h( App ) );
		} else {
			el.render( h( App ), root );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', mount );
	} else {
		mount();
	}
} )( window.wp, window.bwsmEditor );
