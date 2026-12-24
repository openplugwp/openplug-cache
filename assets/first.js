/**
 * Finds the largest picture at the top of each kind of page, by opening one of each, out of sight.
 */
( () => {
	const pause = ( time ) => new Promise( ( done ) => setTimeout( done, time ) );
	const web = ( address ) => /^https?:/.test( address );

	// The names that say what a picture is, not which one it is or whether it has loaded.
	const classesOf = ( picture ) => [ ...picture.classList ].filter( ( name ) => ! /\d{2,}|lazy|load|enter|visible|animat|active|current|^(?:attachment|size|align|wp-image|ls|is|has)-/i.test( name ) ).slice( 0, 6 );

	const largest = ( view, width, height ) => {
		const { document: page } = view;
		let best = null;
		let most = 0.08 * width * height; // Smaller than this, it is not what one looks at.
		for ( const element of page.body.querySelectorAll( '*' ) ) {
			const box = element.getBoundingClientRect();
			const room = Math.max( 0, Math.min( box.right, width ) - Math.max( box.left, 0 ) ) * Math.max( 0, Math.min( box.bottom, height ) - Math.max( box.top, 0 ) );
			if ( room <= most ) {
				continue;
			}
			const style = view.getComputedStyle( element );
			if ( style.visibility !== 'visible' || element.closest( '.openplug-consent, dialog' ) ) {
				continue;
			}
			if ( element.tagName === 'IMG' ) {
				const address = [ element.currentSrc, element.src, element.dataset.src, element.dataset.lazySrc ].find( ( one ) => one && ! one.startsWith( 'data:' ) );
				if ( address ) {
					best = { what: 'img', address: new URL( address, page.baseURI ).href, element };
					most = room;
				}
				continue;
			}
			const back = element.tagName === 'VIDEO' ? element.poster : ( style.backgroundImage.match( /url\("?([^")]+)"?\)/ ) || [] )[ 1 ];
			const isPattern = element.tagName !== 'VIDEO' && style.backgroundRepeat === 'repeat' && style.backgroundSize === 'auto';
			if ( back && web( back ) && ! isPattern ) {
				best = { what: 'file', address: back };
				most = room;
			}
		}
		if ( ! best || ! web( best.address ) ) {
			return {};
		}
		if ( best.what === 'file' ) {
			return best;
		}
		const classes = classesOf( best.element );
		const like = [ ...page.images ].filter( ( picture ) => classes.every( ( name ) => picture.classList.contains( name ) ) );
		return { what: 'img', address: best.address, classes, nth: Math.max( 0, like.indexOf( best.element ) ) };
	};

	const look = async ( url, name, width, height ) => {
		const frame = document.createElement( 'iframe' );
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.tabIndex = -1;
		frame.inert = true;
		frame.style.cssText = `position:fixed;top:0;left:0;z-index:-1;width:${ width }px;height:${ height }px;border:0;opacity:0;pointer-events:none`;
		const address = new URL( url );
		address.searchParams.set( 'openplug-speed-look', '1' );
		const loaded = new Promise( ( done ) => ( frame.onload = done ) );
		frame.src = address.href;
		document.body.append( frame );
		try {
			await Promise.race( [ loaded, pause( 20000 ) ] );
			await pause( 1200 ); // Sliders and the like take their place.
			const view = frame.contentWindow;
			const mark = view.document.querySelector( 'meta[name="openplug-speed"]' );
			return mark ? { kind: mark.content, page: url, width: name, ...largest( view, width, height ) } : null;
		} catch ( error ) {
			return null; // The browser does not let us look inside.
		} finally {
			frame.remove();
		}
	};

	document.querySelectorAll( '[data-openplug-first]' ).forEach( ( button ) => {
		const data = JSON.parse( button.dataset.openplugFirst );
		const text = button.closest( 'li' ).querySelector( '[role="status"]' );
		const say = ( words ) => {
			text.hidden = false;
			text.textContent = words;
		};
		button.addEventListener( 'click', async () => {
			button.disabled = true;
			const seen = [];
			for ( const [ place, url ] of data.pages.entries() ) {
				say( data.wait.replace( '%1$s', place + 1 ).replace( '%2$s', data.pages.length ) );
				seen.push( ...( await Promise.all( [ look( url, 'phone', 412, 823 ), look( url, 'wide', 1366, 768 ) ] ) ).filter( Boolean ) );
				if ( ! place && ! seen.length ) {
					break; // If it can't look at the first one, it can't look at the others.
				}
			}
			button.disabled = false;
			if ( ! seen.length ) {
				say( data.closed );
				return;
			}
			try {
				const response = await fetch( data.url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { action: 'openplug_cache_first', _wpnonce: data.nonce, seen: JSON.stringify( seen ) } ) } );
				const answer = await response.json();
				if ( ! answer.success ) {
					throw new Error();
				}
				if ( ! answer.data.found ) {
					say( data.nothing );
					return;
				}
				location.assign( data.then );
				if ( data.then.includes( '#' ) ) {
					location.reload();
				}
			} catch ( error ) {
				say( data.lost );
			}
		} );
	} );
} )();
