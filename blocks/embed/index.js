/**
 * DCAST player block (editor side). Plain script, no build step.
 * The list comes from the plugin's own REST route (dcast-live/v1/items), which calls DCAST
 * on the server; the API key never reaches the browser. The front end is rendered in PHP.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var be = wp.blockEditor;
	var c = wp.components;
	var ServerSideRender = wp.serverSideRender;
	var apiFetch = wp.apiFetch;

	function errorText( err ) {
		var parts = [];
		if ( err && err.message ) {
			parts.push( err.message );
		}
		if ( err && err.data && err.data.howToFix ) {
			parts.push( err.data.howToFix );
		}
		return parts.join( ' ' ) || __( 'DCAST did not answer.', 'dcast-video-hosting-live-streaming-paywall' );
	}

	function useItems( kind, search ) {
		var state = useState( { loading: true, items: [], error: '' } );
		var data = state[ 0 ];
		var setData = state[ 1 ];

		useEffect(
			function () {
				var alive = true;
				setData( { loading: true, items: [], error: '' } );
				// Typing in the search box waits for a pause, so each keystroke is not a DCAST request.
				var timer = setTimeout( function () {
				apiFetch( {
					path: '/dcast-live/v1/items?kind=' + encodeURIComponent( kind ) + '&search=' + encodeURIComponent( search || '' ),
				} ).then(
					function ( res ) {
						if ( alive ) {
							setData( { loading: false, items: ( res && res.items ) || [], error: '' } );
						}
					},
					function ( err ) {
						if ( alive ) {
							setData( { loading: false, items: [], error: errorText( err ) } );
						}
					}
				);
				}, search ? 400 : 0 );
				return function () {
					alive = false;
					clearTimeout( timer );
				};
			},
			[ kind, search ]
		);
		return data;
	}

	function Picker( props ) {
		var kind = props.kind;
		var searchState = useState( '' );
		var search = searchState[ 0 ];
		var data = useItems( kind, kind === 'video' ? search : '' );

		var kindControl = el( c.RadioControl, {
			label: __( 'Show', 'dcast-video-hosting-live-streaming-paywall' ),
			selected: kind,
			options: [
				{ label: __( 'Live stream', 'dcast-video-hosting-live-streaming-paywall' ), value: 'stream' },
				{ label: __( 'Video', 'dcast-video-hosting-live-streaming-paywall' ), value: 'video' },
			],
			onChange: function ( v ) {
				props.onKind( v );
			},
		} );

		var body;
		if ( data.loading ) {
			body = el( c.Spinner );
		} else if ( data.error ) {
			body = el( c.Notice, { status: 'error', isDismissible: false }, data.error );
		} else if ( ! data.items.length ) {
			body = el(
				'p',
				null,
				kind === 'video'
					? __( 'No videos in this DCAST account yet.', 'dcast-video-hosting-live-streaming-paywall' )
					: __( 'No streams in this DCAST account yet. Create one on the DCAST screen of the WordPress admin.', 'dcast-video-hosting-live-streaming-paywall' )
			);
		} else {
			body = el(
				'ul',
				{ style: { listStyle: 'none', margin: 0, padding: 0, width: '100%' } },
				data.items.map( function ( item ) {
					return el(
						'li',
						{ key: item.id, style: { margin: '0 0 6px' } },
						el(
							c.Button,
							{
								variant: 'secondary',
								onClick: function () {
									props.onPick( item.id );
								},
							},
							( item.title || item.id ) + ( item.status ? ' (' + item.status + ')' : '' )
						)
					);
				} )
			);
		}

		return el(
			c.Placeholder,
			{ icon: 'video-alt3', label: __( 'DCAST player', 'dcast-video-hosting-live-streaming-paywall' ), instructions: __( 'Pick a stream or a video from your DCAST account.', 'dcast-video-hosting-live-streaming-paywall' ) },
			el(
				'div',
				{ style: { width: '100%' } },
				kindControl,
				kind === 'video'
					? el( c.TextControl, {
							label: __( 'Search videos', 'dcast-video-hosting-live-streaming-paywall' ),
							value: search,
							onChange: searchState[ 1 ],
					  } )
					: null,
				body
			)
		);
	}

	function Edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;
		var blockProps = be.useBlockProps();

		var inspector = el(
			be.InspectorControls,
			null,
			el(
				c.PanelBody,
				{ title: __( 'DCAST player', 'dcast-video-hosting-live-streaming-paywall' ) },
				a.kind === 'stream'
					? el( c.ToggleControl, {
							label: __( 'Show the live chat', 'dcast-video-hosting-live-streaming-paywall' ),
							checked: !! a.chat,
							onChange: function ( v ) {
								set( { chat: v } );
							},
					  } )
					: null,
				el( c.ToggleControl, {
					label: __( 'Fit the width of the page', 'dcast-video-hosting-live-streaming-paywall' ),
					checked: a.responsive !== false,
					onChange: function ( v ) {
						set( { responsive: v } );
					},
				} ),
				a.itemId
					? el(
							c.Button,
							{
								variant: 'secondary',
								onClick: function () {
									set( { itemId: '' } );
								},
							},
							__( 'Choose another', 'dcast-video-hosting-live-streaming-paywall' )
					  )
					: null
			)
		);

		if ( ! a.itemId ) {
			return el(
				'div',
				blockProps,
				inspector,
				el( Picker, {
					kind: a.kind || 'stream',
					onKind: function ( v ) {
						set( { kind: v, chat: v === 'stream' ? a.chat : false } );
					},
					onPick: function ( id ) {
						set( { itemId: id } );
					},
				} )
			);
		}

		return el(
			'div',
			blockProps,
			inspector,
			el( ServerSideRender, { block: 'dcast-live/embed', attributes: a } )
		);
	}

	wp.blocks.registerBlockType( 'dcast-live/embed', {
		edit: Edit,
		save: function () {
			return null;
		},
	} );
} )( window.wp );
