<?php
/**
 * "Is this page fast? And if not, why": opens a page as a visitor does, and says it in plain words.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_bar_menu', __NAMESPACE__ . '\\add_to_toolbar', 90 );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\toolbar_assets' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\toolbar_style' );
add_action( 'wp_ajax_openplug_cache_page', __NAMESPACE__ . '\\handle_page' );

/**
 * Header that lets our own check ask why a page has no copy. Good for two minutes.
 *
 * @return string
 */
function ask_token() {
	$now = (string) time();
	return $now . '.' . hash_hmac( 'sha256', $now, ask_key() );
}

/**
 * Opens a page of this site as a visitor, and measures how long it takes.
 *
 * @param string $url     Address.
 * @param int    $seconds How long to wait.
 * @return array What Visitor::open() gives, with seconds, state (hit, miss, skip, or empty when the cache is not there)
 *               and why.
 */
function visit( $url, $seconds = 15 ) {
	$ask = static function ( $arguments, $to ) {
		if ( Visitor::is_ours( $to ) ) {
			$arguments['headers'] = array( 'X-OPSpeed-Ask' => ask_token() ) + (array) $arguments['headers'];
		}
		return $arguments;
	};
	add_filter( 'http_request_args', $ask, 10, 2 );
	$started = microtime( true );
	$page    = Visitor::open( $url, $seconds );
	$took    = microtime( true ) - $started;
	remove_filter( 'http_request_args', $ask, 10 );
	$header = static function ( $name ) use ( $page ) {
		$value = isset( $page['headers'][ $name ] ) ? $page['headers'][ $name ] : '';
		return (string) ( is_array( $value ) ? end( $value ) : $value );
	};
	return $page + array(
		'seconds' => $took,
		'state'   => $header( 'x-opspeed' ),
		'why'     => clean_why( $header( 'x-opspeed-why' ) ),
		'made'    => (int) strtotime( $header( 'last-modified' ) ),
	);
}

/**
 * Reads a reason as it travels in the header.
 *
 * @param string $why Reason.
 * @return string
 */
function clean_why( $why ) {
	return sanitize_text_field( substr( rawurldecode( $why ), 0, 150 ) );
}

/**
 * The one in the middle: a visit slower than usual doesn't count.
 *
 * @param float[] $numbers Numbers.
 * @return float
 */
function middle( array $numbers ) {
	sort( $numbers );
	return $numbers ? (float) $numbers[ (int) floor( ( count( $numbers ) - 1 ) / 2 ) ] : 0.0;
}

/**
 * A time, as people say it.
 *
 * @param float $seconds Seconds.
 * @return string
 */
function in_seconds( $seconds ) {
	if ( $seconds < 0.01 ) {
		/* translators: %s: number of seconds, such as 0.01. */
		return sprintf( __( 'under %s s', 'openplug-cache' ), number_format_i18n( 0.01, 2 ) );
	}
	/* translators: %s: number of seconds, such as 0.84. "s" is the sign of seconds. */
	return sprintf( __( '%s s', 'openplug-cache' ), number_format_i18n( $seconds, $seconds < 10 ? 2 : 0 ) );
}

/**
 * Looks at one page: whether visitors get a copy, how long it takes, and why not.
 *
 * @param string $url    Address.
 * @param int    $visits How many visits to measure.
 * @return array url, state (hit: visitors get the copy; miss: made new each time; away: the cache is not at work
 *               there; problem), seconds, made (when the copy was made), why, page (the last visit) and html.
 */
function look_at( $url, $visits = 3 ) {
	$look  = array(
		'url'     => $url,
		'state'   => '',
		'seconds' => 0,
		'made'    => 0,
		'why'     => '',
		'page'    => array(),
	);
	$times = array();
	$why   = '';
	for ( $turn = 0; $turn < $visits + 2 && count( $times ) < $visits; $turn++ ) {
		$page = visit( $url, 10 );
		if ( '' !== $page['problem'] ) {
			$look['state'] = 'problem';
			$look['why']   = 'other' === $page['problem'] && (int) $page['status'] >= 300 ? 'status:' . $page['status'] : '';
			$look['page']  = $page;
			return $look;
		}
		$look['page'] = $page;
		if ( 'hit' === $page['state'] ) {
			// The visits that made the copy don't count: from now on, everybody gets it.
			$times         = 'hit' === $look['state'] ? $times : array();
			$look['state'] = 'hit';
			$look['made']  = $page['made'];
			$times[]       = $page['seconds'];
		} elseif ( 'hit' !== $look['state'] ) {
			$look['state'] = '' === $page['state'] ? 'away' : 'miss';
			$why           = $page['why'];
			if ( 'changed' === $why || ( 'miss' === $page['state'] && '' === $why ) ) {
				continue; // It has just made the copy: the next visit gets it.
			}
			$times[] = $page['seconds'];
		}
	}
	$look['seconds'] = $times ? middle( $times ) : $look['page']['seconds'];
	$look['why']     = 'hit' === $look['state'] ? '' : $why;
	return $look;
}

/**
 * Plugins, or the theme, whose code does something. Looks for two seconds at most, and only when somebody asks.
 *
 * @param string $pattern Expression.
 * @return string[] Names. Empty when nobody, or too many to be of help.
 */
function suspects( $pattern ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$places = array();
	$active = array_unique( array_merge( (array) get_option( 'active_plugins', array() ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array() ) );
	foreach ( $active as $plugin ) {
		if ( 0 !== strpos( $plugin, 'openplug-' ) && is_file( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			$path            = '.' === dirname( $plugin ) ? WP_PLUGIN_DIR . '/' . $plugin : WP_PLUGIN_DIR . '/' . dirname( $plugin );
			$places[ $path ] = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false )['Name'];
		}
	}
	foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $path ) {
		/* translators: %s: name of the theme. */
		$places[ $path ] = sprintf( __( 'the theme %s', 'openplug-cache' ), wp_get_theme( basename( $path ) )->get( 'Name' ) );
	}
	$found = array();
	$end   = microtime( true ) + 2;
	foreach ( $places as $path => $name ) {
		try {
			$files = is_file( $path ) ? array( new \SplFileInfo( $path ) ) : new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( microtime( true ) > $end ) {
					return array(); // Half a look could blame the wrong one.
				}
				if ( 'php' === strtolower( $file->getExtension() ) && $file->getSize() < MB_IN_BYTES && preg_match( $pattern, (string) file_get_contents( $file->getPathname() ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
					$found[] = $name;
					break;
				}
			}
		} catch ( \Exception $error ) {
			continue;
		}
	}
	return count( $found ) < 4 ? $found : array();
}

/**
 * Says in plain words why visitors don't get a copy of a page.
 *
 * @param string $why  Reason: a word, and a detail after a colon.
 * @param bool   $deep Whether to look for who causes it, which takes time.
 * @return array{0:string,1:string,2:string} What happens, address of the button and its words. The last two can be empty.
 */
function reason_text( $why, $deep = false ) {
	list( $code, $detail ) = array_pad( explode( ':', $why, 2 ), 2, '' );
	$settings              = array( page_url( 'settings' ) . '#openplug-group-advanced', __( 'Open the settings', 'openplug-cache' ) );
	$none                  = array( '', '' );
	$who                   = static function ( $pattern ) use ( $deep ) {
		$names = $deep ? suspects( $pattern ) : array();
		/* translators: %s: names of plugins. */
		return ' ' . ( $names ? sprintf( __( 'In its code this is done by: %s. Who makes it can tell you whether it is needed on every page.', 'openplug-cache' ), implode( ', ', $names ) ) : __( 'To find which plugin it is, turn them off one at a time on a test copy of your site.', 'openplug-cache' ) );
	};
	switch ( $code ) {
		case 'skip':
			/* translators: %s: address with asterisks, such as /members/*. */
			return array( sprintf( __( 'You asked never to keep this address: %s is in the settings.', 'openplug-cache' ), $detail ), $settings[0], __( 'Change it', 'openplug-cache' ) );
		case 'query':
			/* translators: %s: name of a parameter, such as color. */
			return array( sprintf( __( 'Its address has a part, “%s”, that can change the page. If it changes nothing, add it to the parameters to ignore.', 'openplug-cache' ), $detail ) ) + array( '', $settings[0], $settings[1] );
		case 'shop':
			return array_merge( array( __( 'It belongs to the cart, the checkout or the account, and is different for each person. It is right so.', 'openplug-cache' ) ), $none );
		case 'password':
			return array_merge( array( __( 'It asks for a password. It is right so: a copy would show it to everybody.', 'openplug-cache' ) ), $none );
		case 'search':
			return array_merge( array( __( 'It holds the results of a search, which are never the same.', 'openplug-cache' ) ), $none );
		case 'plugin':
			return array_merge( array( __( 'A plugin asks to make this page new each time.', 'openplug-cache' ) . $who( '~define\s*\(\s*[\'"]DONOTCACHEPAGE~' ) ), $none );
		case 'session':
			return array_merge( array( __( 'Something on your site opens a personal session for each visitor, so the page can’t be shared.', 'openplug-cache' ) . $who( '~\bsession_start\s*\(~' ) ), $none );
		case 'cookie':
			/* translators: %s: name of a cookie. */
			return array_merge( array( sprintf( __( 'It gives each visitor a cookie of their own (%s), so the page can’t be shared.', 'openplug-cache' ), $detail ) . $who( '~[\'"]' . preg_quote( $detail, '~' ) . '[\'"]~' ) ), $none );
		case 'nonce':
			return array_merge( array( __( 'It holds a security code made for one visitor only, so the page can’t be shared.', 'openplug-cache' ) ), $none );
		case 'private':
			/* translators: %s: name of a header, such as Cache-Control. */
			return array_merge( array( sprintf( __( 'Your site itself says that this page changes from one visitor to the next, in its “%s” header. A plugin or the theme writes it: who makes it can tell you why.', 'openplug-cache' ), $detail ) ), $none );
		case 'status':
			return array_merge( array( '404' === $detail ? __( 'There is no page at this address.', 'openplug-cache' ) : __( 'The address does not answer with a page.', 'openplug-cache' ) ), $none );
		case 'auth':
			return array_merge( array( __( 'The site asks for a password before showing its pages. The copies start when it is public.', 'openplug-cache' ) ), $none );
		case 'system':
			return array_merge( array( __( 'It is an address of WordPress, not a page.', 'openplug-cache' ) ), $none );
		case 'request':
			return array_merge( array( __( 'Who asked for it is logged in, has something in the cart or has left a comment, and gets a page of their own.', 'openplug-cache' ) ), $none );
		case 'odd':
			return array_merge( array( __( 'Its address is written in an unusual way. Visitors who come from a link of your site get the copy.', 'openplug-cache' ) ), $none );
		case 'unfinished':
		case 'pieces':
			return array_merge( array( __( 'The page does not arrive whole: the theme or a plugin sends it in pieces, or stops before the end. Who makes the theme can solve it.', 'openplug-cache' ) ), $none );
		case 'full':
			return array( __( 'The space for the copies is full. Clearing it makes room for the pages people open now.', 'openplug-cache' ), fix_url( 'clear' ), __( 'Clear every page', 'openplug-cache' ) );
		case 'write':
			return array( __( 'WordPress can’t write in wp-content/cache. The disk may be full: ask your hosting.', 'openplug-cache' ), fix_url( 'check' ), __( 'Check again', 'openplug-cache' ) );
		case 'changed':
			return array( __( 'The site is changing right now, so the copy is not ready yet.', 'openplug-cache' ), fix_url( 'check' ), __( 'Check again', 'openplug-cache' ) );
	}
	return array( __( 'The copies are not at work on this address. A cache of your hosting may answer first, or another plugin is in between.', 'openplug-cache' ), page_url(), __( 'See how the site is', 'openplug-cache' ) );
}

/**
 * The answer to "Is this page fast?".
 *
 * @param array $look See look_at().
 * @return array state (good, warning, bad or off), title, text, url and button.
 */
function verdict( array $look ) {
	$say = static function ( $state, $title, $text, $url = '', $button = '' ) {
		return compact( 'state', 'title', 'text', 'url', 'button' );
	};
	if ( 'problem' === $look['state'] ) {
		$text = '' !== $look['why'] ? reason_text( $look['why'] )[0] : Visitor::explain( $look['page'] );
		return $say( 'warning', __( 'We could not open this page as a visitor', 'openplug-cache' ), $text );
	}
	$time = in_seconds( $look['seconds'] );
	if ( 'hit' === $look['state'] ) {
		/* translators: %s: time, such as "12 minutes". */
		$text = $look['made'] ? sprintf( __( 'Visitors get a ready-made copy, made %s ago.', 'openplug-cache' ), human_time_diff( min( time(), $look['made'] ) ) ) : __( 'Visitors get a ready-made copy.', 'openplug-cache' );
		if ( $look['seconds'] < 1 ) {
			/* translators: %s: time, such as 0.02 s. */
			return $say( 'good', __( 'Yes, your server answers at once', 'openplug-cache' ), $text . ' ' . sprintf( __( 'It takes %s.', 'openplug-cache' ), $time ) );
		}
		/* translators: %s: time, such as 1.4 s. */
		return $say( 'warning', __( 'The copy is ready, but your server is slow to send it', 'openplug-cache' ), $text . ' ' . sprintf( __( 'It takes %s all the same, so the slowness is in the server: ask your hosting.', 'openplug-cache' ), $time ) );
	}
	if ( ! settings()->get( 'on' ) ) {
		/* translators: %s: time, such as 0.84 s. */
		$text = sprintf( __( 'WordPress makes it new for every visitor, and takes %s each time. A ready-made copy skips this wait.', 'openplug-cache' ), $time );
		return $say( $look['seconds'] < 0.5 ? 'off' : 'warning', $look['seconds'] < 0.5 ? __( 'Fast enough, and it can be faster', 'openplug-cache' ) : __( 'No, it can be much faster', 'openplug-cache' ), $text, page_url(), __( 'Make my site faster', 'openplug-cache' ) );
	}
	list( $text, $url, $button ) = reason_text( 'away' === $look['state'] ? 'away' : $look['why'], true );
	/* translators: %s: time, such as 0.84 s. */
	$text = sprintf( __( 'WordPress makes it new for every visitor, and takes %s each time.', 'openplug-cache' ), $time ) . ' ' . $text;
	return $say( $look['seconds'] < 0.5 ? 'off' : 'warning', $look['seconds'] < 0.5 ? __( 'Fast enough, but without a copy', 'openplug-cache' ) : __( 'Not as fast as it could be', 'openplug-cache' ), $text, $url, $button );
}

/**
 * Address of the page being shown, to look at it as a visitor.
 *
 * @return string
 */
function current_url() {
	$home = wp_parse_url( home_url() );
	return esc_url_raw( $home['scheme'] . '://' . ( isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : host_of( home() ) ) . ( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Cleaned by esc_url_raw(), and opened only if it is of this site.
}

/**
 * Whether the person sees the toolbar of the cache.
 *
 * @return bool
 */
function has_toolbar() {
	return is_admin_bar_showing() && current_user_can( 'manage_options' );
}

/**
 * Adds to the toolbar the question about this page, and the buttons that clear the copies.
 *
 * @param \WP_Admin_Bar $bar Toolbar.
 */
function add_to_toolbar( $bar ) {
	$on = (bool) settings()->get( 'on' );
	if ( ! has_toolbar() || ( is_admin() && ! $on ) ) {
		return;
	}
	$add = static function ( $id, $title, $url, $parent = 'openplug-cache' ) use ( $bar ) {
		$bar->add_node(
			array(
				'id'     => $id,
				'parent' => $parent,
				'title'  => $title,
				'href'   => $url,
			)
		);
	};
	$here = is_admin() ? '' : current_url();
	$look = page_url( '', array( 'look' => rawurlencode( $here ) ) );
	$add( 'openplug-cache', '<span class="ab-icon dashicons-performance" aria-hidden="true"></span><span class="ab-label">' . esc_html__( 'Speed', 'openplug-cache' ) . '</span>', is_admin() ? page_url() : $look, false );
	if ( ! is_admin() ) {
		$add( 'openplug-cache-look', esc_html__( 'Is this page fast?', 'openplug-cache' ), $look );
	}
	if ( $on && ! is_admin() ) {
		$add( 'openplug-cache-one', esc_html__( 'Make a new copy of this page', 'openplug-cache' ), clear_url( $here ) );
	}
	if ( $on ) {
		$add( 'openplug-cache-all', esc_html__( 'Clear every page', 'openplug-cache' ), clear_url() );
	}
}

/**
 * Address that clears the copies.
 *
 * @param string $url One page, or empty for all.
 * @return string
 */
function clear_url( $url = '' ) {
	return add_query_arg(
		array(
			'action'   => 'openplug_cache_clear',
			'_wpnonce' => wp_create_nonce( 'openplug_cache_clear' ),
		) + ( '' === $url ? array() : array( 'url' => rawurlencode( $url ) ) ),
		admin_url( 'admin-post.php' )
	);
}

/**
 * On a phone WordPress hides what plugins add to the toolbar.
 */
function toolbar_style() {
	if ( has_toolbar() ) {
		wp_add_inline_style( 'admin-bar', '#wpadminbar #wp-admin-bar-openplug-cache .ab-icon{margin-right:6px}#wpadminbar #wp-admin-bar-openplug-cache .ab-icon::before{top:2px}@media screen and (max-width:782px){#wpadminbar li#wp-admin-bar-openplug-cache{display:block}#wpadminbar #wp-admin-bar-openplug-cache>.ab-item{width:52px;padding:0;overflow:hidden}#wpadminbar #wp-admin-bar-openplug-cache .ab-icon{margin:0}#wpadminbar #wp-admin-bar-openplug-cache .ab-icon::before{display:block;width:52px;font-size:32px;line-height:46px;text-align:center;top:0}}' );
	}
}

/**
 * Loads what shows the answer over the page. Only for who runs the site.
 */
function toolbar_assets() {
	if ( ! has_toolbar() ) {
		return;
	}
	toolbar_style();
	wp_enqueue_script( 'openplug-cache-page', plugins_url( 'assets/page.js', __DIR__ ), array( 'admin-bar' ), VERSION, true );
	wp_localize_script(
		'openplug-cache-page',
		'openplugCachePage',
		array(
			'url'     => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'openplug_cache_page' ),
			'page'    => current_url(),
			'library' => admin_url( 'upload.php?mode=list&s=' ),
			'plugins' => current_user_can( 'activate_plugins' ) ? admin_url( 'plugins.php?s=' ) : '',
			'uploads' => wp_make_link_relative( wp_upload_dir( null, false )['baseurl'] ) . '/',
			'words'   => array(
				'title'    => __( 'Is this page fast?', 'openplug-cache' ),
				'wait'     => __( 'Opening the page as a visitor…', 'openplug-cache' ),
				'clearing' => __( 'Clearing…', 'openplug-cache' ),
				'close'    => __( 'Close', 'openplug-cache' ),
				'again'    => __( 'Check again', 'openplug-cache' ),
				'clear'    => __( 'Make a new copy of this page', 'openplug-cache' ),
				'failed'   => __( 'It did not work, and nothing has changed. Check the connection and try again.', 'openplug-cache' ),
				'you'      => __( 'You are logged in, so you always get a new page: it is slower for you than for visitors.', 'openplug-cache' ),
				'weight'   => __( 'What weighs on this page', 'openplug-cache' ),
				/* translators: 1: size, such as 2.4 MB, 2: number of files. */
				'total'    => __( '%1$s in %2$s files.', 'openplug-cache' ),
				'heavy'    => __( 'It is heavy: on a phone, away from Wi-Fi, people wait for it.', 'openplug-cache' ),
				'light'    => __( 'It is light enough.', 'openplug-cache' ),
				'pictures' => __( 'Upload the pictures again in a smaller size: 2000 pixels wide are enough for the largest screens.', 'openplug-cache' ),
				'plugins'  => __( 'If a plugin weighs and this page does not need it, look in its settings for a choice such as “load only where it is used”, or ask who makes it.', 'openplug-cache' ),
				'films'    => __( 'A film that starts by itself weighs more than all the rest: a picture, or a video that starts on click, is lighter.', 'openplug-cache' ),
				/* translators: %s: name of a plugin. */
				'plugin'   => __( 'Plugin %s', 'openplug-cache' ),
				/* translators: %s: name of a theme. */
				'theme'    => __( 'Theme %s', 'openplug-cache' ),
				/* translators: %s: name of a file. */
				'picture'  => __( 'This picture: %s', 'openplug-cache' ),
				/* translators: %s: name of a file. */
				'media'    => __( 'This film or sound: %s', 'openplug-cache' ),
				'own'      => __( 'Other files of your site', 'openplug-cache' ),
				'itself'   => __( 'The page itself', 'openplug-cache' ),
				/* translators: 1: number of pixels, 2: number of pixels. */
				'large'    => __( 'It is %1$s pixels wide, and here it is shown %2$s wide.', 'openplug-cache' ),
				/* translators: %s: names of sites, each with a number of files. */
				'unknown'  => __( 'These other sites do not say how much their files weigh: %s.', 'openplug-cache' ),
				'find'     => __( 'Find it', 'openplug-cache' ),
				'late'     => __( 'What loads only when one scrolls down is not counted, if you have not scrolled.', 'openplug-cache' ),
			),
		)
	);
}

/**
 * Names of the plugins and themes in use, by folder: people know them by name.
 *
 * @return string[] plugin/folder or theme/folder => name.
 */
function names_of_folders() {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$names = array();
	foreach ( get_plugins() as $file => $plugin ) {
		if ( is_plugin_active( $file ) ) {
			$names[ 'plugin/' . ( '.' === dirname( $file ) ? $file : dirname( $file ) ) ] = $plugin['Name'];
		}
	}
	foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $theme ) {
		$names[ 'theme/' . $theme ] = wp_get_theme( $theme )->get( 'Name' );
	}
	return array_map( 'wp_strip_all_tags', $names );
}

/**
 * Answers the toolbar: looks at the page, after clearing it if asked.
 */
function handle_page() {
	settings()->verify( 'openplug_cache_page' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$url  = isset( $_POST['page'] ) && is_string( $_POST['page'] ) ? esc_url_raw( wp_unslash( $_POST['page'] ) ) : '';
	$what = isset( $_POST['what'] ) ? sanitize_key( $_POST['what'] ) : 'look';
	// phpcs:enable
	if ( ! Visitor::is_ours( $url ) ) {
		wp_send_json_error();
	}
	$url  = explode( '#', $url )[0];
	$note = '';
	if ( 'one' === $what ) {
		purge_url( $url );
		$note = __( 'The old copy is gone, and this is the new one.', 'openplug-cache' );
	} elseif ( 'all' === $what ) {
		purge_all();
		$note = __( 'Every copy was cleared. Each page is made again when somebody opens it.', 'openplug-cache' );
	}
	$look = look_at( $url );
	$say  = verdict( $look );
	if ( 'one' === $what && 'hit' !== $look['state'] ) {
		$note = __( 'Cleared.', 'openplug-cache' );
	}
	wp_send_json_success(
		$say + array(
			'note'  => $note,
			'names' => names_of_folders(),
		)
	);
}
