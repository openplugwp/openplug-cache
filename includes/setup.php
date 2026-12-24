<?php
/**
 * Installs and removes what the cache needs outside the plugin folder.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

const MARK = '// OPSpeed';

add_action( 'init', __NAMESPACE__ . '\\heal' );
add_action( 'update_option_openplug_cache', __NAMESPACE__ . '\\on_settings_changed', 10, 2 );
foreach ( array( 'add_option_openplug_cache', 'delete_option_openplug_cache', 'update_option_home', 'update_option_siteurl', 'update_option_blog_charset' ) as $openplug_cache_hook ) {
	add_action( $openplug_cache_hook, __NAMESPACE__ . '\\apply_settings', 10, 0 );
}
// A site of a network that is closed must not go on from its copies.
foreach ( array( 'archive_blog', 'make_spam_blog', 'make_delete_blog', 'wp_uninitialize_site' ) as $openplug_cache_hook ) {
	add_action( $openplug_cache_hook, __NAMESPACE__ . '\\forget_site' );
}
unset( $openplug_cache_hook );

/**
 * Path of the drop-in.
 *
 * @return string
 */
function dropin() {
	return WP_CONTENT_DIR . '/advanced-cache.php';
}

/**
 * Tells PHP to forget the old version of a file.
 *
 * @param string $file File.
 */
function reread( $file ) {
	function_exists( 'opcache_invalidate' ) && @opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}

/**
 * Whether the drop-in is ours.
 *
 * @return bool|null Null when there is none.
 */
function dropin_is_ours() {
	return is_file( dropin() ) ? false !== strpos( (string) file_get_contents( dropin() ), 'OPSpeed drop-in' ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/**
 * Brings files in line with the settings, unless only the first steps have moved on.
 *
 * @param mixed $old Settings before.
 * @param mixed $new Settings now.
 */
function on_settings_changed( $old, $new ) {
	$steps = array_flip( array( '_setup', '_draft' ) );
	if ( array_diff_key( (array) $old, $steps ) !== array_diff_key( (array) $new, $steps ) ) {
		apply_settings();
	}
}

/**
 * Brings files in line with the settings.
 */
function apply_settings() {
	browser_rules( (bool) settings()->get( 'browser' ) );
	// The drop-in of another cache would start working with our line in wp-config.php: stay out of its way.
	if ( ! settings()->get( 'on' ) || false === dropin_is_ours() ) {
		forget_site();
		return;
	}
	write_config();
	write_file( dropin(), str_replace( '__ENGINE__', addcslashes( wp_normalize_path( __DIR__ . '/engine.php' ), "'\\" ), file_get_contents( dirname( __DIR__ ) . '/dropin/advanced-cache.php' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	reread( dropin() );
	set_constant( true );
	if ( ! wp_next_scheduled( 'openplug_cache_tidy' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'openplug_cache_tidy' );
	}
	purge_all();
	// Soon after, somebody looks whether it really works: see check.php.
	if ( ! wp_next_scheduled( 'openplug_cache_check' ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'openplug_cache_check' );
	}
}

/**
 * Puts back what is missing: after an update, a move to another server, or a cleaning of wp-content/cache.
 *
 * @param bool $now Whether to try at once. Otherwise, at most every five minutes.
 */
function heal( $now = false ) {
	if ( ! settings()->get( 'on' ) || ( ! $now && PHP_SAPI === 'cli' ) ) {
		return; // From the command line, the files could end up belonging to another user.
	}
	$config = engine_config();
	$host   = host_of( home() );
	$path   = trailingslashit( (string) wp_parse_url( home(), PHP_URL_PATH ) );
	if ( defined( 'OPENPLUG_CACHE_RUN' ) && $config && VERSION === $config['version'] && isset( $config['sites'][ $host ][ $path ] ) && get_current_blog_id() === $config['sites'][ $host ][ $path ]['id'] && isset( $config['sites'][ $host ][ $path ]['key'] ) && ask_key() === $config['sites'][ $host ][ $path ]['key'] ) {
		return;
	}
	if ( ! $now && get_transient( 'openplug_cache_heal' ) ) {
		return;
	}
	set_transient( 'openplug_cache_heal', 1, 5 * MINUTE_IN_SECONDS );
	apply_settings();
}

/**
 * Address of the site as it is saved. Plugins and themes with more languages change home_url() from one visit to the next.
 *
 * @return string
 */
function home() {
	return (string) get_option( 'home' );
}

/**
 * Host of an address, as browsers send it.
 *
 * @param string $url Address.
 * @return string
 */
function host_of( $url ) {
	$part = wp_parse_url( $url );
	return strtolower( ( isset( $part['host'] ) ? $part['host'] : '' ) . ( isset( $part['port'] ) ? ':' . $part['port'] : '' ) );
}

/**
 * Settings of this site for the engine.
 *
 * @return array
 */
function site_config() {
	$skip = array();
	foreach ( (array) settings()->get( 'skip_urls' ) as $line ) {
		// Also written in full, or without the first slash.
		$line   = preg_replace( '~^https?://[^/]*~i', '', $line );
		$skip[] = preg_match( '~^[/*]~', $line ) ? $line : '/' . $line;
	}
	$cookies = array_merge(
		// People who are logged in, have commented, typed a page password, filled a cart, chose a currency, or are repairing the site.
		array( 'wordpress_logged_in_*', 'wordpress_sec_*', 'wordpress_rec_*', 'comment_author_*', 'wp-postpass_*', 'woocommerce_items_in_cart', 'wp_woocommerce_session_*', 'edd_items_in_cart', '*currency*' ),
		array_filter( array( defined( 'LOGGED_IN_COOKIE' ) ? LOGGED_IN_COOKIE : '', defined( 'AUTH_COOKIE' ) ? AUTH_COOKIE : '', defined( 'SECURE_AUTH_COOKIE' ) ? SECURE_AUTH_COOKIE : '' ) ),
		(array) settings()->get( 'skip_cookies' )
	);
	$config  = array(
		'on'      => true,
		'life'    => max( 1, (int) settings()->get( 'hours' ) ) * HOUR_IN_SECONDS,
		'space'   => 2 * GB_IN_BYTES,
		'hosts'   => array_values( array_unique( array( host_of( home() ), host_of( (string) get_option( 'siteurl' ) ) ) ) ),
		'type'    => 'text/html; charset=' . get_option( 'blog_charset' ),
		'skip'    => $skip,
		'ignore'  => (array) settings()->get( 'ignore_queries' ),
		'cookies' => str_replace( array( '.', ' ' ), '_', $cookies ), // As PHP does with their names.
	);

	/**
	 * Filters the settings of the engine.
	 *
	 * @param array $config Settings.
	 */
	return apply_filters( 'openplug_cache_config', $config );
}

/**
 * Secret that lets our own check, and nobody else, ask why a page has no copy.
 *
 * @return string
 */
function ask_key() {
	return wp_hash( 'openplug_cache_ask' );
}

/**
 * Writes the settings where the engine can read them without WordPress.
 */
function write_config() {
	$site = array(
		'id'  => get_current_blog_id(),
		'key' => ask_key(),
	) + site_config();
	$path = trailingslashit( (string) wp_parse_url( home(), PHP_URL_PATH ) );
	if ( ! wp_mkdir_p( folder() . '/pages' ) ) {
		return;
	}
	// The copies are for the engine: nobody needs to open them from here.
	write_file( folder() . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
	write_file( folder() . '/index.html', '' );
	change_sites(
		function ( $sites ) use ( $site, $path ) {
			foreach ( empty( $site['on'] ) ? array() : (array) $site['hosts'] as $host ) {
				$sites[ strtolower( $host ) ][ $path ] = $site;
			}
			return $sites;
		}
	);
}

/**
 * Changes the list of the sites in the file of the engine, one request at a time.
 *
 * @param callable|null $change Receives the sites without the current one, and returns them.
 * @param int           $id     Site to leave out.
 * @return int How many are left.
 */
function change_sites( $change = null, $id = 0 ) {
	$id = $id ? $id : get_current_blog_id();
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.PHP.DevelopmentFunctions
	$lock = @fopen( folder() . '/config.lock', 'c' );
	$lock && flock( $lock, LOCK_EX );
	$config = is_multisite() ? engine_config() : null;
	$sites  = array();
	foreach ( $config ? $config['sites'] : array() as $host => $paths ) {
		foreach ( $paths as $path => $site ) {
			if ( $site['id'] !== $id ) {
				$sites[ $host ][ $path ] = $site;
			}
		}
	}
	$sites = $change ? $change( $sites ) : $sites;
	$file  = folder() . '/config.php';
	write_file( $file, "<?php\ndefined( 'ABSPATH' ) || exit;\nreturn " . var_export( array( 'version' => VERSION, 'sites' => $sites ), true ) . ";\n" );
	reread( $file );
	$lock && fclose( $lock );
	// phpcs:enable
	return count( $sites );
}

/**
 * Takes a site out of the cache. With the last one, everything goes.
 *
 * @param int|\WP_Site $site Site, the current one if missing.
 */
function forget_site( $site = 0 ) {
	$id = $site instanceof \WP_Site ? (int) $site->blog_id : (int) $site;
	if ( ! $id || get_current_blog_id() === $id ) {
		forget_plans();
	}
	if ( is_multisite() && is_dir( folder() ) ) {
		mark_cleared();
		foreach ( places( $id ) as $place ) {
			delete_tree( $place );
		}
		if ( change_sites( null, $id ) ) {
			return;
		}
	}
	if ( is_multisite() || ! $id ) {
		remove_files();
	}
}

/**
 * Path of wp-config.php, which may sit one folder up.
 *
 * @return string
 */
function wp_config() {
	return is_file( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
}

/**
 * Adds or removes our WP_CACHE line in wp-config.php. Lines written by others stay.
 *
 * @param bool $on Whether the cache is on.
 */
function set_constant( $on ) {
	$file = wp_config();
	// phpcs:disable WordPress.WP.AlternativeFunctions
	if ( ! is_readable( $file ) || ! is_writable( $file ) ) {
		return;
	}
	$before = file_get_contents( $file );
	// phpcs:enable
	// If another cache has taken our place, it needs the line.
	$after = with_constant( (string) $before, $on, ! $on && false === dropin_is_ours() );
	if ( $after !== $before && strlen( $after ) > strlen( $before ) - 200 && replace_file( $file, $before, $after ) ) {
		reread( $file );
	}
}

/**
 * The text of wp-config.php with our line, or without. When in doubt it stays as it is, and the settings page asks to add the line by hand.
 *
 * @param string $text Text.
 * @param bool   $on   Whether the line is needed.
 * @param bool   $give Whether to leave it to another cache.
 * @return string
 */
function with_constant( $text, $on, $give = false ) {
	$text = (string) preg_replace( '~^[ \t]*define\(\s*\'WP_CACHE\',\s*true\s*\);\s*' . preg_quote( MARK, '~' ) . "[ \t]*\r?\n~m", $give ? "define( 'WP_CACHE', true );\n" : '', $text );
	$text = str_replace( MARK . ' off: ', '', $text );
	if ( ! $on || preg_match( '~define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*(?:true|1)\s*\)~i', without_comments( $text ) ) ) {
		return $text;
	}
	// A line that turns it off is kept aside, and comes back when we leave.
	$new = preg_replace( '~^[ \t]*define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*false\s*\)\s*;[ \t]*(?://[^\n?]*)?\r?$~mi', MARK . ' off: $0', $text );
	if ( preg_match( '~[\'"]WP_CACHE[\'"]|const\s+WP_CACHE\b~i', without_comments( (string) $new ) ) || preg_match( '~^\s*(?:<\?php\s+)?(?:declare\s*\(|namespace\s)~mi', (string) $new ) ) {
		return $text; // Written in a way we don't know, or with a first line that must stay the first.
	}
	$new = preg_replace( '~^(\xEF\xBB\xBF)?<\?php[^\n]*\n~', "$0define( 'WP_CACHE', true ); " . MARK . "\n", (string) $new, 1 );
	return is_string( $new ) && line_works( $new ) ? $new : $text;
}

/**
 * PHP code without its comments.
 *
 * @param string $text Code.
 * @return string
 */
function without_comments( $text ) {
	if ( ! function_exists( 'token_get_all' ) ) {
		return $text;
	}
	$code = '';
	foreach ( token_get_all( $text ) as $token ) {
		$code .= is_array( $token ) ? ( in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? ' ' : $token[1] ) : $token;
	}
	return $code;
}

/**
 * Whether PHP can read a text, and sees our line as code and not as part of something else.
 *
 * @param string $text Code.
 * @return bool
 */
function line_works( $text ) {
	if ( ! function_exists( 'token_get_all' ) ) {
		return (bool) preg_match( '~^<\?php[ \t]*\r?\n~', $text );
	}
	try {
		$tokens = token_get_all( $text, TOKEN_PARSE );
	} catch ( \Throwable $error ) {
		return false;
	}
	foreach ( $tokens as $token ) {
		if ( is_array( $token ) && T_COMMENT === $token[0] && MARK === trim( $token[1] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Replaces a file the site needs at every visit: nobody must find it empty or cut in half.
 *
 * @param string $file   File.
 * @param string $before Its text now.
 * @param string $after  Its new text.
 * @return bool
 */
function replace_file( $file, $before, $after ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	$file = (string) realpath( $file );
	// Next to it, with a name that cannot be guessed and that the server doesn't show.
	$new = preg_replace( '~(\.php)?$~D', '-' . bin2hex( random_bytes( 8 ) ) . '$1', $file, 1 );
	if ( @touch( $new ) ) {
		@chmod( $new, 0600 );
		$whole = strlen( $after ) === @file_put_contents( $new, $after );
		// With another owner, who runs the site could not change the file any more.
		if ( $whole && fileowner( $new ) === fileowner( $file ) && filegroup( $new ) === filegroup( $file ) && @chmod( $new, fileperms( $file ) & 0777 ) && @rename( $new, $file ) ) {
			return true;
		}
		@unlink( $new );
		if ( ! $whole ) {
			return false; // The disk is full: better not to touch anything.
		}
	}
	if ( strlen( $after ) === file_put_contents( $file, $after, LOCK_EX ) ) {
		return true;
	}
	file_put_contents( $file, $before, LOCK_EX );
	return false;
	// phpcs:enable
}

/**
 * Adds or removes the rules for browsers and compression on Apache and LiteSpeed.
 *
 * @param bool $on Whether to add them.
 */
function browser_rules( $on ) {
	if ( is_multisite() && ! is_main_site() ) {
		return; // One file for the whole network.
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$file = get_home_path() . '.htaccess';
	// phpcs:disable WordPress.WP.AlternativeFunctions
	if ( ! is_readable( $file ) || ! is_writable( $file ) ) {
		return;
	}
	$before = (string) file_get_contents( $file );
	// phpcs:enable
	$after = preg_replace( '~^# BEGIN OPSpeed\b.*?^# END OPSpeed[ \t]*(?:\r?\n|\z)~ms', '', $before );
	if ( ! is_string( $after ) ) {
		return;
	}
	if ( $on ) {
		$rules = array( '# BEGIN OPSpeed', '<IfModule mod_expires.c>', 'ExpiresActive On' );
		foreach ( array( 'text/css', 'text/javascript', 'application/javascript', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml', 'font/woff2' ) as $type ) {
			$rules[] = 'ExpiresByType ' . $type . ' "access plus 1 year"';
		}
		// The rule belongs to mod_filter: without it, Apache would answer every visit with an error.
		array_push( $rules, '</IfModule>', '<IfModule mod_deflate.c>', '<IfModule mod_filter.c>', 'AddOutputFilterByType DEFLATE text/html text/css text/javascript application/javascript application/json image/svg+xml', '</IfModule>', '</IfModule>', '# END OPSpeed', '' );
		$after .= ( '' === $after || "\n" === substr( $after, -1 ) ? '' : "\n" ) . implode( "\n", $rules );
	}
	if ( $after !== $before ) {
		replace_file( $file, $before, $after );
	}
}

/**
 * Whether our rules are in .htaccess.
 *
 * @return bool
 */
function has_browser_rules() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$file = get_home_path() . '.htaccess';
	return is_readable( $file ) && false !== strpos( (string) file_get_contents( $file ), '# BEGIN OPSpeed' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
}

/**
 * Forgets the planned work of this site.
 */
function forget_plans() {
	foreach ( array( 'tidy', 'preload', 'check' ) as $job ) {
		wp_clear_scheduled_hook( 'openplug_cache_' . $job );
	}
	delete_option( 'openplug_cache_queue' );
	// A visit that began while the cache was on must not put back the files that are going away.
	set_transient( 'openplug_cache_heal', 1, 5 * MINUTE_IN_SECONDS );
}

/**
 * Removes drop-in, constant and copies.
 */
function remove_files() {
	set_constant( false );
	if ( dropin_is_ours() ) {
		wp_delete_file( dropin() );
	}
	// First out of the way: a visit in progress could write in it while it is being emptied.
	$old = folder() . '-' . bin2hex( random_bytes( 6 ) );
	delete_tree( is_dir( folder() ) && @rename( folder(), $old ) ? $old : folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
	clearstatcache();
}

/**
 * Leaves the site as it was before the plugin. Keeps the settings.
 *
 * @param bool $network Whether the plugin goes away from every site of a network.
 */
function take_down( $network = false ) {
	browser_rules( false );
	if ( ! is_multisite() || ! $network ) {
		forget_job();
		forget_site();
		return;
	}
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $id ) {
		switch_to_blog( $id );
		forget_job();
		forget_plans();
		restore_current_blog();
	}
	remove_files();
}
