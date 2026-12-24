<?php
/**
 * "Is it working?": opens the site as a visitor does and sees whether a copy comes back. What is wrong is on the
 * page of the plugin, on Home, in the weekly summary and in Site Health, each with the button that solves it.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_cache_check', __NAMESPACE__ . '\\run_check' );
add_action( 'openplug_cache_tidy', __NAMESPACE__ . '\\check_every_day', 20 );
add_action( 'admin_post_openplug_cache_fix', __NAMESPACE__ . '\\handle_fix' );
add_action( 'wp_ajax_openplug_cache_check', __NAMESPACE__ . '\\handle_check' );
add_filter( 'openplug_weekly', __NAMESPACE__ . '\\weekly' );
add_filter( 'site_status_tests', __NAMESPACE__ . '\\register_health_test' );
add_action( 'admin_notices', __NAMESPACE__ . '\\print_notice' );

/**
 * Address of our page. The weekly summary asks for it where the dashboard is not loaded.
 *
 * @param string $tab  Tab.
 * @param array  $args More of the address.
 * @return string
 */
function page_url( $tab = '', array $args = array() ) {
	return add_query_arg( array( 'page' => 'openplug-cache' ) + ( '' !== $tab ? array( 'tab' => $tab ) : array() ) + $args, admin_url( 'admin.php' ) );
}

/**
 * Address that solves a problem. It works from Home too.
 *
 * @param string $what See handle_fix().
 * @return string
 */
function fix_url( $what ) {
	return add_query_arg(
		array(
			'action'   => 'openplug_cache_fix',
			'what'     => $what,
			'_wpnonce' => wp_create_nonce( 'openplug_cache_fix' ),
		),
		admin_url( 'admin-post.php' )
	);
}

/**
 * Whether the web server reads .htaccess. WordPress counts LiteSpeed too.
 *
 * @return bool
 */
function reads_htaccess() {
	return ! empty( $GLOBALS['is_apache'] );
}

/**
 * What keeps the copies from working, or would, in the files outside the plugin.
 *
 * @param bool $before Whether to look before turning them on, when our own files are not there yet.
 * @return array[] As in problems(). "line": what to add by hand to wp-config.php.
 */
function broken_files( $before = false ) {
	$ours = dropin_is_ours();
	if ( false === $ours ) {
		return array(
			array(
				'type' => 'error',
				'name' => __( 'Another plugin already keeps copies of your pages', 'openplug-cache' ),
				'text' => __( 'Two at once would give visitors old pages, so ours stay out of its way. To use ours, turn the other plugin off. If it is off already, delete the file wp-content/advanced-cache.php that it left there.', 'openplug-cache' ),
				'url'  => admin_url( 'plugins.php' ),
				'link' => __( 'Go to Plugins', 'openplug-cache' ),
			),
		);
	}
	// phpcs:disable WordPress.WP.AlternativeFunctions -- Local files.
	$folder = is_dir( WP_CONTENT_DIR . '/cache' ) ? WP_CONTENT_DIR . '/cache' : WP_CONTENT_DIR;
	if ( $before ? ! is_writable( WP_CONTENT_DIR ) || ! is_writable( $folder ) : null === $ours || ! engine_config() ) {
		return array(
			array(
				'type' => 'error',
				'name' => __( 'WordPress can’t write where the copies go', 'openplug-cache' ),
				'text' => __( 'It needs to write in the folders wp-content and wp-content/cache. Ask your hosting to allow it, then try again.', 'openplug-cache' ),
				'url'  => fix_url( 'check' ),
				'link' => __( 'Check again', 'openplug-cache' ),
			),
		);
	}
	if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
		$text = is_readable( wp_config() ) ? (string) file_get_contents( wp_config() ) : '';
		if ( $before ? ! is_writable( wp_config() ) || ! line_works( with_constant( $text, true ) ) : ! line_works( $text ) ) {
			return array(
				array(
					'type' => 'error',
					'name' => __( 'One line is missing in wp-config.php', 'openplug-cache' ),
					'text' => __( 'We can’t change that file safely, so we did not touch it. Add this line right after <?php, and take away any other line with WP_CACHE. If you don’t know how, send this message to who looks after your site.', 'openplug-cache' ),
					'url'  => fix_url( 'check' ),
					'link' => __( 'Done, check again', 'openplug-cache' ),
					'line' => "define( 'WP_CACHE', true );",
				),
			);
		}
	}
	// phpcs:enable
	return array();
}

/**
 * A sign that changes with the settings, to tell whether the last check is about how things are now.
 *
 * @return string
 */
function sign() {
	$values = array_diff_key( settings()->get(), array_flip( array_merge( array( '_setup', '_draft', '_lang', 'fonts', 'leave' ), array_keys( improvements() ) ) ) );
	ksort( $values );
	return md5( VERSION . wp_json_encode( $values ) );
}

/**
 * Result of the last check.
 *
 * @return array time (0: never), sign, state (hit: visitors get the copies; miss: no page is kept; away: the copies
 *               are not at work; problem: the site can't be opened), url (the page looked at), why (see reason_text(),
 *               or the explanation of a problem), home (why the home page is not kept, when others are) and by (server
 *               or browser).
 */
function last_check() {
	$check = get_option( 'openplug_cache_check' );
	return ( is_array( $check ) ? $check : array() ) + array(
		'time'  => 0,
		'sign'  => '',
		'state' => '',
		'url'   => '',
		'why'   => '',
		'home'  => '',
		'by'    => 'server',
	);
}

/**
 * Whether the last check is about the settings of now.
 *
 * @return bool
 */
function is_checked() {
	$check = last_check();
	return $check['time'] && sign() === $check['sign'];
}

/**
 * Remembers a check.
 *
 * @param array $check See last_check().
 */
function save_check( array $check ) {
	update_option(
		'openplug_cache_check',
		$check + array(
			'time' => time(),
			'sign' => sign(),
		),
		false
	);
}

/**
 * Opens the home page as a visitor and, if it is one of those never kept, some others.
 *
 * @return array See last_check().
 */
function run_check() {
	if ( ! settings()->get( 'on' ) ) {
		return last_check();
	}
	heal( true );
	wp_clear_scheduled_hook( 'openplug_cache_check' ); // This is it: putting the files back may have planned another.
	if ( broken_files() ) {
		save_check( array( 'state' => 'away' ) );
		return last_check();
	}
	$last  = last_check();
	$home  = home_url( '/' );
	$first = look_at( $home, 1 );
	if ( 'away' === $first['state'] ) {
		sleep( 3 ); // Just switched on: PHP may still have the old files in memory.
		$first = look_at( $home, 1 );
	}
	if ( 'problem' === $first['state'] ) {
		// The hosting does not let the site open its own pages, and the browser of the owner has already looked.
		if ( 'browser' === $last['by'] && 'hit' === $last['state'] && is_checked() && in_array( $first['page']['problem'], array( 'closed', 'slow', 'refused' ), true ) ) {
			return $last;
		}
		save_check(
			array(
				'state' => 'problem',
				'url'   => $home,
				'why'   => '' !== $first['why'] ? reason_text( $first['why'] )[0] : Visitor::explain( $first['page'] ),
			)
		);
		return last_check();
	}
	$edge = isset( $first['page']['headers']['cf-cache-status'] ) ? $first['page']['headers']['cf-cache-status'] : '';
	note_cloudflare( (string) ( is_array( $edge ) ? end( $edge ) : $edge ) );
	$result = $first;
	if ( 'hit' !== $first['state'] && 'away' !== $first['state'] ) {
		foreach ( array_slice( array_diff( speed_pages(), array( $home ) ), 0, 3 ) as $url ) {
			$look = look_at( $url, 1 );
			if ( 'hit' === $look['state'] ) {
				$result = $look;
				break;
			}
		}
	}
	save_check(
		array(
			'state' => $result['state'],
			'url'   => $result['url'],
			'why'   => $result['why'],
			'home'  => 'hit' === $first['state'] ? '' : $first['why'],
		)
	);
	return last_check();
}

/**
 * Looks by itself once a day.
 */
function check_every_day() {
	if ( last_check()['time'] < time() - DAY_IN_SECONDS + HOUR_IN_SECONDS ) {
		run_check();
	}
}

/**
 * Some pages that say how the site is: the home and the first of the others.
 *
 * @param int $limit How many.
 * @return string[]
 */
function speed_pages( $limit = 4 ) {
	$pages = array_filter(
		Visitor::pages( 12 )[0],
		static function ( $url ) {
			return false === strpos( $url, '?' ) && ! matches( (string) wp_parse_url( $url, PHP_URL_PATH ), site_config()['skip'] );
		}
	);
	return array_slice( array_values( array_unique( array_merge( array( home_url( '/' ) ), $pages ) ) ), 0, $limit );
}

/**
 * The times measured last.
 *
 * @return array time (0: never), by (server or browser) and pages: address => before, after (seconds; 0: not kept)
 *               and why.
 */
function speed() {
	$speed = get_option( 'openplug_cache_speed' );
	return ( is_array( $speed ) ? $speed : array() ) + array(
		'time'  => 0,
		'by'    => 'server',
		'pages' => array(),
	);
}

/**
 * The page that stands for the site: the home or, when it is never kept, the first that is.
 *
 * @return array|null url, before and after.
 */
function main_speed() {
	foreach ( speed()['pages'] as $url => $page ) {
		if ( $page['before'] && $page['after'] ) {
			return array( 'url' => $url ) + $page;
		}
	}
	return null;
}

/**
 * Everything that is wrong or can be better, the worst first.
 *
 * @return array[] Each with type (error, warning or minor), name, text, url and link.
 */
function problems() {
	$problems = array();
	$add      = static function ( $type, $name, $text, $url, $link ) use ( &$problems ) {
		$problems[] = compact( 'type', 'name', 'text', 'url', 'link' );
	};
	$on       = settings()->get( 'on' );
	if ( $on ) {
		$check    = last_check();
		$problems = broken_files();
		if ( ! $problems && is_checked() ) {
			if ( 'away' === $check['state'] ) {
				$add( 'error', __( 'The copies are ready, but visitors don’t get them', 'openplug-cache' ), reason_text( 'away' )[0], fix_url( 'check' ), __( 'Check again', 'openplug-cache' ) );
			} elseif ( 'problem' === $check['state'] ) {
				$add( 'warning', __( 'We could not look at your site', 'openplug-cache' ), $check['why'] . ' ' . __( 'The copies may work all the same. Your browser can check it in place of the server.', 'openplug-cache' ), fix_url( 'measure' ), __( 'Check with my browser', 'openplug-cache' ) );
			} elseif ( 'miss' === $check['state'] ) {
				list( $text, $url, $link ) = reason_text( $check['why'] );
				$add( 'warning', __( 'No page can be kept ready', 'openplug-cache' ), $text, $url ? $url : fix_url( 'check' ), $link ? $link : __( 'Check again', 'openplug-cache' ) );
			} elseif ( '' !== $check['home'] ) {
				list( $text, $url, $link ) = reason_text( $check['home'] );
				$add( 0 === strpos( $check['home'], 'skip:' ) ? 'minor' : 'warning', __( 'Your home page is made new for each visitor', 'openplug-cache' ), $text . ' ' . __( 'The other pages are kept.', 'openplug-cache' ), $url ? $url : fix_url( 'check' ), $link ? $link : __( 'Check again', 'openplug-cache' ) );
			}
		}
		$size  = folder() . '/size';
		$space = site_config()['space'];
		if ( ! $problems && is_file( $size ) && filesize( $size ) * 4096 >= $space ) {
			/* translators: %s: size, such as 2 GB. */
			$add( 'warning', __( 'The cache is full', 'openplug-cache' ), sprintf( __( 'It holds up to %s, and WordPress makes the other pages at every visit. If it fills up again, make new copies after fewer hours, in the settings.', 'openplug-cache' ), size_format( $space ) ), fix_url( 'clear' ), __( 'Clear every page', 'openplug-cache' ) );
		}
		if ( ! $problems && ! settings()->get( 'preload' ) ) {
			$add( 'minor', __( 'The first visitor of each page still waits', 'openplug-cache' ), __( 'The copies are made when somebody opens a page. We can make them in advance, one at a time, without weighing on your server.', 'openplug-cache' ), fix_url( 'preload' ), __( 'Make them in advance', 'openplug-cache' ) );
		}
		$cloudflare = cloudflare();
		if ( '' !== $cloudflare['problem'] ) {
			$add( 'warning', __( 'Cloudflare may show old pages', 'openplug-cache' ), __( 'We could not have its copies cleared after the last change.', 'openplug-cache' ) . ' ' . $cloudflare['problem'], page_url() . '#openplug-cache-cloudflare', __( 'See what to do', 'openplug-cache' ) );
		} elseif ( $cloudflare['keeps'] && '' === $cloudflare['zone'] ) {
			$add( 'minor', __( 'After a change, visitors may see the old page', 'openplug-cache' ), __( 'Cloudflare keeps copies of your pages too, and does not know when they change. Connect it, and its copies go away together with ours.', 'openplug-cache' ), page_url() . '#openplug-cache-cloudflare', __( 'Connect it', 'openplug-cache' ) );
		}
	}
	if ( $on && ! settings()->get( 'browser' ) && reads_htaccess() && ( ! is_multisite() || is_main_site() ) ) {
		$add( 'minor', __( 'Who comes back downloads the pictures again', 'openplug-cache' ), __( 'We can tell browsers to keep pictures, styles and fonts, with a few lines in the file .htaccess. If the site does not answer after the change, we take them away at once.', 'openplug-cache' ), fix_url( 'browser' ), __( 'Let browsers keep them', 'openplug-cache' ) );
	}
	$names = font_names_found( false );
	if ( $names && 'running' !== job()['state'] && ! array_intersect_key( fonts()['wrong'], fonts()['lists'] + fonts()['files'] ) ) {
		if ( settings()->get( 'fonts' ) ) {
			/* translators: %s: names of fonts. */
			$add( 'minor', sprintf( __( 'Still from Google: %s', 'openplug-cache' ), implode( ', ', $names ) ), __( 'It was added after you copied the others. Your server downloads it from Google once.', 'openplug-cache' ), fix_url( 'copy' ), __( 'Copy it too', 'openplug-cache' ) );
		} else {
			/* translators: %s: names of fonts. */
			$add( 'minor', sprintf( __( 'Your visitors ask Google for the letters: %s', 'openplug-cache' ), implode( ', ', $names ) ), __( 'With the fonts on your own site, Google no longer learns who visits you, and the text can show sooner.', 'openplug-cache' ), page_url() . '#openplug-cache-fonts', __( 'See the fonts', 'openplug-cache' ) );
		}
	}
	if ( settings()->get( 'first' ) && ! first_pictures()['time'] ) {
		$add( 'minor', __( 'The first big pictures are to be found again', 'openplug-cache' ), __( 'The theme has changed, and the pages are made in another way. Until then they load as they did before.', 'openplug-cache' ), page_url() . '#openplug-cache-more', __( 'Look for them', 'openplug-cache' ) );
	}
	// One at a time, and only what we have seen on the pages.
	foreach ( array_keys( improvements() ) as $name ) {
		list( $useful, $text ) = settings()->get( $name ) || 'styles' === $name ? array( false, '' ) : gain_in_words( $name );
		if ( $useful ) {
			$add( 'minor', __( 'Your pages can show sooner', 'openplug-cache' ), $text . ' ' . improvements()[ $name ]['text'], page_url() . '#openplug-cache-more', __( 'See how', 'openplug-cache' ) );
			break;
		}
	}
	return $problems;
}

/**
 * How things are, for the page and for Home.
 *
 * @return array state, title, text, number, label, todo and main (button that solves what the title says: address, words).
 */
function overview() {
	$now = array(
		'state'  => 'off',
		'title'  => __( 'Your site is made new at every visit', 'openplug-cache' ),
		'text'   => __( 'Each visitor waits while WordPress makes the page. With ready-made copies, only the first one does.', 'openplug-cache' ),
		'number' => '',
		'label'  => '',
		'todo'   => array(),
		'main'   => null,
	);
	if ( ! settings()->get( 'on' ) ) {
		$now['todo'][] = array(
			'state'  => 'off',
			'title'  => __( 'Your site can be faster', 'openplug-cache' ),
			'text'   => __( 'One button does it all, and shows the time before and after.', 'openplug-cache' ),
			'url'    => page_url(),
			'button' => __( 'See how', 'openplug-cache' ),
		);
	} else {
		$speed = main_speed();
		if ( $speed ) {
			$now['number'] = in_seconds( $speed['after'] );
			/* translators: %s: time, such as 0.84 s. */
			$now['label'] = sprintf( __( 'to answer, without a copy %s', 'openplug-cache' ), in_seconds( $speed['before'] ) );
		} else {
			$now['number'] = number_format_i18n( usage()[0] );
			$now['label']  = __( 'pages ready', 'openplug-cache' );
		}
	}
	$problems = problems();
	if ( settings()->get( 'on' ) ) {
		if ( is_checked() && 'hit' === last_check()['state'] ) {
			$now['state'] = 'good';
			$now['title'] = __( 'Visitors get ready-made pages', 'openplug-cache' );
			$now['text']  = __( 'If you change something and don’t see it on the site, clear the copies.', 'openplug-cache' );
		} else {
			$now['title'] = __( 'The cache is on, not checked yet', 'openplug-cache' );
			$now['text']  = __( 'We open your site as a visitor and see whether a copy comes back. It takes a few seconds.', 'openplug-cache' );
			$now['main']  = array( fix_url( 'check' ), __( 'Check now', 'openplug-cache' ) );
		}
		foreach ( $problems as $problem ) {
			if ( 'minor' !== $problem['type'] ) {
				$now['state'] = 'error' === $problem['type'] ? 'bad' : 'warning';
				$now['title'] = $problem['name'];
				$now['text']  = $problem['text'];
				$now['main']  = array( $problem['url'], $problem['link'] );
				break;
			}
		}
	}
	foreach ( $problems as $problem ) {
		$now['todo'][] = array(
			'state'  => 'error' === $problem['type'] ? 'bad' : ( 'minor' === $problem['type'] ? 'off' : 'warning' ),
			'title'  => $problem['name'],
			'text'   => $problem['text'],
			'url'    => $problem['url'],
			'button' => $problem['link'],
		);
	}
	return $now;
}

/**
 * Says how the last check went, in one sentence.
 *
 * @return array{0:string,1:string} Sentence and kind of notice.
 */
function check_in_words() {
	$check = last_check();
	if ( 'hit' === $check['state'] ) {
		return array( __( 'Checked: a visitor gets the ready-made copy.', 'openplug-cache' ), 'success' );
	}
	return array( __( 'Checked. What is wrong, and what to do, is here below.', 'openplug-cache' ), 'warning' );
}

/**
 * Solves one problem, then looks whether it is solved.
 */
function handle_fix() {
	settings()->verify( 'openplug_cache_fix' );
	$what = isset( $_GET['what'] ) ? sanitize_key( $_GET['what'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	switch ( $what ) {
		case 'measure':
		case 'copy':
			$started = begin_job( $what );
			$started ? settings()->finish( '' ) : settings()->finish( '', __( 'Something is already under way here below. When it ends, try again.', 'openplug-cache' ), 'warning' );
			break; // finish() ends the request.
		case 'clear':
			purge_all();
			settings()->finish( '', __( 'Every copy was cleared. Each page is made again when somebody opens it.', 'openplug-cache' ) );
			break;
		case 'preload':
			settings()->update( array( 'preload' => 1 ) );
			settings()->finish( '', __( 'From now on the copies are made in advance. The first ones start in a minute.', 'openplug-cache' ) );
			break;
		case 'browser':
			$before = visit( home_url( '/' ) );
			if ( '' !== $before['problem'] ) {
				settings()->finish( '', __( 'Nothing has changed: we must be able to look at your site right after, and we can’t.', 'openplug-cache' ) . ' ' . Visitor::explain( $before ), 'error' );
			}
			settings()->update( array( 'browser' => 1 ) );
			$after = visit( home_url( '/' ) );
			if ( '' !== $after['problem'] ) {
				settings()->update( array( 'browser' => 0 ) );
				settings()->finish( '', __( 'Your server did not accept the new lines in .htaccess, so we took them away. The site is as it was before.', 'openplug-cache' ), 'error' );
			}
			has_browser_rules() ? settings()->finish( '', __( 'From now on browsers keep pictures, styles and fonts.', 'openplug-cache' ) ) : settings()->update( array( 'browser' => 0 ) );
			settings()->finish( '', __( 'WordPress can’t write in the file .htaccess, so nothing has changed. Ask your hosting to allow it.', 'openplug-cache' ), 'error' );
			break;
		case 'check':
			if ( ! settings()->get( 'on' ) ) {
				settings()->finish( '' );
			}
			run_check();
			list( $text, $type ) = check_in_words();
			settings()->finish( '', $text, $type );
	}
	settings()->finish( '' );
}

/**
 * Checks while the page is open, and gives back the new state box to put in place of the old one.
 */
function handle_check() {
	settings()->verify( 'openplug_cache_check' );
	run_check();
	ob_start();
	render_now();
	wp_send_json_success( array( 'html' => ob_get_clean() ) );
}

/**
 * Adds a few lines to the weekly summary of the suite.
 *
 * @param array $parts Parts.
 * @return array
 */
function weekly( $parts ) {
	if ( ! settings()->get( 'on' ) ) {
		return $parts;
	}
	$lines = array();
	foreach ( problems() as $problem ) {
		if ( 'minor' !== $problem['type'] ) {
			$lines[] = $problem['name'] . '. ' . $problem['text'];
		}
	}
	if ( ! $lines && is_checked() && 'hit' === last_check()['state'] ) {
		$pages = usage()[0];
		/* translators: %s: number of pages. */
		$lines[] = sprintf( _n( '%s page is ready for your visitors.', '%s pages are ready for your visitors.', $pages, 'openplug-cache' ), number_format_i18n( $pages ) );
		$speed   = main_speed();
		if ( $speed && $speed['after'] < $speed['before'] ) {
			/* translators: 1: time, such as 0.02 s, 2: time, such as 0.84 s, 3: date. */
			$lines[] = sprintf( __( 'Your server answers in %1$s. Without a copy it takes %2$s (measured on %3$s).', 'openplug-cache' ), in_seconds( $speed['after'] ), in_seconds( $speed['before'] ), wp_date( (string) get_option( 'date_format' ), speed()['time'] ) );
		}
	}
	$parts['openplug-cache'] = array(
		'name'       => __( 'Speed', 'openplug-cache' ),
		'url'        => page_url(),
		'capability' => 'manage_options',
		'lines'      => $lines,
	);
	return $parts;
}

/**
 * Tells on the Dashboard when the copies do not work. It goes away when it is solved.
 */
function print_notice() {
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	foreach ( wp_list_filter( problems(), array( 'type' => 'error' ) ) as $problem ) {
		printf( '<div class="notice notice-error"><p><strong>%s</strong><br>%s <a href="%s">%s</a></p></div>', esc_html( $problem['name'] ), esc_html( $problem['text'] ), esc_url( page_url() ), esc_html__( 'Open Speed', 'openplug-cache' ) );
	}
}

/**
 * Adds a test to Site Health.
 *
 * @param array $tests Tests.
 * @return array
 */
function register_health_test( $tests ) {
	$tests['direct']['openplug_cache'] = array(
		'label' => __( 'Ready-made pages', 'openplug-cache' ),
		'test'  => __NAMESPACE__ . '\\health_test',
	);
	return $tests;
}

/**
 * Test of Site Health.
 *
 * @return array
 */
function health_test() {
	$now    = overview();
	$states = array(
		'bad'     => 'critical',
		'warning' => 'recommended',
	);
	return array(
		'label'       => $now['title'],
		'status'      => isset( $states[ $now['state'] ] ) ? $states[ $now['state'] ] : 'good',
		'badge'       => array(
			'label' => __( 'Performance', 'openplug-cache' ),
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html( $now['text'] ) . '</p>',
		'actions'     => '<p><a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Open Speed', 'openplug-cache' ) . '</a></p>',
		'test'        => 'openplug_cache',
	);
}
