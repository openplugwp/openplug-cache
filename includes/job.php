<?php
/**
 * The long jobs, in small steps: "Make my site faster", measuring again, looking for fonts, copying them.
 *
 * The page carries them on while it is open (assets/admin.js); if it is closed, WordPress goes on by itself. When the
 * hosting does not let the site open its own pages, the browser of the owner makes the visits in place of the server.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_cache_job', __NAMESPACE__ . '\\go_on_with_job' );
add_action( 'wp_ajax_openplug_cache_job', __NAMESPACE__ . '\\handle_job' );
add_action( 'admin_post_openplug_cache_job', __NAMESPACE__ . '\\handle_job' );

/**
 * The most files a font can have: some alphabets have hundreds.
 */
const FONT_FILES = 400;

/**
 * The job as it is now, read again from the database: another request may be doing it.
 *
 * @return array state (none, running, done, failed or stopped), name (faster, measure, look or copy), todo (steps, each
 *               a word and what it is about), total, by (server or browser), user (who started it), trial (whether the
 *               fonts are only for who started it, for now), memory, why, url and button (what went wrong and what solves
 *               it), line (to add by hand to wp-config.php), note (good news, said once), started and touched.
 */
function job() {
	wp_cache_delete( 'openplug_cache_job', 'options' );
	$job = get_option( 'openplug_cache_job' );
	return ( is_array( $job ) ? $job : array() ) + array(
		'id'      => '',
		'state'   => 'none',
		'name'    => '',
		'todo'    => array(),
		'total'   => 0,
		'by'      => 'server',
		'user'    => 0,
		'trial'   => false,
		'memory'  => array(),
		'why'     => '',
		'url'     => '',
		'button'  => '',
		'line'    => '',
		'note'    => '',
		'started' => 0,
		'touched' => 0,
	);
}

/**
 * Starts a job, if none is under way.
 *
 * @param string $name  faster, measure, look or copy.
 * @param bool   $trial Whether the fonts are first only for who asks.
 * @return bool
 */
function begin_job( $name, $trial = false ) {
	if ( 'running' === job()['state'] ) {
		return false;
	}
	if ( ! in_array( settings()->get( '_setup' ), array( null, 'done' ), true ) ) {
		settings()->update( array( '_setup' => 'done' ) ); // From now on the page shows how the work goes.
	}
	$todo = array();
	if ( 'faster' === $name && settings()->get( 'on' ) ) {
		$name = 'measure'; // It is on already.
	}
	if ( 'faster' === $name || 'measure' === $name ) {
		$pages  = speed_pages( 3 );
		$before = 'faster' === $name ? 'before' : 'without';
		foreach ( array( $before, 'after' ) as $moment ) {
			if ( 'after' === $moment && 'faster' === $name ) {
				$todo[] = array( 'on', '' );
			}
			foreach ( $pages as $url ) {
				for ( $visit = 0; $visit < 3; $visit++ ) {
					$todo[] = array( $moment, $url );
				}
			}
		}
	} else {
		if ( 'look' === $name || ! fonts()['looked'] ) {
			foreach ( speed_pages( 12 ) as $url ) {
				$todo[] = array( 'look', $url );
			}
			$todo[] = array( 'found', '' );
		}
		if ( 'copy' === $name ) {
			$todo[] = array( 'choose', '' );
		}
	}
	$todo[] = array( 'end', '' );
	update_option(
		'openplug_cache_job',
		array(
			'id'      => wp_generate_password( 12, false ),
			'state'   => 'running',
			'name'    => $name,
			'todo'    => $todo,
			'total'   => count( $todo ),
			'user'    => get_current_user_id(),
			'trial'   => $trial,
			'started' => time(),
		),
		false
	);
	plan_job( 60 );
	return true;
}

/**
 * Plans to go on without who started it.
 *
 * @param int $seconds In how many seconds.
 */
function plan_job( $seconds ) {
	$planned = wp_next_scheduled( 'openplug_cache_job' );
	if ( $planned && $planned > time() + 20 ) {
		return;
	}
	wp_clear_scheduled_hook( 'openplug_cache_job' );
	wp_schedule_single_event( time() + $seconds, 'openplug_cache_job' );
}

/**
 * Forgets the job, when the plugin is turned off. What it had changed goes away with the rest.
 */
function forget_job() {
	wp_clear_scheduled_hook( 'openplug_cache_job' );
	wp_clear_scheduled_hook( 'openplug_cache_fonts_gone' );
	wp_clear_scheduled_hook( 'openplug_cache_covers' );
	wp_clear_scheduled_hook( 'openplug_cache_cloudflare' );
	if ( 'running' === job()['state'] ) {
		delete_option( 'openplug_cache_job' );
	}
}

/**
 * Ends a job that did not work.
 *
 * @param array  $job    Job.
 * @param string $why    What happened, whether something has changed, what to do.
 * @param string $url    Where the button leads. Empty: the job is offered again.
 * @param string $button Its words.
 * @return array
 */
function fail_job( array $job, $why, $url = '', $button = '' ) {
	return array(
		'state'  => 'failed',
		'todo'   => array(),
		'why'    => $why,
		'url'    => $url,
		'button' => $button,
		'memory' => array(),
	) + $job;
}

/**
 * Puts the settings back as they were before the job, and looks whether the files went back too.
 *
 * @param array $job Job.
 * @return string What to tell.
 */
function undo_job( array $job ) {
	if ( ! isset( $job['memory']['was'] ) ) {
		return __( 'Nothing has changed.', 'openplug-cache' );
	}
	settings()->update( $job['memory']['was'] );
	if ( ! settings()->get( 'on' ) ) {
		clearstatcache();
		if ( dropin_is_ours() || ( line_works( is_readable( wp_config() ) ? (string) file_get_contents( wp_config() ) : '' ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
			return __( 'We switched the copies off again, but WordPress could not take away one of its files: delete wp-content/advanced-cache.php, and the line that ends with “// OPSpeed” in wp-config.php.', 'openplug-cache' );
		}
	}
	return __( 'We switched the copies off again: the site is as it was before.', 'openplug-cache' );
}

/**
 * Adds what a page takes from Google to what the job remembers.
 *
 * @param array  $memory Memory.
 * @param string $html   Page.
 * @param string $url    Its address.
 * @return array
 */
function note_fonts( array $memory, $html, $url ) {
	$found           = fonts_in( $html );
	$memory         += array(
		'lists'  => array(),
		'files'  => array(),
		'sheets' => array(),
		'script' => false,
		'ours'   => array(),
		'read'   => array(),
	);
	$memory['read'][ $url ] = 1;
	$memory['script']       = $memory['script'] || $found['script'];
	foreach ( array( 'lists', 'files', 'sheets' ) as $kind ) {
		$memory[ $kind ] += array_fill_keys( $found[ $kind ], $url );
	}
	preg_match_all( '~/openplug-fonts/([a-f0-9]{32})\.~', $html, $ours );
	$memory['ours'] += array_fill_keys( $ours[1], $url );
	return note_gains( $memory, $html, $url );
}

/**
 * Saves what was found about the fonts.
 *
 * @param array $memory See note_fonts().
 * @param bool  $whole  Whether the site was looked at for its fonts. Otherwise it was only a few pages, which add
 *                      to what is known and take nothing away.
 */
function save_fonts( array $memory, $whole = true ) {
	if ( empty( $memory['read'] ) ) {
		return;
	}
	$fonts = fonts();
	foreach ( array( 'lists', 'files' ) as $kind ) {
		// Those in use from this site are not at Google any more, so the pages do not name them.
		$kept = array_filter(
			$fonts[ $kind ],
			static function ( $address ) use ( $memory, $whole ) {
				return ! $whole || isset( $memory['ours'][ md5( $address ) ] );
			},
			ARRAY_FILTER_USE_KEY
		);
		$fonts[ $kind ] = array_slice( $memory[ $kind ] + $kept, 0, 60, true );
	}
	$fonts['sheets'] = array_slice( $memory['sheets'] + ( $whole ? array() : $fonts['sheets'] ), 0, 20, true );
	$fonts['script'] = $memory['script'] || ( ! $whole && $fonts['script'] );
	if ( $whole ) {
		$fonts['looked'] = time();
		$fonts['read']   = count( $memory['read'] );
	}
	$fonts['left']   = count( $memory['lists'] ) + count( $memory['files'] ) + count( $memory['sheets'] ) + ( $memory['script'] ? 1 : 0 );
	$fonts['wrong']  = array_intersect_key( $fonts['wrong'], $fonts['lists'] + $fonts['files'] );
	update_option( 'openplug_cache_fonts', $fonts, false );
}

/**
 * Does the next step of a job.
 *
 * @param array      $job  Job.
 * @param array|null $seen What the browser saw, when it makes the visits.
 * @param bool       $page Whether somebody has the page open, and their browser can help.
 * @return array Job, after the step. "visit" is an address the browser has to open.
 */
function do_step( array $job, $seen, $page ) {
	list( $what, $about ) = $job['todo'][0];
	$home                 = home_url( '/' );
	unset( $job['visit'] );

	if ( in_array( $what, array( 'before', 'without', 'after' ), true ) ) {
		// An address nobody has opened before has no copy, and WordPress makes the page.
		$url = 'without' === $what ? add_query_arg( 'openplug-speed', wp_generate_password( 8, false ), $about ) : $about;
		if ( 'browser' === $job['by'] ) {
			if ( null === $seen ) {
				$job['visit'] = $url;
				return $job;
			}
			$visit = $seen;
		} else {
			$visit = visit( $url );
		}
		$times = isset( $job['memory']['times'][ $about ] ) ? $job['memory']['times'][ $about ] : array(
			'before' => array(),
			'after'  => array(),
			'why'    => '',
			'tries'  => 0,
		);
		$leave = static function ( $todo ) use ( $what, $about ) {
			return array_values(
				array_filter(
					$todo,
					static function ( $item ) use ( $what, $about ) {
						return $item !== array( $what, $about );
					}
				)
			);
		};
		if ( '' !== $visit['problem'] ) {
			if ( $page && 'server' === $job['by'] && empty( $job['memory']['times'] ) && in_array( $visit['problem'], array( 'closed', 'slow', 'refused' ), true ) ) {
				$job['by'] = 'browser'; // The hosting does not let the site open its own pages.
				return $job;
			}
			if ( 'after' === $what && isset( $job['memory']['was'] ) && in_array( $visit['problem'], array( 'closed', 'broken' ), true ) ) {
				$back = undo_job( $job );
				return fail_job( $job, __( 'With the copies on, your site did not answer as it should.', 'openplug-cache' ) . ' ' . $back . ' ' . Visitor::explain( $visit ) );
			}
			if ( $home === $about ) {
				$back = undo_job( $job );
				return fail_job( $job, $back . ' ' . Visitor::explain( $visit ) . ( 'browser' === $job['by'] ? ' ' . __( 'Your browser could not open them in its place either.', 'openplug-cache' ) : '' ) );
			}
			$job['todo'] = $leave( $job['todo'] ); // A page that leads elsewhere says nothing about the others.
			return $job;
		}
		array_shift( $job['todo'] );
		if ( 'after' !== $what ) {
			if ( 'without' !== $what || 'hit' !== $visit['state'] ) {
				$times['before'][] = $visit['seconds'];
			}
			if ( '' !== $visit['html'] ) {
				$job['memory'] = note_fonts( $job['memory'], $visit['html'], $about );
			}
		} elseif ( 'hit' === $visit['state'] ) {
			$times['after'][] = $visit['seconds'];
		} elseif ( in_array( $visit['why'], array( '', 'changed' ), true ) && '' !== $visit['state'] && $times['tries'] < 4 ) {
			// It has just made the copy: the next visit gets it.
			++$times['tries'];
			array_unshift( $job['todo'], array( $what, $about ) );
		} else {
			$times['why'] = '' === $visit['state'] ? 'away' : ( $visit['why'] ? $visit['why'] : 'changed' );
			$job['todo']  = $leave( $job['todo'] );
		}
		$job['memory']['times'][ $about ] = $times;
		return $job;
	}

	array_shift( $job['todo'] );
	switch ( $what ) {
		case 'on':
			return switch_on( $job );
		case 'look':
			$visit = visit( $about );
			if ( '' === $visit['problem'] ) {
				$job['memory'] = note_fonts( $job['memory'], $visit['html'], $about );
			} elseif ( $home === $about ) {
				return fail_job( $job, __( 'We could not read your pages, so we don’t know which fonts they use.', 'openplug-cache' ) . ' ' . Visitor::explain( $visit ) );
			}
			return $job;
		case 'found':
			save_fonts( $job['memory'] );
			save_gains( $job['memory'] );
			return $job;
		case 'choose':
			list( $folder ) = fonts_place();
			$steps          = array();
			foreach ( array_keys( fonts()['lists'] ) as $address ) {
				if ( ! is_file( $folder . '/' . md5( $address ) . '.css' ) ) {
					$steps[] = array( 'list', $address );
				}
			}
			foreach ( array_keys( fonts()['files'] ) as $address ) {
				$steps[] = array( 'file', $address );
			}
			$steps[] = array( 'use', '' );
			foreach ( speed_pages( 3 ) as $url ) {
				$steps[] = array( 'verify', $url );
			}
			$job['total'] += count( $steps );
			$job['memory'] = array( 'wrong' => array() );
			$job['todo']   = array_merge( $steps, $job['todo'] );
			return $job;
		case 'list':
			$list = fetch_font_list( $about );
			if ( ! is_wp_error( $list ) && count( $list['files'] ) > FONT_FILES ) {
				/* translators: %s: number of files. */
				$list = new \WP_Error( 'many', sprintf( __( 'It has %s files, too many to keep on a site. It goes on coming from Google.', 'openplug-cache' ), number_format_i18n( count( $list['files'] ) ) ) );
			}
			if ( is_wp_error( $list ) ) {
				$job['memory']['wrong'][ $about ] = $list->get_error_message();
				return $job;
			}
			$job['memory']['css'][ $about ] = $list['css'];
			$steps                          = array();
			foreach ( $list['files'] as $file ) {
				$steps[] = array( 'file', $file, $about );
			}
			$steps[]       = array( 'write', $about );
			$job['total'] += count( $steps );
			$job['todo']   = array_merge( $steps, $job['todo'] );
			return $job;
		case 'file':
			// $item[2] is the list it belongs to: once one file is missing, the font stays at Google whole.
			$list = isset( $job['now'][2] ) ? $job['now'][2] : $about;
			if ( ! isset( $job['memory']['wrong'][ $list ] ) ) {
				$size = fetch_font_file( $about );
				if ( is_wp_error( $size ) ) {
					$job['memory']['wrong'][ $list ] = $size->get_error_message();
				}
			}
			return $job;
		case 'write':
			if ( ! isset( $job['memory']['wrong'][ $about ] ) && ( ! prepare_fonts_folder() || ! write_file( fonts_place()[0] . '/' . md5( $about ) . '.css', $job['memory']['css'][ $about ] ) ) ) {
				$job['memory']['wrong'][ $about ] = __( 'WordPress cannot write in the folder of the uploads. Ask your hosting to allow it.', 'openplug-cache' );
			}
			unset( $job['memory']['css'][ $about ] );
			return $job;
		case 'use':
			return use_fonts( $job );
		case 'verify':
			$visit = visit( $about );
			if ( '' === $visit['problem'] ) {
				$job['memory'] = note_fonts( $job['memory'], $visit['html'], $about );
			}
			return $job;
	}
	return end_job( $job );
}

/**
 * Turns the copies on, and looks at once whether the site still answers and gives them. Otherwise it goes back.
 *
 * @param array $job Job.
 * @return array
 */
function switch_on( array $job ) {
	$broken = broken_files( true );
	if ( $broken ) {
		return array( 'line' => isset( $broken[0]['line'] ) ? $broken[0]['line'] : '' ) + fail_job( $job, $broken[0]['name'] . '. ' . __( 'Nothing has changed.', 'openplug-cache' ) . ' ' . $broken[0]['text'], 'plugins.php' === basename( $broken[0]['url'] ) ? $broken[0]['url'] : '', $broken[0]['link'] );
	}
	$new                  = array(
		'on'      => 1,
		'preload' => 1,
	);
	$server               = 'server' === $job['by'];
	$new                 += $server && reads_htaccess() && ( ! is_multisite() || is_main_site() ) ? array( 'browser' => 1 ) : array();
	$job['memory']['was'] = array_intersect_key( settings()->get(), $new );
	settings()->update( $new );
	$broken = broken_files();
	if ( $broken ) {
		$back = undo_job( $job );
		return fail_job( $job, $broken[0]['name'] . '. ' . $back . ' ' . $broken[0]['text'] );
	}
	if ( ! empty( $new['browser'] ) && ! has_browser_rules() ) {
		settings()->update( array( 'browser' => 0 ) ); // It can't write there: the setting must not say that it is on.
	}
	$visit = null;
	for ( $turn = 0; $server && $turn < 6; $turn++ ) {
		$turn && sleep( 1 ); // PHP may need a moment to read the new files.
		$visit = visit( home_url( '/' ) );
		if ( ( '' === $visit['problem'] && '' !== $visit['state'] ) || ( $turn > 1 && '' !== $visit['problem'] ) ) {
			break;
		}
	}
	if ( $visit && '' !== $visit['problem'] ) {
		$back = undo_job( $job );
		return fail_job( $job, __( 'With the copies on, your site did not answer as it should.', 'openplug-cache' ) . ' ' . $back . ' ' . Visitor::explain( $visit ) );
	}
	if ( $visit && '' === $visit['state'] ) {
		$back = undo_job( $job );
		return fail_job( $job, __( 'The copies did not come into play: something answers before them, often a cache that your hosting already has. If so, your site is served from there, and ours are not needed.', 'openplug-cache' ) . ' ' . $back );
	}
	return $job;
}

/**
 * Puts the fonts just copied to use: for everybody, or only for who wants to try them first.
 *
 * @param array $job Job.
 * @return array
 */
function use_fonts( array $job ) {
	$fonts          = fonts();
	list( $folder ) = fonts_place();
	$fonts['wrong'] = $job['memory']['wrong'];
	$fonts['copies'] = count( glob_in( $folder, '*.woff2' ) );
	$fonts['bytes']  = array_sum( array_map( 'filesize', glob_in( $folder, '*' ) ) );
	update_option( 'openplug_cache_fonts', $fonts, false );
	if ( ! font_names_found( true ) ) {
		$why = reset( $fonts['wrong'] );
		return fail_job( $job, $why ? $why . ' ' . __( 'Nothing has changed: the fonts still come from Google.', 'openplug-cache' ) : __( 'We found no fonts from Google to copy. Nothing has changed.', 'openplug-cache' ) );
	}
	wp_clear_scheduled_hook( 'openplug_cache_fonts_gone' );
	if ( $job['trial'] ) {
		start_trial( $job['user'], 'fonts' );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, 'openplug_cache_fonts_gone' );
		$job['todo'] = array( array( 'end', '' ) );
		return $job;
	}
	settings()->update( array( 'fonts' => 1 ) );
	purge_all(); // Also when only one more font was added, and no setting changed.
	return $job;
}

/**
 * Says how a job went.
 *
 * @param array $job Job.
 * @return array
 */
function end_job( array $job ) {
	$memory = $job['memory'];
	$job    = array(
		'state'  => 'done',
		'todo'   => array(),
		'memory' => array(),
	) + $job;
	if ( 'look' === $job['name'] ) {
		return $job; // The page says what was found.
	}
	if ( 'copy' === $job['name'] ) {
		if ( ! $job['trial'] ) {
			save_fonts( $memory, false );
			$left        = fonts()['left'] || fonts()['wrong'] || empty( $memory['read'] );
			$job['note'] = $left ? __( 'The fonts are on your site. Read here below what is still left.', 'openplug-cache' ) : __( 'Done. The pages we looked at no longer ask Google for fonts.', 'openplug-cache' );
		}
		return $job;
	}
	save_fonts( $memory, false );
	save_gains( $memory, false );
	$pages = array();
	$kept  = '';
	foreach ( $memory['times'] as $url => $times ) {
		$pages[ $url ] = array(
			'before' => $times['before'] ? middle( $times['before'] ) : 0,
			'after'  => $times['after'] ? middle( $times['after'] ) : 0,
			'why'    => $times['after'] ? '' : $times['why'],
		);
		$kept = '' === $kept && $times['after'] ? $url : $kept;
	}
	$home  = home_url( '/' );
	$first = isset( $pages[ $home ] ) ? $pages[ $home ] : reset( $pages );
	if ( '' === $kept && isset( $memory['was'] ) ) {
		$back = undo_job( array( 'memory' => $memory ) + $job );
		return fail_job( $job, __( 'None of the pages we tried can be kept ready.', 'openplug-cache' ) . ' ' . reason_text( $first['why'], true )[0] . ' ' . $back );
	}
	update_option(
		'openplug_cache_speed',
		array(
			'time'  => time(),
			'by'    => $job['by'],
			'pages' => $pages,
		),
		false
	);
	save_check(
		array(
			'state' => '' !== $kept ? 'hit' : ( 'away' === $first['why'] ? 'away' : 'miss' ),
			'url'   => '' !== $kept ? $kept : $home,
			'why'   => '' !== $kept ? '' : $first['why'],
			'home'  => $first['why'],
			'by'    => $job['by'],
		)
	);
	$main = main_speed();
	if ( 'faster' === $job['name'] && $main ) {
		$before = in_seconds( $main['before'] );
		$after  = in_seconds( $main['after'] );
		/* translators: 1: time before, 2: time now, such as 0.02 s. */
		$job['note'] = $main['after'] < 0.8 * $main['before'] ? sprintf( __( 'Ready. Your server took %1$s to send a page, now it takes %2$s.', 'openplug-cache' ), $before, $after ) : sprintf( __( 'Ready. Your server was already fast: %1$s before, %2$s now. The copies help most when many people come together.', 'openplug-cache' ), $before, $after );
	}
	return $job;
}

/**
 * Goes on for a moment. Only one request at a time does.
 *
 * @param array|null $seen    What the browser saw.
 * @param bool       $page    Whether somebody has the page open.
 * @param float      $seconds For how long.
 * @return array Job.
 */
function step_job( $seen = null, $page = false, $seconds = 1.0 ) {
	global $wpdb;
	$lock  = md5( DB_NAME . $wpdb->prefix . 'openplug_cache_job' ); // Many sites can share one server of databases.
	$quiet = $wpdb->suppress_errors();
	$turn  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ); // phpcs:ignore WordPress.DB
	$wpdb->suppress_errors( $quiet );
	if ( '0' === $turn ) {
		return job();
	}
	$end = microtime( true ) + $seconds;
	$job = job();
	while ( 'running' === $job['state'] && $job['todo'] ) {
		$id         = $job['id'];
		$job['now'] = $job['todo'][0];
		$next       = do_step( $job, $seen, $page );
		$seen       = null;
		$now        = job();
		if ( $now['id'] !== $id || 'running' !== $now['state'] ) {
			// Stopped while the step was going on: what it turned on goes back.
			if ( 'running' === $next['state'] && isset( $next['memory']['was'] ) && ! isset( $now['memory']['was'] ) && $now['id'] === $id ) {
				undo_job( $next );
			}
			$job = $now;
			break;
		}
		$visit = isset( $next['visit'] ) ? $next['visit'] : '';
		unset( $next['visit'], $next['now'] );
		$next['touched'] = time();
		update_option( 'openplug_cache_job', $next, false );
		$job = $next;
		if ( 'running' !== $job['state'] ) {
			wp_clear_scheduled_hook( 'openplug_cache_job' );
			break;
		}
		if ( '' !== $visit ) {
			$job['visit'] = $visit;
			break;
		}
		if ( microtime( true ) > $end || ( $job['todo'] && 'on' === $job['todo'][0][0] ) ) {
			break; // What changes the site has a request of its own.
		}
	}
	if ( 'running' === $job['state'] ) {
		plan_job( 60 );
	}
	if ( '1' === $turn ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB
	}
	return $job;
}

/**
 * Goes on when nobody is looking.
 */
function go_on_with_job() {
	$job = job();
	if ( 'running' !== $job['state'] ) {
		return;
	}
	if ( 'browser' === $job['by'] || $job['touched'] > time() - 15 || PHP_SAPI === 'cli' ) {
		if ( 'browser' === $job['by'] && $job['touched'] < time() - 10 * MINUTE_IN_SECONDS ) {
			stop_job(); // It needs the browser of who started it, who went away.
			return;
		}
		plan_job( 60 ); // Somebody has the page open. From the command line, the files could belong to another user.
		return;
	}
	$end = time() + 20;
	do {
		$job = step_job( null, false, 5 );
		usleep( 300000 );
	} while ( 'running' === $job['state'] && time() < $end );
	'running' === $job['state'] && plan_job( 30 );
}

/**
 * Stops. If the copies were just turned on, and nobody has seen yet whether they work, they go off again.
 */
function stop_job() {
	$job = job();
	if ( 'running' !== $job['state'] ) {
		return;
	}
	$back = undo_job( $job );
	update_option(
		'openplug_cache_job',
		array(
			'state'  => 'stopped',
			'todo'   => array(),
			'memory' => array(),
			'note'   => __( 'Stopped.', 'openplug-cache' ) . ' ' . $back,
		) + $job,
		false
	);
	wp_clear_scheduled_hook( 'openplug_cache_job' );
}

/**
 * Says what a job is doing.
 *
 * @param array $job Job.
 * @return string
 */
function job_in_words( array $job ) {
	if ( 'running' !== $job['state'] || ! $job['todo'] ) {
		return 'failed' === $job['state'] ? $job['why'] : __( 'Done.', 'openplug-cache' );
	}
	list( $what, $about ) = $job['todo'][0];
	$path                 = rawurldecode( (string) wp_parse_url( $about, PHP_URL_PATH ) );
	$name                 = home_url( '/' ) === $about ? __( 'the home page', 'openplug-cache' ) : $path;
	switch ( $what ) {
		case 'before':
		case 'without':
			/* translators: %s: address of a page. */
			return sprintf( __( 'Timing how long WordPress takes to make %s', 'openplug-cache' ), $name );
		case 'on':
			return __( 'Switching the copies on, and looking whether the site answers', 'openplug-cache' );
		case 'after':
			/* translators: %s: address of a page. */
			return sprintf( __( 'Timing the ready-made copy of %s', 'openplug-cache' ), $name );
		case 'look':
			/* translators: %s: address of a page. */
			return sprintf( __( 'Looking for fonts in %s', 'openplug-cache' ), $name );
		case 'list':
			/* translators: %s: names of fonts. */
			return sprintf( __( 'Asking Google for %s', 'openplug-cache' ), implode( ', ', font_names( $about ) ) );
		case 'file':
		case 'write':
			return __( 'Copying the files of the fonts', 'openplug-cache' );
		case 'use':
		case 'verify':
			return __( 'Looking whether your pages take them from here', 'openplug-cache' );
	}
	return __( 'Almost done', 'openplug-cache' );
}

/**
 * Answers to the page: start, one more step, stop.
 */
function handle_job() {
	settings()->verify( 'openplug_cache_job' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$what  = isset( $_POST['what'] ) ? sanitize_key( $_POST['what'] ) : '';
	$name  = isset( $_POST['job'] ) ? sanitize_key( $_POST['job'] ) : '';
	$trial = isset( $_POST['trial'] );
	$seen  = isset( $_POST['seen'] ) && is_string( $_POST['seen'] ) ? json_decode( wp_unslash( $_POST['seen'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Each value is cleaned below.
	// phpcs:enable
	$job = job();
	if ( 'start' === $what && in_array( $name, array( 'faster', 'measure', 'look', 'copy' ), true ) ) {
		begin_job( $name, $trial );
	} elseif ( 'stop' === $what ) {
		stop_job();
	} elseif ( 'step' === $what ) {
		if ( is_array( $seen ) && 'browser' === $job['by'] ) {
			$status = isset( $seen['status'] ) ? (int) $seen['status'] : 0;
			$text   = static function ( $key ) use ( $seen ) {
				return isset( $seen[ $key ] ) && is_string( $seen[ $key ] ) ? $seen[ $key ] : '';
			};
			$seen   = array(
				'seconds' => isset( $seen['seconds'] ) && is_numeric( $seen['seconds'] ) ? max( 0.0, min( 60.0, (float) $seen['seconds'] ) ) : 0.0,
				'state'   => sanitize_key( $text( 'state' ) ),
				'why'     => clean_why( $text( 'why' ) ),
				'html'    => '',
				'status'  => $status,
				'detail'  => (string) $status,
				'problem' => ! $status ? 'closed' : ( 401 === $status ? 'password' : ( $status >= 500 ? 'broken' : ( $status >= 400 ? ( in_array( $status, array( 403, 406, 429 ), true ) ? 'refused' : 'other' ) : '' ) ) ),
			);
		} else {
			$seen = null;
		}
		$job = wp_doing_ajax() ? step_job( $seen, true ) : step_job( null, false, 20 );
	}
	if ( ! wp_doing_ajax() ) {
		settings()->finish( '' );
	}
	$visit = isset( $job['visit'] ) ? $job['visit'] : '';
	$job   = 'step' === $what ? $job : job();
	wp_send_json_success(
		array(
			'state'   => $job['state'],
			'done'    => max( 0, $job['total'] - count( $job['todo'] ) ),
			'total'   => $job['total'],
			'message' => job_in_words( $job ),
			'visit'   => $visit,
			'ask'     => '' !== $visit ? ask_token() : '',
		)
	);
}

/**
 * Prints how far a job is, with the button that stops it. Prints nothing when none is under way.
 *
 * @param string[] $names The jobs that belong here.
 * @return bool Whether it printed something.
 */
function render_progress( array $names ) {
	$job = job();
	if ( 'running' !== $job['state'] || ! in_array( $job['name'], $names, true ) ) {
		return false;
	}
	$data = array(
		'url'   => admin_url( 'admin-ajax.php' ),
		'nonce' => wp_create_nonce( 'openplug_cache_job' ),
		'back'  => page_url(),
		'lost'  => __( 'The connection was lost. The work goes on by itself on your site: come back in a few minutes.', 'openplug-cache' ),
	);
	echo '<div class="openplug-cache-job" data-openplug-job="' . esc_attr( wp_json_encode( $data ) ) . '"><progress max="' . (int) max( 1, $job['total'] ) . '" value="' . (int) max( 0, $job['total'] - count( $job['todo'] ) ) . '" aria-label="' . esc_attr__( 'How far it is', 'openplug-cache' ) . '"></progress><p role="status">' . esc_html( job_in_words( $job ) ) . '…</p>';
	settings()->open_form( 'openplug_cache_job' );
	echo '<p><button type="submit" name="what" value="step" class="button hide-if-js">' . esc_html__( 'Go on', 'openplug-cache' ) . '</button> <button type="submit" name="what" value="stop" class="button">' . esc_html__( 'Stop', 'openplug-cache' ) . '</button> <span class="description">' . esc_html( 'browser' === $job['by'] ? __( 'Keep this page open: your browser does the work.', 'openplug-cache' ) : __( 'You can close this page: it goes on by itself.', 'openplug-cache' ) ) . '</span></p></form></div>';
	return true;
}

/**
 * Prints why the last job did not work, for a day or until the next one.
 *
 * @param string[] $names The jobs that belong here.
 */
function render_failure( array $names ) {
	$job = job();
	if ( 'failed' !== $job['state'] || ! in_array( $job['name'], $names, true ) || $job['touched'] < time() - DAY_IN_SECONDS ) {
		return;
	}
	echo '<div class="notice notice-error inline"><p>' . esc_html( $job['why'] ) . '</p>';
	if ( '' !== $job['line'] ) {
		echo '<p>';
		settings()->copy( $job['line'], __( 'Copy the line for wp-config.php', 'openplug-cache' ) );
		echo '</p>';
	}
	if ( '' !== $job['url'] ) {
		echo '<p><a class="button" href="' . esc_url( $job['url'] ) . '">' . esc_html( $job['button'] ) . '</a></p>';
	}
	echo '</div>';
}

/**
 * Prints the good news of the last job, once.
 */
function render_job_note() {
	$job = job();
	if ( 'running' === $job['state'] || '' === $job['note'] ) {
		return;
	}
	echo '<div class="notice notice-' . ( 'done' === $job['state'] ? 'success' : 'info' ) . ' inline" role="status"><p>' . esc_html( $job['note'] ) . '</p></div>';
	update_option( 'openplug_cache_job', array( 'note' => '' ) + $job, false );
}
