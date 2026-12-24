<?php
/**
 * What an AI, or any other program, can do with the plugin. How it is reached is in actions.php.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * The actions of this plugin, besides those every plugin has.
 *
 * @return array[]
 */
function actions() {
	$address = array(
		'type'        => 'string',
		'description' => 'Address of a page of this site.',
	);
	return array(
		'look-at-page'        => array(
			'label'       => __( 'Is this page fast?', 'openplug-cache' ),
			'description' => 'Opens a page as a visitor does, more than once, and says how long the server takes, whether a ready-made copy is given and, if not, why.',
			'input'       => array( 'address' => $address ),
			'required'    => array( 'address' ),
			'returns'     => 'state (good, off, warning or bad), title, text (what happens and what to do), seconds, ready_made.',
			'run'         => static function ( $input ) {
				$url = our_address( $input['address'] );
				if ( is_wp_error( $url ) ) {
					return $url;
				}
				$look = look_at( $url );
				$say  = verdict( $look );
				return array(
					'state'      => $say['state'],
					'title'      => $say['title'],
					'text'       => wp_strip_all_tags( $say['text'] ),
					'seconds'    => round( (float) $look['seconds'], 3 ),
					'ready_made' => 'hit' === $look['state'],
				);
			},
		),
		'clear-pages'         => array(
			'silent'      => true, // It changes nothing of the site: not in the history.
			'label'       => __( 'Clear the ready-made pages', 'openplug-cache' ),
			'description' => 'Throws away the copies, of one page or of all: each is made again when somebody opens it. It is rarely needed, because pages that change are cleared by themselves. Use it when a change is not seen.',
			'kind'        => 'change',
			'input'       => array(
				'address' => array( 'description' => 'Address of one page. Without it, all of them.' ) + $address,
			),
			'returns'     => 'done, cleared (the address, or all).',
			'run'         => static function ( $input ) {
				if ( ! isset( $input['address'] ) ) {
					purge_all();
					return array(
						'done'    => true,
						'cleared' => 'all',
					);
				}
				$url = our_address( $input['address'] );
				if ( is_wp_error( $url ) ) {
					return $url;
				}
				purge_url( $url );
				return array(
					'done'    => true,
					'cleared' => $url,
				);
			},
		),
		'get-speed'           => array(
			'label'       => __( 'Times and numbers', 'openplug-cache' ),
			'description' => 'The times measured last, how many ready-made pages there are, and what could still show the pages sooner. The improvements are turned on only by the person, on the page of the plugin, where they try them first.',
			'returns'     => 'on, measured (when), pages: address, before and after (seconds of the server without and with the copy, null when not known); copies, bytes; improvements: name, on, title, text, useful (true, false or null when not known), found.',
			'run'         => __NAMESPACE__ . '\\act_speed',
		),
		'make-site-faster'    => array(
			'silent'      => true, // It changes nothing of the site: not in the history.
			'label'       => __( 'Make the site faster, or measure it', 'openplug-cache' ),
			'description' => 'Does a longer work, with checks: if something goes wrong the site goes back to how it was. It works for some seconds each time: repeat it with the same "work" while state is "running".',
			'kind'        => 'change',
			'input'       => array(
				'work' => array(
					'type'        => 'string',
					'enum'        => array( 'faster', 'measure', 'copy_fonts', 'stop' ),
					'description' => 'faster: times some pages, turns the ready-made pages on, checks that the site still answers, times again; the first thing to do on a new site. measure: only the times. copy_fonts: copies the fonts of Google to this site, so that visitors do not call Google. stop: stops the work, and puts back what it had changed.',
				),
			),
			'required'    => array( 'work' ),
			'returns'     => 'state (running, done, failed or stopped), steps_done, steps, message, note.',
			'run'         => __NAMESPACE__ . '\\act_work',
		),
		'turn-off-improvement' => array(
			'label'       => __( 'Turn off what shows the pages sooner', 'openplug-cache' ),
			'told'        => __( 'Improvement turned off', 'openplug-cache' ),
			'description' => 'Turns off one of the improvements given by get-speed. They are turned on only by the person, after trying them with their own eyes: send them to the page in "try_on".',
			'kind'        => 'change',
			'input'       => array(
				'name' => array(
					'type' => 'string',
					'enum' => array_keys( improvements() ),
				),
			),
			'required'    => array( 'name' ),
			'returns'     => 'done, try_on (page where the person can try it and switch it on again).',
			'run'         => static function ( $input ) {
				$was = (bool) settings()->get( $input['name'] );
				settings()->update( array( $input['name'] => 0 ) );
				'frames' === $input['name'] && delete_covers();
				return array(
					'done'   => $was,
					'try_on' => settings()->url( 'speed' ),
				);
			},
		),
		'check-copies'        => array(
			'label'       => __( 'Check that visitors get the copies', 'openplug-cache' ),
			'description' => 'Opens the home page as a visitor and says whether the ready-made pages really work. Do it after a change of the settings.',
			'returns'     => 'on, ok, text, problems: name, text.',
			'run'         => static function () {
				if ( ! settings()->get( 'on' ) ) {
					return array(
						'on'       => false,
						'ok'       => false,
						'text'     => 'The ready-made pages are off. Use make-site-faster to turn them on.',
						'problems' => array(),
					);
				}
				run_check();
				list( $text, $type ) = check_in_words();
				$problems            = array();
				foreach ( problems() as $problem ) {
					$problems[] = array(
						'name' => $problem['name'],
						'text' => wp_strip_all_tags( $problem['text'] ),
					);
				}
				return array(
					'on'       => true,
					'ok'       => 'success' === $type,
					'text'     => wp_strip_all_tags( $text ),
					'problems' => $problems,
				);
			},
		),
	);
}

/**
 * An address of this site, as it was asked.
 *
 * @param string $typed Address, or only its path.
 * @return string|\WP_Error
 */
function our_address( $typed ) {
	$typed = trim( $typed );
	$url   = 0 === strpos( $typed, '/' ) && 0 !== strpos( $typed, '//' ) ? home_url( $typed ) : $typed;
	$url   = explode( '#', esc_url_raw( $url ) )[0];
	return Visitor::is_ours( $url ) ? $url : new \WP_Error( 'openplug_elsewhere', 'This is not the address of a page of this site. Nothing has changed.', array( 'status' => 400 ) );
}

/**
 * Action: times and numbers.
 *
 * @return array
 */
function act_speed() {
	$speed                 = speed();
	list( $count, $bytes ) = usage();
	$pages                 = array();
	foreach ( $speed['pages'] as $url => $times ) {
		$pages[] = array(
			'address' => $url,
			'before'  => empty( $times['before'] ) ? null : round( (float) $times['before'], 3 ),
			'after'   => empty( $times['after'] ) ? null : round( (float) $times['after'], 3 ),
		);
	}
	$better = array();
	foreach ( improvements() as $name => $item ) {
		list( $useful, $found ) = gain_in_words( $name );
		$better[]               = array(
			'name'   => $name,
			'on'     => (bool) settings()->get( $name ),
			'title'  => $item['title'],
			'text'   => $item['text'],
			'useful' => $useful,
			'found'  => $found,
		);
	}
	return array(
		'on'           => (bool) settings()->get( 'on' ),
		'measured'     => $speed['time'] ? wp_date( 'Y-m-d H:i', (int) $speed['time'] ) : '',
		'pages'        => $pages,
		'copies'       => $count,
		'bytes'        => $bytes,
		'improvements' => $better,
	);
}

/**
 * Action: starts a job, or goes on with it.
 *
 * @param array $input Input.
 * @return array|\WP_Error
 */
function act_work( array $input ) {
	$names = array( 'copy_fonts' => 'copy' );
	$name  = isset( $names[ $input['work'] ] ) ? $names[ $input['work'] ] : $input['work'];
	$job   = job();
	if ( 'stop' === $name ) {
		stop_job();
		$job = job();
	} else {
		$going = 'running' === $job['state'];
		// Once "faster" finds the copies on, it only measures.
		if ( $going && $job['name'] !== $name && ! ( 'faster' === $name && 'measure' === $job['name'] ) ) {
			return new \WP_Error( 'openplug_busy', 'Another work is going on: ' . job_in_words( $job ) . '. Wait for it, or stop it. Nothing was started.', array( 'status' => 409 ) );
		}
		$going || begin_job( $name );
		$job = step_job( null, false, 20 );
	}
	return array(
		'state'      => $job['state'],
		'steps_done' => max( 0, $job['total'] - count( $job['todo'] ) ),
		'steps'      => $job['total'],
		'message'    => wp_strip_all_tags( 'stopped' === $job['state'] ? $job['note'] : job_in_words( $job ) ),
		'note'       => wp_strip_all_tags( $job['line'] ),
	);
}
