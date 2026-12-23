/**
 * "Upload to DCAST" screen. Plain script, no build step.
 *
 * 1. Asks this site (POST dcast-live/v1/uploads) for a signed upload address for one video;
 *    the site makes that call to DCAST with the API key, which never reaches the browser.
 * 2. Sends the file to that address in pieces (PUT with Content-Range). DCAST redirects each
 *    piece to the server that stores it; a piece that fails is sent again, and a 409 answer
 *    names the byte to continue from (Upload-Offset).
 * 3. Reads the video's status through this site until DCAST says READY or FAILED.
 */
( function ( wp, cfg ) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;

	var form = document.getElementById( 'dcast-live-upload-form' );
	if ( ! form ) {
		return;
	}
	var fileInput = document.getElementById( 'dcast-live-file' );
	var titleInput = document.getElementById( 'dcast-live-title' );
	var visibility = document.getElementById( 'dcast-live-visibility' );
	var startBtn = document.getElementById( 'dcast-live-upload-start' );
	var cancelBtn = document.getElementById( 'dcast-live-upload-cancel' );
	var box = document.getElementById( 'dcast-live-upload-progress' );
	var bar = box.querySelector( 'progress' );
	var text = box.querySelector( '.dcast-live-upload-text' );
	var result = document.getElementById( 'dcast-live-upload-result' );

	var MAX_TRIES = 6;
	var POLL_MS = 5000;
	var job = null;

	function mb( bytes ) {
		return ( bytes / ( 1024 * 1024 ) ).toFixed( 1 );
	}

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

	function notice( kind, message ) {
		result.textContent = '';
		var div = document.createElement( 'div' );
		div.className = 'notice inline notice-' + kind;
		var p = document.createElement( 'p' );
		p.textContent = message;
		div.appendChild( p );
		result.appendChild( div );
		return div;
	}

	function setBusy( busy ) {
		startBtn.disabled = busy;
		fileInput.disabled = busy;
		titleInput.disabled = busy;
		visibility.disabled = busy;
		cancelBtn.hidden = ! busy;
	}

	function progress( percent, message ) {
		box.hidden = false;
		bar.value = Math.max( 0, Math.min( 100, percent ) );
		text.textContent = message;
	}

	function warnOnLeave( e ) {
		e.preventDefault();
		e.returnValue = '';
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, ms );
		} );
	}

	/** One PUT of bytes [start, end] of the file. Resolves with { status, offset, body }. */
	function putPiece( url, file, start, end, onBytes ) {
		return new Promise( function ( resolve ) {
			var xhr = new XMLHttpRequest();
			job.xhr = xhr;
			xhr.open( 'PUT', url );
			xhr.setRequestHeader( 'Content-Range', 'bytes ' + start + '-' + end + '/' + file.size );
			xhr.upload.onprogress = function ( e ) {
				onBytes( start + e.loaded );
			};
			xhr.onload = function () {
				var body = null;
				try {
					body = JSON.parse( xhr.responseText );
				} catch ( ignore ) {}
				var offset = parseInt( xhr.getResponseHeader( 'Upload-Offset' ) || '', 10 );
				resolve( { status: xhr.status, offset: isNaN( offset ) ? null : offset, body: body } );
			};
			xhr.onerror = xhr.ontimeout = function () {
				resolve( { status: 0, offset: null, body: null } );
			};
			xhr.onabort = function () {
				resolve( { status: -1, offset: null, body: null } );
			};
			xhr.send( file.slice( start, end + 1 ) );
		} );
	}

	function refusal( res ) {
		var err = res.body && res.body.error;
		var code = err && typeof err === 'object' ? err.code : err;
		var message = err && typeof err === 'object' ? err.message : '';
		/* translators: 1: HTTP status code, 2: DCAST error code or message. */
		return sprintf( __( 'DCAST refused the file (HTTP %1$s): %2$s', 'dcast-video-hosting-live-streaming-paywall' ), String( res.status ), [ code, message ].filter( Boolean ).join( ' ' ) );
	}

	async function sendFile( ticket, file ) {
		var offset = 0;
		var tries = 0;
		var onBytes = function ( sent ) {
			var pct = file.size ? ( sent / file.size ) * 100 : 100;
			/* translators: 1: megabytes sent, 2: file size in megabytes. */
			progress( pct, sprintf( __( 'Uploading: %1$s of %2$s MB', 'dcast-video-hosting-live-streaming-paywall' ), mb( Math.min( sent, file.size ) ), mb( file.size ) ) );
		};
		while ( true ) {
			var end = Math.min( offset + ticket.chunkSize, file.size ) - 1;
			var res = await putPiece( ticket.uploadUrl, file, offset, end, onBytes );
			if ( job.cancelled || res.status === -1 ) {
				throw new Error( 'cancelled' );
			}
			if ( res.status === 200 || res.status === 201 ) {
				onBytes( file.size );
				return;
			}
			if ( res.status === 202 ) {
				offset = res.offset !== null ? res.offset : end + 1;
				tries = 0;
				continue;
			}
			if ( res.status === 409 && res.offset !== null && res.offset !== offset ) {
				// DCAST names the byte it has up to; continue from there.
				offset = res.offset;
				continue;
			}
			var retryable = res.status === 0 || res.status === 408 || res.status === 429 || res.status >= 500 || ( res.status === 409 && res.body && res.body.error === 'UPLOAD_IN_PROGRESS' );
			if ( retryable && tries < MAX_TRIES ) {
				tries++;
				/* translators: %d: attempt number. */
				text.textContent = sprintf( __( 'Connection problem, trying again (attempt %d)…', 'dcast-video-hosting-live-streaming-paywall' ), tries );
				await wait( Math.min( 30000, 2000 * Math.pow( 2, tries - 1 ) ) );
				continue;
			}
			throw new Error( res.status === 0 ? __( 'The connection to DCAST was lost.', 'dcast-video-hosting-live-streaming-paywall' ) : refusal( res ) );
		}
	}

	async function watch( videoId ) {
		while ( ! job.cancelled ) {
			var st;
			try {
				st = await apiFetch( { path: '/dcast-live/v1/videos/' + encodeURIComponent( videoId ) + '/status' } );
			} catch ( err ) {
				text.textContent = errorText( err );
				await wait( POLL_MS * 2 );
				continue;
			}
			if ( st.status === 'READY' ) {
				return st;
			}
			if ( st.status === 'FAILED' ) {
				throw new Error( __( 'DCAST could not process this file. Check that it is a video and try again.', 'dcast-video-hosting-live-streaming-paywall' ) );
			}
			/* translators: %d: percent done. */
			progress( st.progress, st.status === 'PROCESSING' ? sprintf( __( 'Uploaded. DCAST is preparing the video: %d%%', 'dcast-video-hosting-live-streaming-paywall' ), st.progress ) : __( 'Uploaded. Waiting for DCAST to start preparing the video…', 'dcast-video-hosting-live-streaming-paywall' ) );
			await wait( POLL_MS );
		}
		throw new Error( 'cancelled' );
	}

	function done( videoId, title, st ) {
		var div = notice( 'success', sprintf( /* translators: %s: video title. */ __( 'The video "%s" is ready. It is now in the DCAST player block and in the list of videos.', 'dcast-video-hosting-live-streaming-paywall' ), title ) );
		var p = document.createElement( 'p' );
		if ( st.insertNonce ) {
			var f = document.createElement( 'form' );
			f.method = 'post';
			f.action = cfg.adminPost;
			f.style.display = 'inline';
			[ [ 'action', 'dcast_live_insert' ], [ 'kind', 'video' ], [ 'item_id', videoId ], [ 'target', 'new' ], [ '_wpnonce', st.insertNonce ] ].forEach( function ( kv ) {
				var i = document.createElement( 'input' );
				i.type = 'hidden';
				i.name = kv[ 0 ];
				i.value = kv[ 1 ];
				f.appendChild( i );
			} );
			var b = document.createElement( 'button' );
			b.type = 'submit';
			b.className = 'button button-primary';
			b.textContent = __( 'New post with this video', 'dcast-video-hosting-live-streaming-paywall' );
			f.appendChild( b );
			p.appendChild( f );
			p.appendChild( document.createTextNode( ' ' ) );
		}
		var a = document.createElement( 'a' );
		a.className = 'button';
		a.href = cfg.videosUrl;
		a.textContent = __( 'Open the list of videos', 'dcast-video-hosting-live-streaming-paywall' );
		p.appendChild( a );
		var code = document.createElement( 'code' );
		code.textContent = '[dcast_video id="' + videoId + '"]';
		p.appendChild( document.createTextNode( ' ' + __( 'Classic editor:', 'dcast-video-hosting-live-streaming-paywall' ) + ' ' ) );
		p.appendChild( code );
		div.appendChild( p );
	}

	async function run() {
		var file = fileInput.files && fileInput.files[ 0 ];
		if ( ! file ) {
			notice( 'error', __( 'Choose a video file first.', 'dcast-video-hosting-live-streaming-paywall' ) );
			return;
		}
		result.textContent = '';
		job = { cancelled: false, xhr: null, videoId: null, sent: false };
		setBusy( true );
		window.addEventListener( 'beforeunload', warnOnLeave );
		progress( 0, __( 'Asking DCAST for an upload address…', 'dcast-video-hosting-live-streaming-paywall' ) );
		var title = titleInput.value.trim();
		try {
			var ticket = await apiFetch( {
				path: '/dcast-live/v1/uploads',
				method: 'POST',
				data: { title: title, fileName: file.name, fileSize: file.size, visibility: visibility.value },
			} );
			job.videoId = ticket.videoId;
			await sendFile( ticket, file );
			job.sent = true;
			window.removeEventListener( 'beforeunload', warnOnLeave );
			cancelBtn.hidden = true;
			var st = await watch( ticket.videoId );
			progress( 100, __( 'Ready.', 'dcast-video-hosting-live-streaming-paywall' ) );
			done( ticket.videoId, title || file.name, st );
			form.reset();
		} catch ( err ) {
			if ( job.cancelled ) {
				box.hidden = true;
				notice( 'warning', __( 'The upload is cancelled.', 'dcast-video-hosting-live-streaming-paywall' ) );
			} else {
				notice( 'error', err instanceof Error ? err.message : errorText( err ) );
			}
		} finally {
			window.removeEventListener( 'beforeunload', warnOnLeave );
			setBusy( false );
		}
	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		run();
	} );

	cancelBtn.addEventListener( 'click', function () {
		if ( ! job || job.sent ) {
			return;
		}
		job.cancelled = true;
		if ( job.xhr ) {
			job.xhr.abort();
		}
		if ( job.videoId ) {
			// The half-uploaded video is removed from the DCAST account, so no empty card is left there.
			apiFetch( { path: '/dcast-live/v1/uploads/' + encodeURIComponent( job.videoId ), method: 'DELETE' } ).catch( function ( err ) {
				notice( 'error', errorText( err ) );
			} );
		}
	} );
} )( window.wp, window.dcastLiveUpload || {} );
