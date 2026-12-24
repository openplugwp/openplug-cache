<?php
/**
 * Serves and stores the copies. Runs before WordPress: until the page is printed, only PHP functions here.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Folder of the cache.
 *
 * @return string
 */
function folder() {
	return WP_CONTENT_DIR . '/cache/openplug-cache';
}

/**
 * What setup.php has written: the version, and the settings of each site by host and path.
 *
 * @return array|null
 */
function engine_config() {
	$file = folder() . '/config.php';
	$data = is_readable( $file ) ? include $file : null;
	return is_array( $data ) && isset( $data['sites'] ) ? $data : null;
}

/**
 * Settings of the site the request is for. In a network, the one with the longest path.
 *
 * @return array|null
 */
function request_config() {
	$config = engine_config();
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- WordPress is not loaded; only compared.
	// Only the addresses of this site: a made-up Host header must not fill the disk.
	$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( $_SERVER['HTTP_HOST'] ) : '';
	if ( ! $config || empty( $config['sites'][ $host ] ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return null;
	}
	$path  = explode( '?', $_SERVER['REQUEST_URI'], 2 )[0] . '/';
	$found = null;
	$long  = 0;
	// phpcs:enable
	foreach ( $config['sites'][ $host ] as $start => $site ) {
		if ( strlen( $start ) > $long && 0 === strpos( $path, $start ) ) {
			$found = $site;
			$long  = strlen( $start );
		}
	}
	return $found;
}

/**
 * Whether a text matches one of the patterns, where * stands for anything.
 *
 * @param string   $text     Text.
 * @param string[] $patterns Patterns.
 * @return bool
 */
function matches( $text, array $patterns ) {
	foreach ( $patterns as $pattern ) {
		if ( '' !== $pattern && preg_match( '~^' . str_replace( '\*', '.*', preg_quote( $pattern, '~' ) ) . '$~i', $text ) ) {
			return true;
		}
	}
	return false;
}

/**
 * File that holds the copy of an address.
 *
 * @param string $host Host, as in the request.
 * @param string $path Path, without query.
 * @param string $kind How the page is reached: '' for HTTP, or what scheme() says.
 * @return string|null Null when the address cannot be a safe file name.
 */
function copy_file( $host, $path, $kind = '' ) {
	$host = strtolower( $host );
	if ( strlen( $path ) > 500 || ! preg_match( '~^[a-z0-9.\-]+(:\d+)?$~D', $host ) || ! preg_match( '~^/[A-Za-z0-9/_.\~%\-]*$~D', $path ) || preg_match( '~\.\.|//|/\.(?:/|$)~', $path ) ) {
		return null;
	}
	// "%61bout" is "about": one page would fill the disk with its many names.
	if ( preg_match( '~%(?:[01][0-9a-f]|2[def]|3[0-9]|[46][1-9a-f]|[57][0-9a]|5[cf]|7[ef])~i', $path ) ) {
		return null;
	}
	$path = preg_replace_callback(
		'~%[0-9A-F]{2}~i',
		function ( $code ) {
			return strtolower( $code[0] );
		},
		$path
	);
	foreach ( explode( '/', $path ) as $part ) {
		if ( strlen( $part ) > 200 ) {
			return null;
		}
	}
	// "/about" and "/about/" are different addresses: WordPress redirects one to the other.
	$name = '/' === substr( $path, -1 ) ? 'index' : 'index-file';
	return folder() . '/pages/' . str_replace( ':', '_', $host ) . rtrim( $path, '/' ) . '/' . $name . $kind . '.html';
}

/**
 * How the visitor reached the page. What a proxy says has its own copies, because anybody can say it.
 *
 * @return string '-https', '-proxy' or '' for HTTP.
 */
function scheme() {
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- WordPress is not loaded; only compared.
	// The same test as is_ssl().
	if ( isset( $_SERVER['HTTPS'] ) ? in_array( strtolower( $_SERVER['HTTPS'] ), array( 'on', '1' ), true ) : ( isset( $_SERVER['SERVER_PORT'] ) && '443' === (string) $_SERVER['SERVER_PORT'] ) ) {
		return '-https';
	}
	foreach ( array( 'X_FORWARDED_PROTO', 'X_FORWARDED_SCHEME', 'X_FORWARDED_SSL', 'X_FORWARDED_PORT', 'CF_VISITOR', 'FRONT_END_HTTPS', 'CLOUDFRONT_FORWARDED_PROTO' ) as $name ) {
		if ( isset( $_SERVER[ 'HTTP_' . $name ] ) && preg_match( '~https|^(?:on|1|443)$~i', $_SERVER[ 'HTTP_' . $name ] ) ) {
			return '-proxy';
		}
	}
	// phpcs:enable
	return '';
}

/**
 * File for the current request, or null when it must not be cached.
 *
 * @param array  $config Engine settings.
 * @param string $why    Becomes the reason when it must not: see reason_text().
 * @return string|null
 */
function request_file( array $config, &$why = '' ) {
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- WordPress is not loaded; copy_file() accepts only safe characters.
	$why = 'request';
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || ! in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true ) ) {
		return null;
	}
	foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_DIGEST' ) as $name ) {
		if ( ! empty( $_SERVER[ $name ] ) ) {
			$why = 'auth';
			return null;
		}
	}
	// A theme may answer a script with a piece of the page.
	if ( isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) && 'xmlhttprequest' === strtolower( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) {
		return null;
	}
	// Who asks for something else than HTML, as assistants that read Markdown do, may get it at the same address.
	if ( isset( $_SERVER['HTTP_ACCEPT'] ) && preg_match( '~\btext/(?!html|\*)|\bapplication/(?!xhtml|xml|signed-exchange|\*)~i', $_SERVER['HTTP_ACCEPT'] ) ) {
		return null;
	}
	foreach ( array( 'DOING_CRON', 'DOING_AJAX', 'WP_ADMIN', 'XMLRPC_REQUEST', 'REST_REQUEST', 'WP_INSTALLING' ) as $constant ) {
		if ( defined( $constant ) && constant( $constant ) ) {
			return null;
		}
	}
	foreach ( array_keys( $_COOKIE ) as $cookie ) {
		if ( matches( (string) $cookie, $config['cookies'] ) ) {
			return null;
		}
	}
	list( $path, $query ) = array_pad( explode( '?', $_SERVER['REQUEST_URI'], 2 ), 2, '' );
	if ( preg_match( '~/(?:wp-admin|wp-json|wp-login\.php|wp-cron\.php|xmlrpc\.php)|\.(?:php|xml|xsl|txt|json)$|/feed/?$~i', $path ) ) {
		$why = 'system';
		return null;
	}
	// People write "/members" and "/caffè/": the request says "/members/" and "/caff%C3%A8/".
	foreach ( array_unique( array( $path, rtrim( $path, '/' ), rawurldecode( $path ), rtrim( rawurldecode( $path ), '/' ) ) ) as $form ) {
		foreach ( $config['skip'] as $pattern ) {
			if ( matches( $form, array( $pattern ) ) ) {
				$why = 'skip:' . $pattern;
				return null;
			}
		}
	}
	if ( '' !== $query ) {
		parse_str( $query, $arguments );
		foreach ( array_keys( $arguments ) as $argument ) {
			if ( ! matches( (string) $argument, $config['ignore'] ) ) {
				$why = 'query:' . $argument;
				return null;
			}
		}
	}
	$file = copy_file( $_SERVER['HTTP_HOST'], $path, scheme() );
	$why  = null === $file ? 'odd' : '';
	return $file;
	// phpcs:enable
}

/**
 * Whether it is our own check that asks, which is told why a page has no copy. Nobody else is.
 *
 * @param array $config Engine settings.
 * @return bool
 */
function is_asking( array $config ) {
	$given = isset( $_SERVER['HTTP_X_OPSPEED_ASK'] ) ? explode( '.', (string) $_SERVER['HTTP_X_OPSPEED_ASK'], 2 ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared.
	return 2 === count( $given ) && ! empty( $config['key'] ) && ctype_digit( $given[0] ) && abs( time() - (int) $given[0] ) < 120 && hash_equals( hash_hmac( 'sha256', $given[0], $config['key'] ), $given[1] );
}

/**
 * Tells our own check why this page has no copy.
 *
 * @param string $why    Reason: see reason_text().
 * @param array  $config Engine settings.
 */
function say_why( $why, array $config ) {
	if ( '' !== $why && is_asking( $config ) && ! headers_sent() ) {
		header( 'X-OPSpeed-Why: ' . rawurlencode( substr( $why, 0, 150 ) ) );
	}
}

/**
 * Whether the visitor has answered a cookie banner, chosen a country or a currency, or has a list of products of their own:
 * seen lately, wished for, compared. Some plugins print the page accordingly: it is right for this visitor, and must not
 * become the copy of everybody. The answer to OPConsent stays in the browser and never changes the page.
 *
 * @return bool
 */
function has_answered() {
	foreach ( array_keys( $_COOKIE ) as $name ) {
		if ( 0 !== strpos( (string) $name, 'openplug_consent' ) && preg_match( '~consent|gdpr|cookie[-_]?(?:notice|law|policy|accept|bar|script)|_iub_cs|cmplz|borlabs|tarteaucitron|optanon|currency|country|recently[-_]?viewed|wish[-_]?list|wcwl|compare~i', (string) $name ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Hides the parameters that don't count, so that they don't end up in the copy everybody gets.
 */
function forget_query() {
	// phpcs:disable WordPress.Security -- WordPress is not loaded; nothing is printed.
	if ( false === strpos( $_SERVER['REQUEST_URI'], '?' ) ) {
		return;
	}
	list( $path, $query )    = explode( '?', $_SERVER['REQUEST_URI'], 2 );
	$_SERVER['REQUEST_URI']  = $path;
	$_SERVER['QUERY_STRING'] = '';
	$_REQUEST                = array_diff_key( $_REQUEST, $_GET );
	$_GET                    = array();
	if ( '' === $query || ! function_exists( 'add_filter' ) ) {
		return;
	}
	$host = preg_replace( '~:\d+$~', '', strtolower( $_SERVER['HTTP_HOST'] ) );
	// phpcs:enable
	// A redirect on this site takes them along: statistics need them on the page where the visitor lands.
	add_filter(
		'wp_redirect',
		function ( $to ) use ( $query, $host ) {
			if ( ! is_string( $to ) || '' === $to || false !== strpos( $to, '?' ) || ! in_array( strtolower( (string) wp_parse_url( $to, PHP_URL_HOST ) ), array( '', $host ), true ) ) {
				return $to;
			}
			$parts = explode( '#', $to, 2 );
			return $parts[0] . '?' . $query . ( isset( $parts[1] ) ? '#' . $parts[1] : '' );
		},
		PHP_INT_MAX
	);
}

/**
 * Sends the copy if there is one, otherwise gets ready to store it.
 */
function run() {
	defined( 'OPENPLUG_CACHE_RUN' ) || define( 'OPENPLUG_CACHE_RUN', true );
	$config = PHP_SAPI === 'cli' || headers_sent() ? null : request_config();
	if ( ! $config ) {
		return;
	}
	$file = request_file( $config, $why );
	if ( null === $file ) {
		header( 'X-OPSpeed: skip' );
		say_why( $why, $config );
		return;
	}
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Files that parallel requests may be changing.
	$now  = time();
	$copy = is_file( $file . '.json' ) ? json_decode( (string) @file_get_contents( $file . '.json' ), true ) : null;
	// WordPress does its planned work, such as publishing a post on time, when somebody visits. A copy doesn't wake it: every ten minutes, one visit does.
	$cron = folder() . '/cron';
	$wake = ! is_asking( $config ) && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ( ! is_file( $cron ) || filemtime( $cron ) < $now - 600 );
	if ( $copy && ! $wake && ( $copy['until'] > $now || ( $copy['until'] > $now - 300 && ! first_in_line( $file, $now ) ) ) ) {
		serve( $file, $copy, $config['type'] );
	}
	@touch( $cron );
	// phpcs:enable
	header( 'X-OPSpeed: miss' );
	forget_query();
	$started = microtime( true );
	ob_start(
		function ( $html, $phase ) use ( $file, $started, $config ) {
			// Only a page delivered in one piece can be stored.
			if ( ( PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL ) !== ( $phase & ( PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL ) ) ) {
				say_why( 'pieces', $config );
			} elseif ( 'GET' === $_SERVER['REQUEST_METHOD'] ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$why = why_not( $html, $config );
				if ( '' === $why && has_answered() ) {
					return $html; // Only this visitor's: the copy that may be there is still good for everybody.
				}
				if ( '' === $why ) {
					$why = store( $file, $html, $started, $config );
				} else {
					delete_copy( $file );
				}
				say_why( $why, $config );
			}
			return $html;
		}
	);
}

/**
 * Whether this visitor is the one who makes the new copy, while the others still get the old one.
 *
 * @param string $file File.
 * @param int    $now  Time.
 * @return bool
 */
function first_in_line( $file, $now ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	if ( is_file( $file . '.lock' ) && @filemtime( $file . '.lock' ) > $now - 30 ) {
		return false;
	}
	@touch( $file . '.lock' );
	// phpcs:enable
	return true;
}

/**
 * Sends a copy and stops. If it has just been cleared, goes on without it.
 *
 * @param string $file File.
 * @param array  $copy What is known about it: until, headers.
 * @param string $type Content type.
 */
function serve( $file, array $copy, $type ) {
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- WordPress is not loaded.
	$again  = (bool) ini_get( 'zlib.output_compression' ); // PHP compresses by itself.
	$handle = ! $again && isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) && false !== strpos( $_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip' ) ? @fopen( $file . '.gz', 'rb' ) : false;
	$zip    = (bool) $handle;
	$handle = $handle ? $handle : @fopen( $file, 'rb' );
	if ( ! $handle ) {
		return;
	}
	$about = fstat( $handle );
	$made  = $about['mtime'];
	foreach ( $copy['headers'] as $header ) {
		header( $header, false );
	}
	header( 'X-OPSpeed: hit' );
	header( 'Content-Type: ' . $type );
	header( 'Cache-Control: no-cache, must-revalidate' );
	header( 'Vary: Accept-Encoding, Cookie' );
	header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $made ) . ' GMT' );
	if ( isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) && strtotime( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) >= $made ) {
		http_response_code( 304 );
		exit;
	}
	if ( $zip ) {
		header( 'Content-Encoding: gzip' );
	}
	if ( ! $again ) {
		header( 'Content-Length: ' . $about['size'] );
	}
	if ( 'HEAD' !== $_SERVER['REQUEST_METHOD'] ) {
		fpassthru( $handle );
	}
	// phpcs:enable
	exit;
}

/**
 * Why a finished page can't be shown to everybody.
 *
 * @param string $html   Page.
 * @param array  $config Engine settings.
 * @return string Empty when it can. Otherwise a reason, with a detail after a colon: see reason_text().
 */
function why_not( $html, array $config ) {
	// Without the plugin at work nobody would clear the copy.
	if ( ! function_exists( __NAMESPACE__ . '\\settings' ) || ! did_action( 'template_redirect' ) || get_current_blog_id() !== $config['id'] ) {
		return 'unfinished';
	}
	if ( 200 !== http_response_code() || is_404() ) {
		return 'status:' . ( is_404() ? 404 : http_response_code() );
	}
	if ( strlen( $html ) < 255 || false === stripos( $html, '</html>' ) ) {
		return 'unfinished';
	}
	if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
		return function_exists( 'is_cart' ) && function_exists( 'is_checkout' ) && function_exists( 'is_account_page' ) && ( is_cart() || is_checkout() || is_account_page() ) ? 'shop' : 'plugin';
	}
	if ( is_user_logged_in() || is_preview() || is_feed() || is_embed() || is_customize_preview() || wp_is_recovery_mode() ) {
		return 'request';
	}
	if ( is_search() ) {
		return 'search';
	}
	if ( is_singular() && '' !== (string) get_post_field( 'post_password', get_queried_object_id() ) ) {
		return 'password';
	}
	if ( ! at_its_address() ) {
		return 'odd';
	}
	// A session, or a nonce that is not the one of every visitor: something on the page may be personal.
	if ( function_exists( 'session_id' ) && '' !== (string) session_id() ) {
		return 'session';
	}
	if ( nonce_limit() <= time() ) {
		return 'nonce';
	}
	foreach ( headers_list() as $header ) {
		if ( preg_match( '~^Set-Cookie:\s*([^=;\s]+)~i', $header, $match ) ) {
			return 'cookie:' . $match[1];
		}
		if ( preg_match( '~^(?:Set-Cookie:|(?:Cache-Control|Pragma):.*(?:no-store|no-cache|private|max-age=0)|Content-Type:(?!\s*text/html)|Vary:.*(?:\*|User-Agent|Accept(?!-Encoding)|Cookie)|Content-Security-Policy.*\'nonce-)~i', $header ) ) {
			return 'private:' . strtok( $header, ':' );
		}
	}

	/**
	 * Filters whether the current page may be stored.
	 *
	 * @param bool $store Whether to store it.
	 */
	return apply_filters( 'openplug_cache_store', true ) ? '' : 'plugin';
}

/**
 * Whether the page was asked by its real address. WordPress shows "/about/" at "/ABOUT/" and "/~about/" too: copies of those would never be cleared.
 *
 * @return bool
 */
function at_its_address() {
	$object = get_queried_object();
	$link   = $object instanceof \WP_Post ? get_permalink( $object ) : ( $object instanceof \WP_Term ? get_term_link( $object ) : '' );
	if ( ! is_string( $link ) || '' === $link || false !== strpos( $link, '?' ) || host_of( $link ) !== strtolower( $_SERVER['HTTP_HOST'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return true;
	}
	$asked = explode( '?', $_SERVER['REQUEST_URI'], 2 )[0]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$real  = rtrim( (string) wp_parse_url( $link, PHP_URL_PATH ), '/' );
	return 0 === strpos( rawurldecode( $asked ) . '/', rawurldecode( $real ) . '/' );
}

/**
 * Until when the nonces printed on this page are good.
 *
 * @param int|null $limit A new limit, from on_nonce().
 * @return int
 */
function nonce_limit( $limit = null ) {
	static $lowest = PHP_INT_MAX;
	if ( null !== $limit ) {
		$lowest = min( $lowest, $limit );
	}
	return $lowest;
}

/**
 * Notes that a nonce for visitors is being made: the copy must expire before it, with time left to fill in a form.
 *
 * @param int|string $user   0, or what a plugin puts in its place.
 * @param string|int $action Action.
 * @return int|string
 */
function on_nonce( $user, $action = -1 ) {
	$half = max( 1, apply_filters( 'nonce_life', DAY_IN_SECONDS, $action ) / 2 ); // phpcs:ignore WordPress.NamingConventions -- WordPress filter.
	nonce_limit( $user ? 0 : (int) ( ( ceil( time() / $half ) + 1 ) * $half - min( HOUR_IN_SECONDS, $half / 2 ) ) );
	return $user;
}

/**
 * Headers of the page that visitors need with the copy too.
 *
 * @return string[]
 */
function kept_headers() {
	return array_values( preg_grep( '~^(?:Content-Security-Policy|Content-Security-Policy-Report-Only|X-Frame-Options|X-Content-Type-Options|X-XSS-Protection|Referrer-Policy|Permissions-Policy|Strict-Transport-Security|Cross-Origin-[a-z]+-Policy|Reporting-Endpoints|Report-To|X-Robots-Tag|Content-Language|Link):~i', headers_list() ) );
}

/**
 * Writes a file in one move: who reads it finds the old one or the new one, never a half.
 *
 * @param string $name    File.
 * @param string $content Content.
 * @return bool
 */
function write_file( $name, $content ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Fast writes, possibly from parallel requests; failures show on the settings page.
	$temporary = $name . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
	if ( strlen( $content ) === @file_put_contents( $temporary, $content ) && @rename( $temporary, $name ) ) {
		return true;
	}
	is_file( $temporary ) && @unlink( $temporary );
	return false;
	// phpcs:enable
}

/**
 * Whether the cache was cleared after a moment.
 *
 * @param float $moment Moment, with its fractions.
 * @return bool
 */
function cleared_after( $moment ) {
	$file = folder() . '/cleared';
	return is_file( $file ) && (float) file_get_contents( $file ) >= $moment; // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/**
 * Deletes a copy with all its files.
 *
 * @param string $file File.
 */
function delete_copy( $file ) {
	foreach ( array( '.json', '.gz', '' ) as $end ) {
		is_file( $file . $end ) && @unlink( $file . $end ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	}
}

/**
 * Writes a copy, plain and compressed, with what is known about it.
 *
 * @param string $file    File.
 * @param string $html    Page.
 * @param float  $started When this page was requested.
 * @param array  $config  Engine settings.
 * @return string Empty when it is there, otherwise the reason: see reason_text().
 */
function store( $file, $html, $started, array $config ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Fast writes, possibly from parallel requests.
	$size = folder() . '/size';
	if ( cleared_after( $started ) ) {
		return 'changed'; // Something changed while the page was being made.
	}
	if ( is_file( $size ) && filesize( $size ) * 4096 >= $config['space'] ) {
		return 'full';
	}
	clearstatcache();
	if ( ! is_dir( folder() ) ) {
		return 'changed'; // The cache was turned off while the page was being made.
	}
	if ( ! is_dir( dirname( $file ) ) && ! @mkdir( dirname( $file ), 0755, true ) && ! is_dir( dirname( $file ) ) ) {
		return 'write';
	}
	$html .= "\n<!-- OPSpeed " . gmdate( 'Y-m-d H:i:s' ) . ' UTC -->';
	$zip   = function_exists( 'gzencode' ) ? (string) gzencode( $html, 6 ) : '';
	$about = wp_json_encode(
		array(
			'until'   => min( time() + $config['life'], nonce_limit() ),
			'headers' => kept_headers(),
		)
	);
	$done  = ( '' === $zip || write_file( $file . '.gz', $zip ) ) && write_file( $file, $html ) && $about && write_file( $file . '.json', $about );
	if ( ! $done || cleared_after( $started ) ) {
		delete_copy( $file );
		return $done ? 'changed' : 'write';
	}
	// One byte for each 4 KB on disk: adding to a file is safe with parallel requests, and its length is the count.
	@file_put_contents( $size, str_repeat( '.', (int) ( ceil( strlen( $html ) / 4096 ) + ceil( strlen( $zip ) / 4096 ) + 1 ) ), FILE_APPEND );
	// phpcs:enable
	return '';
}
