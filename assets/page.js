/**
 * "Is this page fast?": the answer, over the page. In a corner of its own, so that no theme can change how it looks.
 */
( () => {
	const data = window.openplugCachePage;
	const words = data.words;
	const items = ( name ) => document.querySelector( `#wp-admin-bar-openplug-cache${ name } > a` );
	if ( ! items( '' ) || ! window.HTMLDialogElement ) {
		return;
	}
	const host = document.createElement( 'div' );
	const root = host.attachShadow( { mode: 'open' } );
	root.innerHTML = `<style>
		dialog { box-sizing: border-box; width: min(560px, calc(100vw - 32px)); max-height: calc(100vh - 64px); padding: 24px; overflow: auto; border: 0; border-radius: 8px; background: #fff; color: #1d2327; box-shadow: 0 8px 40px rgba(0, 0, 0, .3); font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
		dialog::backdrop { background: rgba(0, 0, 0, .5); }
		h2 { margin: 0 0 4px; font-size: 20px; line-height: 1.3; }
		h3 { margin: 0 0 4px; font-size: 15px; }
		p { margin: 0 0 12px; overflow-wrap: anywhere; }
		ul { margin: 0 0 12px; padding: 0; list-style: none; }
		li { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 12px; padding: 8px 0; border-top: 1px solid #dcdcde; overflow-wrap: anywhere; }
		a { color: #135e96; }
		.answer { margin-bottom: 16px; padding-inline-start: 14px; border-inline-start: 4px solid #787c82; }
		.good { border-color: #007017; } .warning { border-color: #996800; } .bad { border-color: #b32d2e; }
		.note { padding: 8px 12px; background: #edfaef; }
		.soft { color: #50575e; font-size: 14px; }
		li > span:first-child { display: flex; flex: 1 1 60%; align-items: center; gap: 10px; }
		li img { flex: none; width: 44px; height: 44px; object-fit: cover; border-radius: 4px; background: #f0f0f1; }
		.wide { flex-basis: 100%; }
		.weight { padding-top: 16px; border-top: 1px solid #dcdcde; }
		.buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
		button, a.button { box-sizing: border-box; min-height: 40px; padding: 8px 14px; border: 1px solid #135e96; border-radius: 4px; background: #fff; color: #135e96; font: inherit; line-height: 22px; text-decoration: none; cursor: pointer; }
		.main { background: #135e96 !important; color: #fff !important; }
		:focus-visible { outline: 3px solid #72aee6; outline-offset: 2px; }
		[hidden] { display: none !important; }
	</style><dialog aria-labelledby="title"><div class="answer"><h2 id="title" tabindex="-1"></h2><p class="text" role="status"></p><a class="button solve" hidden></a></div><p class="note" hidden></p><section class="weight"></section><p class="soft you"></p><div class="buttons"><button class="main close"></button><button class="again"></button><button class="clear"></button></div></dialog>`;
	const part = ( name ) => root.querySelector( name );
	const dialog = part( 'dialog' );
	part( '.you' ).textContent = words.you;
	part( '.close' ).textContent = words.close;
	part( '.again' ).textContent = words.again;
	part( '.clear' ).textContent = words.clear;
	part( '.clear' ).hidden = ! items( '-one' );
	part( '.close' ).addEventListener( 'click', () => dialog.close() );
	dialog.addEventListener( 'click', ( event ) => event.target === dialog && dialog.close() );

	const add = ( where, tag, text ) => {
		const piece = document.createElement( tag );
		piece.textContent = text;
		where.append( piece );
		return piece;
	};
	const size = ( bytes ) => ( bytes >= 1e6 ? `${ ( bytes / 1e6 ).toLocaleString( undefined, { maximumFractionDigits: 1 } ) } MB` : `${ Math.max( 1, Math.round( bytes / 1000 ) ).toLocaleString() } KB` );

	// Who a file belongs to: a plugin, the theme, WordPress, a picture by itself, another site.
	let folders = {}; // Folders and names of the plugins and themes. They come with the answer.
	const isPicture = ( name ) => /\.(?:jpe?g|png|gif|webp|avif|bmp|tiff?|svg)(?:\?|$)/i.test( name );
	const ownerOf = ( name ) => {
		const place = new URL( name );
		if ( place.origin !== location.origin && ! place.pathname.includes( '/wp-content/' ) ) {
			return isPicture( name ) ? { key: name, kind: 'picture' } : { key: place.hostname, kind: 'site', label: place.hostname };
		}
		const [ , kind, folder ] = place.pathname.match( /\/wp-content\/(plugins|mu-plugins|themes)\/([^/]+)/ ) || [];
		if ( kind ) {
			const slug = decodeURIComponent( folder );
			const isTheme = kind === 'themes';
			const label = ( isTheme ? words.theme : words.plugin ).replace( '%s', () => folders[ `${ isTheme ? 'theme' : 'plugin' }/${ slug }` ] || slug );
			return { key: `${ kind }/${ slug }`, kind: isTheme ? 'theme' : 'plugin', label, search: folders[ `plugin/${ slug }` ] || '' };
		}
		if ( isPicture( name ) ) {
			return { key: name, kind: 'picture' };
		}
		if ( /\/wp-(?:includes|admin)\//.test( place.pathname ) ) {
			return { key: 'wordpress', kind: 'wordpress', label: 'WordPress' };
		}
		if ( /\.(?:mp4|webm|mov|m4v|ogv|mp3|m4a|wav|ogg)$/i.test( place.pathname ) ) {
			return { key: name, kind: 'media' };
		}
		return { key: 'own', kind: 'own', label: words.own };
	};

	// What the browser has loaded to show this page: its own numbers, nothing is downloaded again.
	const weigh = () => {
		const box = part( '.weight' );
		box.textContent = '';
		const owners = new Map();
		const silent = new Map();
		let total = 0;
		let count = 1; // The page itself.
		const seen = new Set();
		performance.getEntriesByType( 'resource' ).forEach( ( file ) => {
			// The toolbar and what belongs to it are only for who is logged in.
			if ( ! /^https?:/.test( file.name ) || seen.has( file.name ) || /admin-bar|dashicons|admin-ajax\.php|\/openplug-cache\/assets\//.test( file.name ) || /beacon|eventsource/.test( file.initiatorType ) ) {
				return;
			}
			seen.add( file.name );
			if ( ! file.encodedBodySize ) {
				const { hostname, origin } = new URL( file.name );
				if ( origin !== location.origin ) {
					silent.set( hostname, ( silent.get( hostname ) || 0 ) + 1 );
				}
				return;
			}
			total += file.encodedBodySize;
			count++;
			const owner = ownerOf( file.name );
			const known = owners.get( owner.key ) || { ...owner, bytes: 0, files: 0 };
			known.bytes += file.encodedBodySize;
			known.files++;
			owners.set( owner.key, known );
		} );
		const page = performance.getEntriesByType( 'navigation' )[ 0 ];
		if ( page && page.encodedBodySize ) {
			total += page.encodedBodySize;
			owners.set( 'page', { key: 'page', kind: 'page', label: words.itself, bytes: page.encodedBodySize, files: 1 } );
		}
		const sorted = [ ...owners.values() ].sort( ( one, two ) => two.bytes - one.bytes );
		const isHeavy = total > 3e6 || sorted.some( ( { kind, bytes } ) => bytes > ( kind === 'picture' ? 500000 : 1000000 ) );
		add( box, 'h3', words.weight );
		add( box, 'p', `${ words.total.replace( '%1$s', size( total ) ).replace( '%2$s', count.toLocaleString() ) } ${ isHeavy ? words.heavy : words.light }` );
		const top = sorted.filter( ( { bytes } ) => bytes > 50000 ).slice( 0, isHeavy ? 6 : 3 );
		const list = top.length ? add( box, 'ul', '' ) : null;
		top.forEach( ( one ) => {
			const row = add( list, 'li', '' );
			const start = add( row, 'span', '' );
			const isFile = one.kind === 'picture' || one.kind === 'media';
			const place = isFile ? new URL( one.key ) : null;
			const file = isFile ? decodeURIComponent( place.pathname.split( '/' ).pop() ) || place.hostname : '';
			if ( one.kind === 'picture' ) {
				const small = add( start, 'img', '' );
				small.src = one.key;
				small.alt = '';
			}
			add( start, 'span', isFile ? ( one.kind === 'picture' ? words.picture : words.media ).replace( '%s', () => ( place.origin === location.origin ? file : `${ file }, ${ place.hostname }` ) ) : one.label );
			const end = add( row, 'span', size( one.bytes ) );
			const link = ( href, text ) => {
				end.append( ' ' );
				const made = add( end, 'a', text );
				made.href = href;
				made.setAttribute( 'aria-label', `${ text }: ${ isFile ? file : one.label }` );
			};
			if ( isFile && place.pathname.includes( data.uploads ) ) {
				// Without the size WordPress adds to the name of each copy.
				link( data.library + encodeURIComponent( file.replace( /(?:-scaled|-\d+x\d+)?\.\w+$/, '' ) ), words.find );
			} else if ( one.kind === 'plugin' && one.search && data.plugins ) {
				link( data.plugins + encodeURIComponent( one.search ), words.find );
			}
			const shown = one.kind === 'picture' ? [ ...document.images ].filter( ( image ) => image.currentSrc === one.key && image.clientWidth ) : [];
			const width = Math.max( 0, ...shown.map( ( image ) => image.clientWidth ) );
			// "naturalWidth" follows "sizes", so the real width is asked to a picture of our own.
			if ( width && one.bytes > 100000 ) {
				const real = new Image();
				real.onload = () => {
					if ( real.naturalWidth > 2.5 * width ) {
						add( row, 'span', words.large.replace( '%1$s', real.naturalWidth.toLocaleString() ).replace( '%2$s', width.toLocaleString() ) ).className = 'soft wide';
					}
				};
				real.src = one.key;
			}
		} );
		const has = ( kind ) => top.some( ( one ) => one.kind === kind );
		if ( isHeavy && has( 'picture' ) ) {
			add( box, 'p', words.pictures );
		}
		if ( isHeavy && has( 'plugin' ) ) {
			add( box, 'p', words.plugins );
		}
		if ( isHeavy && has( 'media' ) ) {
			add( box, 'p', words.films );
		}
		const others = [ ...silent ].sort( ( one, two ) => two[ 1 ] - one[ 1 ] );
		const more = [ others.length ? words.unknown.replace( '%s', () => others.slice( 0, 6 ).map( ( [ host, files ] ) => `${ host } (${ files })` ).join( ', ' ) ) : '', scrollY < 200 && document.documentElement.scrollHeight > 3 * innerHeight ? words.late : '' ].filter( Boolean ).join( ' ' );
		if ( more ) {
			add( box, 'p', more ).className = 'soft';
		}
	};

	let turn = 0;
	const ask = async ( what ) => {
		const mine = ++turn;
		if ( ! dialog.open ) {
			dialog.showModal();
		}
		part( '.answer' ).className = 'answer';
		part( 'h2' ).textContent = words.title;
		part( '.text' ).textContent = what === 'look' ? words.wait : words.clearing;
		part( '.solve' ).hidden = true;
		part( '.note' ).hidden = true;
		root.querySelectorAll( '.again, .clear' ).forEach( ( button ) => ( button.disabled = true ) );
		weigh();
		let answer;
		try {
			const response = await fetch( data.url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { action: 'openplug_cache_page', _wpnonce: data.nonce, page: data.page, what } ) } );
			answer = await response.json();
		} catch ( error ) {
			answer = { success: false };
		}
		if ( mine !== turn ) {
			return;
		}
		root.querySelectorAll( '.again, .clear' ).forEach( ( button ) => ( button.disabled = false ) );
		if ( ! answer.success ) {
			part( '.text' ).textContent = words.failed;
			return;
		}
		const now = answer.data;
		folders = now.names || {};
		weigh(); // Again, now that the names are known.
		part( '.answer' ).className = `answer ${ now.state }`;
		part( 'h2' ).textContent = now.title;
		part( '.text' ).textContent = now.text;
		part( '.solve' ).hidden = ! now.url;
		part( '.solve' ).href = now.url || '#';
		part( '.solve' ).textContent = now.button;
		part( '.note' ).hidden = ! now.note;
		part( '.note' ).textContent = now.note;
		part( 'h2' ).focus();
	};
	part( '.again' ).addEventListener( 'click', () => ask( 'look' ) );
	part( '.clear' ).addEventListener( 'click', () => ask( 'one' ) );
	document.body.append( host );
	const names = { '-look': 'look', '-one': 'one', '-all': 'all' };
	// On a phone the first touch on the name opens the menu, as WordPress does with its own.
	Object.keys( names ).forEach( ( name ) => {
		const link = items( name ) || document.querySelector( `#wp-admin-bar-openplug-cache${ name } a` );
		if ( link ) {
			link.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				document.querySelectorAll( '#wpadminbar .hover' ).forEach( ( open ) => open.classList.remove( 'hover' ) );
				ask( names[ name ] );
			} );
		}
	} );
	items( '' ).addEventListener( 'click', ( event ) => {
		if ( ! matchMedia( '(max-width: 782px), (hover: none)' ).matches ) {
			event.preventDefault();
			ask( 'look' );
		}
	} );
} )();
