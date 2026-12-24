( ( pattern, settings ) => {
	// Holds the files of chats, ads and statistics until the visitor moves. A script without an address does nothing; when
	// it gets one, it loads. Who set the address before us, such as a cookie banner, still has the last word.
	const { prototype } = HTMLScriptElement;
	const own = Object.getOwnPropertyDescriptor( prototype, 'src' );
	const { setAttribute } = prototype;
	const held = new Map();
	let started = false;
	const waits = ( script, value ) => {
		const address = String( value );
		if ( started || ! pattern.test( address ) || settings.leave.some( ( piece ) => address.toLowerCase().includes( piece ) ) ) {
			held.delete( script );
			return false;
		}
		held.set( script, value );
		return true;
	};
	Object.defineProperty( prototype, 'src', {
		configurable: true,
		enumerable: true,
		get() {
			return held.has( this ) ? String( held.get( this ) ) : own.get.call( this );
		},
		set( value ) {
			if ( ! waits( this, value ) ) {
				own.set.call( this, value );
			}
		},
	} );
	prototype.setAttribute = function ( name, value ) {
		if ( String( name ).toLowerCase() !== 'src' || ! waits( this, value ) ) {
			setAttribute.call( this, name, value );
		}
	};

	// Those that were in the page as tags. They run in their order.
	const runTags = () => document.querySelectorAll( 'script[type="text/openplug-late"]' ).forEach( ( old ) => {
		const script = document.createElement( 'script' );
		for ( const { name, value } of old.attributes ) {
			if ( name !== 'type' && name !== 'data-openplug-type' && name !== 'src' ) {
				script.setAttribute( name, value );
			}
		}
		if ( old.dataset.openplugType ) {
			script.type = old.dataset.openplugType;
		}
		script.nonce = old.nonce;
		script.async = old.hasAttribute( 'async' );
		script.src = old.getAttribute( 'src' );
		old.replaceWith( script );
	} );

	const moves = [ 'pointerdown', 'pointermove', 'touchstart', 'wheel', 'scroll', 'keydown', 'click' ];
	const start = () => {
		if ( started ) {
			return;
		}
		started = true;
		moves.forEach( ( move ) => removeEventListener( move, start, true ) );
		runTags();
		held.forEach( ( value, script ) => own.set.call( script, value ) );
		held.clear();
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', runTags ); // The rest of the page was still coming.
		}
	};
	if ( settings.never ) {
		return;
	}
	moves.forEach( ( move ) => addEventListener( move, start, { capture: true, passive: true } ) );
	const count = () => setTimeout( start, 10000 );
	addEventListener( 'load', () => {
		if ( document.prerendering ) {
			document.addEventListener( 'prerenderingchange', count, { once: true } );
		} else {
			count();
		}
	} );
} )
