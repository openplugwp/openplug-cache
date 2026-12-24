/**
 * The page of the plugin: carries on the work under way, and checks the site when it has not been checked.
 */
( () => {
	const pause = ( time ) => new Promise( ( done ) => setTimeout( done, time ) );
	const post = async ( url, fields ) => {
		const response = await fetch( url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( fields ) } );
		const answer = await response.json();
		if ( ! answer.success ) {
			throw new Error();
		}
		return answer.data;
	};

	// Opens a page in place of the server, as somebody who is not logged in.
	const visit = async ( url, ask ) => {
		const stop = new AbortController();
		const timer = setTimeout( () => stop.abort(), 20000 );
		const started = performance.now();
		try {
			const response = await fetch( url, { credentials: 'omit', cache: 'no-store', headers: { 'X-OPSpeed-Ask': ask }, signal: stop.signal } );
			await response.text();
			return { seconds: ( performance.now() - started ) / 1000, status: response.status, state: response.headers.get( 'x-opspeed' ) || '', why: response.headers.get( 'x-opspeed-why' ) || '' };
		} catch ( error ) {
			return { seconds: 0, status: 0, state: '', why: '' };
		} finally {
			clearTimeout( timer );
		}
	};

	document.querySelectorAll( '[data-openplug-job]' ).forEach( async ( box ) => {
		const data = JSON.parse( box.dataset.openplugJob );
		const bar = box.querySelector( 'progress' );
		const text = box.querySelector( '[role="status"]' );
		let failures = 0;
		let stopped = false;
		box.querySelector( 'form' ).addEventListener( 'submit', () => ( stopped = true ) );
		for ( let seen = null; ! stopped; ) {
			try {
				const now = await post( data.url, { action: 'openplug_cache_job', _wpnonce: data.nonce, what: 'step', ...( seen ? { seen: JSON.stringify( seen ) } : {} ) } );
				failures = 0;
				seen = null;
				if ( stopped ) {
					return;
				}
				if ( now.state !== 'running' ) {
					bar.value = bar.max;
					location.replace( data.back );
					return;
				}
				bar.max = Math.max( 1, now.total );
				bar.value = now.done;
				if ( text.textContent !== `${ now.message }…` ) {
					text.textContent = `${ now.message }…`;
				}
				if ( now.visit ) {
					seen = await visit( now.visit, now.ask );
				}
				await pause( 200 );
			} catch ( error ) {
				if ( ++failures > 4 ) {
					text.textContent = data.lost;
					return;
				}
				await pause( 2000 * failures );
			}
		}
	} );

	// Whether Cloudflare keeps the pages can be told only from outside: the browser opens one as a visitor.
	document.querySelectorAll( '[data-openplug-edge]' ).forEach( async ( box ) => {
		const data = JSON.parse( box.dataset.openplugEdge );
		try {
			const response = await fetch( data.page, { credentials: 'omit', cache: 'no-store' } );
			const answer = await post( data.url, { action: 'openplug_cache_edge', _wpnonce: data.nonce, status: response.headers.get( 'cf-cache-status' ) || '' } );
			if ( answer.changed && ! document.querySelector( '[data-openplug-job]' ) ) {
				location.reload();
			}
		} catch ( error ) {
			// Another time.
		}
	} );

	document.querySelectorAll( '[data-openplug-check]' ).forEach( async ( box ) => {
		const data = JSON.parse( box.dataset.openplugCheck );
		const text = box.querySelector( '.openplug-status .openplug-head p' );
		if ( text ) {
			text.setAttribute( 'role', 'status' );
			text.textContent = data.wait;
		}
		try {
			box.innerHTML = ( await post( data.url, { action: 'openplug_cache_check', _wpnonce: data.nonce } ) ).html;
		} catch ( error ) {
			if ( text ) {
				text.textContent = data.lost;
			}
		}
	} );
} )();
