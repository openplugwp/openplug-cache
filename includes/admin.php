<?php
/**
 * The page of the plugin.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\admin_assets' );
add_action( 'admin_post_openplug_cache_clear', __NAMESPACE__ . '\\handle_clear' );
add_action( 'admin_post_openplug_cache_fonts', __NAMESPACE__ . '\\handle_fonts' );
add_action( 'admin_notices', __NAMESPACE__ . '\\print_cleared' );

/**
 * Loads the style and the script of the page.
 */
function admin_assets() {
	if ( ! settings()->is_here() ) {
		return;
	}
	wp_enqueue_style( 'openplug-cache-admin', plugins_url( 'assets/admin.css', __DIR__ ), array(), VERSION );
	wp_enqueue_script( 'openplug-cache-admin', plugins_url( 'assets/admin.js', __DIR__ ), array(), VERSION, true );
	wp_enqueue_script( 'openplug-cache-first', plugins_url( 'assets/first.js', __DIR__ ), array(), VERSION, true );
}

/**
 * Describes the settings page.
 *
 * @return array
 */
function settings_page() {
	$on   = array( 'on' => array( 1 ) );
	$page = array(
		'title'    => __( 'Speed', 'openplug-cache' ),
		'menu'     => __( 'Speed', 'openplug-cache' ),
		'intro'    => esc_html__( 'Gives your visitors ready-made pages, so they wait less.', 'openplug-cache' ),
		'overview' => __NAMESPACE__ . '\\overview',
		'setup'    => array(
			'start' => array(
				'title'  => __( 'Make this site faster', 'openplug-cache' ),
				'text'   => esc_html__( 'WordPress makes each page again for every visitor. We keep a ready-made copy, so that the wait is only the first time.', 'openplug-cache' ),
				'render' => __NAMESPACE__ . '\\render_start',
				'save'   => static function () {
					begin_job( 'faster' );
					return array();
				},
				'button' => __( 'Make my site faster', 'openplug-cache' ),
			),
		),
		'tabs'     => array(
			'speed'    => array(
				'title'  => __( 'Speed', 'openplug-cache' ),
				'render' => __NAMESPACE__ . '\\render_speed',
			),
			'settings' => array(
				'title'    => __( 'Settings', 'openplug-cache' ),
				'before'   => __NAMESPACE__ . '\\render_warning',
				'sections' => array(
					array(
						'title'  => __( 'Ready-made pages', 'openplug-cache' ),
						'text'   => __( 'People who are logged in, have commented or have something in the cart always get a fresh page.', 'openplug-cache' ),
						'fields' => array(
							'on'      => array(
								'type'  => 'checkbox',
								'label' => __( 'Page cache', 'openplug-cache' ),
								'text'  => __( 'Keep ready-made copies of the pages', 'openplug-cache' ),
								'local' => true, // Another site may have another cache.
							),
							'hours'   => array(
								'type'  => 'number',
								'label' => __( 'Make a new copy after', 'openplug-cache' ),
								'after' => __( 'hours', 'openplug-cache' ),
								'min'   => 1,
								'max'   => 720,
								'help'  => __( '24 is right for most sites. With offers or prices that expire during the day, use fewer. Forms need nothing: their pages are made again in time.', 'openplug-cache' ),
								'when'  => $on,
							),
							'clear'   => array(
								'type'    => 'radio',
								'label'   => __( 'When content changes', 'openplug-cache' ),
								'options' => array(
									'all'     => array( __( 'Clear every page', 'openplug-cache' ), __( 'The safest choice, right for most sites.', 'openplug-cache' ) ),
									'related' => array( __( 'Clear only the pages about it', 'openplug-cache' ), __( 'The page itself, the home page and its archives. For sites with thousands of pages.', 'openplug-cache' ) ),
								),
								'when'    => $on,
							),
							'preload' => array(
								'type'  => 'checkbox',
								'label' => __( 'Copies in advance', 'openplug-cache' ),
								'text'  => __( 'Make the copies again after a clear, without waiting for visitors', 'openplug-cache' ),
								'when'  => $on,
							),
						),
					),
					array(
						'title'  => __( 'Images, styles and fonts', 'openplug-cache' ),
						'text'   => __( 'Who comes back finds them already on their device.', 'openplug-cache' ),
						'fields' => array(
							'browser' => array(
								'type'  => 'checkbox',
								'label' => __( 'Browser cache', 'openplug-cache' ),
								'text'  => __( 'Let browsers keep these files, and compress what is sent', 'openplug-cache' ),
								'help'  => reads_htaccess() ? __( 'Adds rules to .htaccess. Works on Apache and LiteSpeed.', 'openplug-cache' ) : __( 'Adds rules to .htaccess, a file that your web server does not seem to read: here it would change nothing.', 'openplug-cache' ),
								'local' => true,
							),
						),
					),
					array(
						'id'     => 'advanced',
						'title'  => __( 'Advanced', 'openplug-cache' ),
						'text'   => __( 'Pages, visitors and parameters to treat in another way. One per line; an asterisk matches any text.', 'openplug-cache' ),
						'closed' => true,
						'fields' => array(
							'skip_urls'      => array(
								'type'        => 'lines',
								'label'       => __( 'Addresses never cached', 'openplug-cache' ),
								'placeholder' => '/members/*',
							),
							'skip_cookies'   => array(
								'type'  => 'lines',
								'label' => __( 'Cookies that turn the cache off', 'openplug-cache' ),
								'help'  => __( 'Visitors who have one of these cookies always get a fresh page.', 'openplug-cache' ),
							),
							'ignore_queries' => array(
								'type'  => 'lines',
								'label' => __( 'Parameters to ignore', 'openplug-cache' ),
								'help'  => __( 'They don\'t change the page, as those added by newsletters and ads. Addresses with any other parameter are not cached.', 'openplug-cache' ),
								'rows'  => 8,
							),
							'leave'          => array(
								'type'        => 'lines',
								'label'       => __( 'Files to leave as they are', 'openplug-cache' ),
								'placeholder' => 'example.com/widget.js',
								'help'        => __( 'If something stopped working after you switched on one of the improvements, write here its address or a piece of it. It loads as it did before.', 'openplug-cache' ),
							),
						),
					),
				),
			),
		),
	);
	if ( is_multisite() && ! is_main_site() ) {
		unset( $page['tabs']['settings']['sections'][1] ); // The rules of .htaccess are the same for the whole network.
	}
	return $page;
}

/**
 * Says what the one button does, before it is pressed.
 */
function render_start() {
	echo '<ol class="openplug-cache-plan"><li>' . esc_html__( 'We open a few of your pages and time them.', 'openplug-cache' ) . '</li><li>' . esc_html__( 'We switch the ready-made copies on, and look whether the site still answers. If something is wrong, we put everything back.', 'openplug-cache' ) . '</li><li>' . esc_html__( 'We time the pages again and show you both times.', 'openplug-cache' ) . '</li></ol>';
	echo '<p>' . esc_html__( 'It takes about a minute. Carts, accounts and people who are logged in always get their own pages.', 'openplug-cache' ) . '</p>';
	echo '<p><a href="' . esc_url( trial_url() ) . '">' . esc_html__( 'Try it privately first: only you see it', 'openplug-cache' ) . '</a></p>';
}

/**
 * Warns on the tab of the settings that the copies can't work, whatever is chosen there.
 */
function render_warning() {
	$broken = settings()->get( 'on' ) ? broken_files() : array();
	if ( $broken ) {
		echo '<div class="notice notice-error inline"><p><strong>' . esc_html( $broken[0]['name'] ) . '</strong></p><p><a class="button" href="' . esc_url( page_url() ) . '">' . esc_html__( 'See what to do', 'openplug-cache' ) . '</a></p></div>';
	}
}

/**
 * Prints a button that starts a job.
 *
 * @param string $job    Job.
 * @param string $label  Words.
 * @param bool   $first  Whether it is the main button.
 * @param string $second Words of a second button, for the private trial of the fonts.
 */
function job_button( $job, $label, $first = false, $second = '' ) {
	settings()->open_form( 'openplug_cache_job' );
	echo '<input type="hidden" name="what" value="start"><input type="hidden" name="job" value="' . esc_attr( $job ) . '"><button type="submit" class="button' . ( $first ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button>';
	if ( '' !== $second ) {
		echo ' <button type="submit" class="button" name="trial" value="1">' . esc_html( $second ) . '</button>';
	}
	echo '</form>';
}

/**
 * Prints how things are, and what can be better.
 */
function render_now() {
	$on   = (bool) settings()->get( 'on' );
	$now  = overview();
	$look = last_check();
	if ( ! $on ) {
		settings()->status(
			$now['state'],
			$now['title'],
			esc_html( $now['text'] ),
			array(),
			static function () {
				job_button( 'faster', __( 'Make my site faster', 'openplug-cache' ), true );
				echo '<a class="button" href="' . esc_url( trial_url() ) . '">' . esc_html__( 'Try it privately first', 'openplug-cache' ) . '</a>';
			}
		);
	} else {
		list( $pages, $bytes ) = usage();
		$facts                 = array(
			__( 'Pages ready', 'openplug-cache' )  => number_format_i18n( $pages ),
			__( 'Space used', 'openplug-cache' )   => size_format( max( 0, $bytes ) ),
			/* translators: %s: time, such as "2 hours". */
			__( 'Last check', 'openplug-cache' )   => $look['time'] ? sprintf( __( '%s ago', 'openplug-cache' ), human_time_diff( min( time(), $look['time'] ) ) ) : __( 'Never', 'openplug-cache' ),
		);
		settings()->status(
			$now['state'],
			$now['title'],
			esc_html( $now['text'] ),
			$facts,
			static function () use ( $now ) {
				if ( $now['main'] && false === strpos( $now['main'][0], 'what=clear' ) ) {
					echo '<a class="button button-primary" href="' . esc_url( $now['main'][0] ) . '">' . esc_html( $now['main'][1] ) . '</a>';
				}
				settings()->open_form( 'openplug_cache_clear' );
				echo '<button type="submit" class="button' . ( $now['main'] ? '' : ' button-primary' ) . '">' . esc_html__( 'Clear every page', 'openplug-cache' ) . '</button></form>';
				if ( ! $now['main'] ) {
					echo '<a class="button" href="' . esc_url( fix_url( 'check' ) ) . '">' . esc_html__( 'Check again', 'openplug-cache' ) . '</a>';
				}
			}
		);
		foreach ( broken_files() as $problem ) {
			if ( isset( $problem['line'] ) ) {
				echo '<p class="openplug-cache-line"><code>' . esc_html( $problem['line'] ) . '</code> ';
				settings()->copy( $problem['line'], __( 'Copy the line', 'openplug-cache' ) );
				echo '</p>';
			}
		}
	}
	settings()->todo(
		array_values(
			array_filter(
				$now['todo'],
				static function ( $item ) use ( $now, $on ) {
					// Not what the box above or the fonts below say already.
					return $item['title'] !== $now['title'] && ( $on || page_url() !== $item['url'] ) && ! preg_match( '~#openplug-cache-(?:fonts|more|cloudflare)~', $item['url'] ) && false === strpos( $item['url'], 'what=copy' );
				}
			)
		)
	);
}

/**
 * Prints the main tab.
 */
function render_speed() {
	settings()->get( 'on' ) && heal( true );
	render_look();
	$trial = trial_of( get_current_user_id() );
	if ( $trial ) {
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Your private trial is on.', 'openplug-cache' ) . '</strong> ' . esc_html( sprintf( /* translators: %s: time, such as "40 minutes". */ __( 'Only you see it. It ends by itself in %s.', 'openplug-cache' ), human_time_diff( time(), $trial['until'] ) ) ) . '</p>';
		settings()->open_form( 'openplug_cache_trial' );
		echo '<p><a class="button button-primary" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Look at the site', 'openplug-cache' ) . '</a> <button type="submit" class="button" name="answer" value="yes">' . esc_html__( 'Switch on for everybody', 'openplug-cache' ) . '</button> <button type="submit" class="button" name="answer" value="no">' . esc_html__( 'Leave it off', 'openplug-cache' ) . '</button></p></form></div>';
	}
	render_job_note();
	$names = array( 'faster', 'measure' );
	render_failure( $names );
	$job = job();
	if ( 'running' === $job['state'] && in_array( $job['name'], $names, true ) ) {
		settings()->open_panel( 'faster' === $job['name'] ? __( 'Making your site faster', 'openplug-cache' ) : __( 'Timing your site', 'openplug-cache' ), __( 'If something is wrong, everything goes back as it was.', 'openplug-cache' ) );
		render_progress( $names );
		settings()->close_panel();
	} else {
		$ask = settings()->get( 'on' ) && ! is_checked() && ! broken_files();
		$ask = $ask ? array(
			'url'   => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'openplug_cache_check' ),
			'wait'  => __( 'Opening your site as a visitor, to see whether a copy comes back…', 'openplug-cache' ),
			'lost'  => __( 'The check did not end. The copies are as they were: try again in a moment.', 'openplug-cache' ),
		) : null;
		echo '<div class="openplug-cache-now"' . ( $ask ? ' data-openplug-check="' . esc_attr( wp_json_encode( $ask ) ) . '"' : '' ) . '>';
		render_now();
		echo '</div>';
		render_times();
	}
	render_cloudflare();
	render_improvements();
	render_fonts();
}

/**
 * Prints the answer about one page, for who comes from the toolbar without JavaScript.
 */
function render_look() {
	$url = isset( $_GET['look'] ) && is_string( $_GET['look'] ) ? esc_url_raw( wp_unslash( $_GET['look'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Only opens a page of this site.
	if ( '' === $url || ! Visitor::is_ours( $url ) ) {
		return;
	}
	$say = verdict( look_at( explode( '#', $url )[0] ) );
	settings()->status(
		$say['state'],
		$say['title'],
		'<a href="' . esc_url( $url ) . '">' . esc_html( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) . '</a><br>' . esc_html( $say['text'] ),
		array(),
		'' === $say['url'] ? null : static function () use ( $say ) {
			echo '<a class="button" href="' . esc_url( $say['url'] ) . '">' . esc_html( $say['button'] ) . '</a>';
		}
	);
}

/**
 * Prints the times before and after.
 */
function render_times() {
	$speed = speed();
	if ( ! settings()->get( 'on' ) || ! $speed['pages'] ) {
		if ( settings()->get( 'on' ) ) {
			settings()->open_panel( __( 'How much time it saves', 'openplug-cache' ), __( 'We open three of your pages with and without a copy, and show you both times.', 'openplug-cache' ) );
			echo '<div class="openplug-cache-in">';
			job_button( 'measure', __( 'Time my site', 'openplug-cache' ) );
			echo '</div>';
			settings()->close_panel();
		}
		return;
	}
	$most = 0.001;
	foreach ( $speed['pages'] as $page ) {
		$most = max( $most, $page['before'], $page['after'] );
	}
	/* translators: %s: date and time. */
	settings()->open_panel( __( 'How long your server takes to send a page', 'openplug-cache' ), sprintf( esc_html__( 'Measured on %s with real visits: each number is the middle one of three. Pictures and scripts come after, and are not counted.', 'openplug-cache' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $speed['time'] ) ) );
	echo '<div class="openplug-cache-in"><ul class="openplug-cache-times">';
	foreach ( $speed['pages'] as $url => $page ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( home_url( '/' ) === $url ? __( 'Home page', 'openplug-cache' ) : rawurldecode( $path ) ) . '</a>';
		$rows = array( array( __( 'Without a copy', 'openplug-cache' ), $page['before'], '' ), array( __( 'Ready-made', 'openplug-cache' ), $page['after'], ' is-ready' ) );
		foreach ( $rows as $row ) {
			if ( ! $row[1] ) {
				continue;
			}
			echo '<div class="openplug-cache-time' . esc_attr( $row[2] ) . '"><span>' . esc_html( $row[0] ) . '</span><i style="width:' . esc_attr( (string) max( 1, round( 100 * $row[1] / $most ) ) ) . '%" aria-hidden="true"></i><strong>' . esc_html( in_seconds( $row[1] ) ) . '</strong></div>';
		}
		if ( ! $page['after'] ) {
			echo '<p>' . esc_html( __( 'No copy of this page.', 'openplug-cache' ) . ' ' . reason_text( $page['why'] )[0] ) . '</p>';
		}
		echo '</li>';
	}
	echo '</ul>';
	if ( 'browser' === $speed['by'] ) {
		echo '<p>' . esc_html__( 'Timed by your browser, so the way between you and the server counts too.', 'openplug-cache' ) . '</p>';
	}
	job_button( 'measure', __( 'Time it again', 'openplug-cache' ) );
	echo '</div>';
	settings()->close_panel();
}

/**
 * Prints what is known about the fonts, and the one button that fits.
 */
function render_fonts() {
	$names = array( 'look', 'copy' );
	$job   = job();
	$fonts = fonts();
	$on    = (bool) settings()->get( 'fonts' );
	settings()->open_panel( __( 'Fonts from Google', 'openplug-cache' ), __( 'Many themes ask Google for the letters at every visit, so Google learns who visits you. A copy on your site looks the same.', 'openplug-cache' ), false, 'openplug-cache-fonts' );
	echo '<div class="openplug-cache-in">';
	if ( render_progress( $names ) ) {
		echo '</div>';
		settings()->close_panel();
		return;
	}
	render_failure( $names );
	$found = font_names_found();
	$here  = $on ? font_names_found( true ) : array();
	$away  = $on ? font_names_found( false ) : $found;
	$list  = static function ( $names ) {
		return '<strong>' . esc_html( implode( ', ', $names ) ) . '</strong>';
	};
	if ( $here ) {
		/* translators: 1: names of fonts, 2: size, such as 240 KB. */
		echo '<p>' . wp_kses_post( sprintf( __( 'They come from your site: %1$s (%2$s).', 'openplug-cache' ), $list( $here ), esc_html( size_format( $fonts['bytes'] ) ) ) ) . '</p>';
	}
	if ( $away ) {
		/* translators: %s: names of fonts. */
		echo '<p>' . wp_kses_post( sprintf( __( 'They come from Google: %s.', 'openplug-cache' ), $list( $away ) ) ) . '</p>';
	}
	if ( $fonts['wrong'] ) {
		echo '<ul class="openplug-cache-left">';
		foreach ( $fonts['wrong'] as $address => $why ) {
			$called = font_names( $address );
			echo '<li>' . esc_html( ( $called ? implode( ', ', $called ) : __( 'A file', 'openplug-cache' ) ) . ': ' . $why ) . '</li>';
		}
		echo '</ul>';
	}
	if ( $fonts['sheets'] || $fonts['script'] ) {
		echo '<p>' . esc_html__( 'These ask Google by themselves, and we can’t change them without touching the files of your theme or plugins. Look in their settings for a choice such as “load fonts locally”, or ask who makes them:', 'openplug-cache' ) . '</p><ul class="openplug-cache-left">';
		foreach ( array_keys( $fonts['sheets'] ) as $name ) {
			echo '<li><code>' . esc_html( $name ) . '</code></li>';
		}
		echo $fonts['script'] ? '<li>' . esc_html__( 'A script in the page (Web Font Loader)', 'openplug-cache' ) . '</li>' : '';
		echo '</ul>';
	}
	if ( ! $fonts['looked'] && ! $found ) {
		echo '<p>' . esc_html__( 'We have not looked at your pages yet. We only read them: nothing changes.', 'openplug-cache' ) . '</p>';
		job_button( 'look', __( 'Look for fonts from Google', 'openplug-cache' ), true );
	} elseif ( ! $found && ! $fonts['sheets'] && ! $fonts['script'] ) {
		/* translators: 1: number of pages, 2: date. */
		echo '<p>' . esc_html( sprintf( _n( 'We read %1$s page on %2$s: it does not ask Google for fonts.', 'We read %1$s pages on %2$s: none of them asks Google for fonts.', $fonts['read'], 'openplug-cache' ), number_format_i18n( $fonts['read'] ), wp_date( get_option( 'date_format' ), $fonts['looked'] ) ) ) . '</p>';
	}
	if ( $away ) {
		job_button( 'copy', $on ? __( 'Copy these too', 'openplug-cache' ) : __( 'Copy them to my site', 'openplug-cache' ), true, $on ? '' : __( 'Try it privately first', 'openplug-cache' ) );
		echo '<p class="description">' . esc_html__( 'Your server downloads them once from fonts.googleapis.com and fonts.gstatic.com, without saying which site it is for. Google sees the address of the server, not of your visitors.', 'openplug-cache' ) . '</p>';
	}
	echo '<div class="openplug-cache-more">';
	if ( $on ) {
		settings()->open_form( 'openplug_cache_fonts' );
		echo '<button type="submit" class="button">' . esc_html__( 'Go back to Google', 'openplug-cache' ) . '</button></form>';
	}
	if ( $fonts['looked'] ) {
		job_button( 'look', __( 'Look again', 'openplug-cache' ) );
	}
	echo '</div></div>';
	settings()->close_panel();
}

/**
 * Goes back to the fonts of Google. The copies stay one more day, for the pages already open.
 */
function handle_fonts() {
	settings()->verify( 'openplug_cache_fonts' );
	settings()->update( array( 'fonts' => 0 ) );
	wp_clear_scheduled_hook( 'openplug_cache_fonts_gone' );
	wp_schedule_single_event( time() + DAY_IN_SECONDS, 'openplug_cache_fonts_gone' );
	settings()->finish( '', __( 'Done: the fonts come from Google again, as before. The copies are deleted tomorrow.', 'openplug-cache' ) );
}

/**
 * Clears the copies, from a button or from the toolbar.
 */
function handle_clear() {
	settings()->verify( 'openplug_cache_clear' );
	$url = isset( $_REQUEST['url'] ) && is_string( $_REQUEST['url'] ) ? esc_url_raw( wp_unslash( $_REQUEST['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( '' !== $url && Visitor::is_ours( $url ) ) {
		purge_url( explode( '#', $url )[0] );
		settings()->finish( '', __( 'The old copy of the page is gone. This is how it is now.', 'openplug-cache' ), 'success', array( 'look' => rawurlencode( $url ) ) );
	}
	purge_all();
	$back = wp_get_referer();
	if ( $back && 0 === strpos( $back, admin_url() ) && false === strpos( $back, 'page=openplug-cache' ) ) {
		set_transient( 'openplug_cache_note_' . get_current_user_id(), 1, MINUTE_IN_SECONDS );
		wp_safe_redirect( $back );
		exit;
	}
	settings()->finish( '', __( 'Every copy was cleared. Each page is made again when somebody opens it.', 'openplug-cache' ) );
}

/**
 * Tells that the copies were cleared, on the page of the dashboard where the toolbar was used.
 */
function print_cleared() {
	$name = 'openplug_cache_note_' . get_current_user_id();
	if ( get_transient( $name ) ) {
		delete_transient( $name );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Every copy was cleared. Each page is made again when somebody opens it.', 'openplug-cache' ) . '</p></div>';
	}
}
