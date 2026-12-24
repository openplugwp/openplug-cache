<?php
/**
 * The private trial: who runs the site sees it as visitors would get it, before they do.
 *
 * While it lasts, the pages this person opens are made as for somebody who is not logged in, with a bar on top that
 * asks whether everything looks right. Nobody else sees any difference, and nothing of it is ever kept.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_filter( 'determine_current_user', __NAMESPACE__ . '\\become_visitor', PHP_INT_MAX );
add_action( 'init', __NAMESPACE__ . '\\show_trial', PHP_INT_MIN );
add_action( 'admin_post_openplug_cache_trial', __NAMESPACE__ . '\\handle_trial' );

/**
 * The trial of a person, if there is one.
 *
 * @param int $user User.
 * @return array|null what (on: the copies; fonts; or one of improvements()) and until.
 */
function trial_of( $user ) {
	$trial = $user ? get_transient( 'openplug_cache_trial_' . (int) $user ) : null;
	// Somebody else may have switched it on for everybody in the meantime: there is nothing left to try.
	return is_array( $trial ) && isset( $trial['what'], $trial['until'] ) && $trial['until'] > time() && ! settings()->get( $trial['what'] ) ? $trial : null;
}

/**
 * Starts the trial of a person. It ends by itself after an hour.
 *
 * @param int    $user User.
 * @param string $what on, fonts or one of improvements().
 */
function start_trial( $user, $what ) {
	set_transient(
		'openplug_cache_trial_' . (int) $user,
		array(
			'what'  => $what,
			'until' => time() + HOUR_IN_SECONDS,
		),
		HOUR_IN_SECONDS
	);
}

/**
 * The trial this page is part of.
 *
 * @param array|null $set Starts it.
 * @return array|null what, until, user and cookie (the login, set aside).
 */
function trial( $set = null ) {
	static $trial = null;
	$trial = null === $set ? $trial : $set;
	return $trial;
}

/**
 * Whether the request is for a page of the site, as visitors open them. Drafts and page builders need the login.
 *
 * @return bool
 */
function is_visit() {
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only compared.
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || PHP_SAPI === 'cli' || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
		return false;
	}
	foreach ( array( 'preview', 'rest_route', 'customize_changeset_uuid', 'openplug_consent_trial', 'elementor-preview', 'fl_builder', 'vc_editable', 'et_fb', 'ct_builder', 'bricks', 'breakdance', 'builder' ) as $name ) {
		if ( isset( $_GET[ $name ] ) ) {
			return false;
		}
	}
	return ! preg_match( '~/wp-login\.php|/' . preg_quote( rest_get_url_prefix(), '~' ) . '(?:/|$)~', explode( '?', $_SERVER['REQUEST_URI'] )[0] );
	// phpcs:enable
}

/**
 * Forgets the login for this page, if its owner is trying the site.
 *
 * @param int|false $user Who is logged in.
 * @return int|false
 */
function become_visitor( $user ) {
	static $busy = false;
	if ( trial() ) {
		return 0;
	}
	if ( ! $user || $busy || ! is_visit() ) {
		return $user;
	}
	$busy  = true;
	$trial = trial_of( $user );
	if ( isset( $_GET['openplug-speed-look'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- It only takes the login away from this page.
		$trial = array(
			'what'  => 'look', // Our own look at the page, from the dashboard: see first.php.
			'until' => time() + MINUTE_IN_SECONDS,
		);
	}
	$trial = $trial && user_can( $user, 'manage_options' ) ? $trial : null;
	$busy  = false;
	if ( ! $trial ) {
		return $user;
	}
	$cookie = isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ? $_COOKIE[ LOGGED_IN_COOKIE ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Goes back as it came.
	unset( $_COOKIE[ LOGGED_IN_COOKIE ], $_COOKIE[ AUTH_COOKIE ], $_COOKIE[ SECURE_AUTH_COOKIE ] );
	trial(
		$trial + array(
			'user'   => (int) $user,
			'cookie' => $cookie,
		)
	);
	return 0;
}

/**
 * Prepares the bar, and the page to receive it.
 */
function show_trial() {
	wp_get_current_user(); // Now it is known who asks.
	$trial = trial();
	if ( ! $trial ) {
		return;
	}
	if ( 'look' === $trial['what'] ) {
		nocache_headers();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		return;
	}
	// The buttons of the bar are pressed by who is logged in.
	$_COOKIE[ LOGGED_IN_COOKIE ] = $trial['cookie'];
	wp_set_current_user( $trial['user'] );
	$nonce = wp_create_nonce( 'openplug_cache_trial' );
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	wp_set_current_user( 0 );
	ob_start(
		static function ( $html ) use ( $trial, $nonce ) {
			if ( false === stripos( $html, '</html>' ) || ! preg_match( '~<body\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i', $html, $body, PREG_OFFSET_CAPTURE ) ) {
				return $html;
			}
			$config = array( 'id' => get_current_blog_id() ) + site_config();
			request_file( $config, $why );
			$why = '' === $why ? why_not( $html, $config ) : $why;
			if ( ! headers_sent() ) {
				header( 'Cache-Control: no-store, private' );
			}
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions -- Known by every page cache.
			$at = $body[0][1] + strlen( $body[0][0] );
			return substr( $html, 0, $at ) . trial_bar( $trial, $nonce, $why, $html ) . substr( $html, $at );
		}
	);
}

/**
 * The bar on top of the pages being tried.
 *
 * @param array  $trial See trial().
 * @param string $nonce For its buttons.
 * @param string $why   Why this page would have no copy, or empty.
 * @param string $html  Page.
 * @return string
 */
function trial_bar( array $trial, $nonce, $why, $html ) {
	if ( 'fonts' === $trial['what'] ) {
		$found = fonts_in( $html );
		$left  = $found['lists'] || $found['files'] || $found['sheets'] || $found['script'];
		$text  = false !== strpos( $html, '/openplug-fonts/' ) ? __( 'The letters of this page come from your site.', 'openplug-cache' ) . ( $left ? ' ' . __( 'Something still asks Google: the page of the plugin says what.', 'openplug-cache' ) : '' ) : ( $left ? __( 'This page still asks Google for its fonts.', 'openplug-cache' ) : __( 'This page uses no fonts from Google.', 'openplug-cache' ) );
	} elseif ( isset( improvements()[ $trial['what'] ] ) ) {
		$text = trial_text( $trial['what'] );
	} elseif ( '' === $why ) {
		/* translators: %s: time, such as 0.84 s. */
		$text = sprintf( __( 'Visitors will get this page ready-made, and skip the %s WordPress needed now to make it.', 'openplug-cache' ), in_seconds( timer_float() ) );
	} else {
		$text = __( 'This page will be made new for each visitor, as now.', 'openplug-cache' ) . ' ' . reason_text( $why )[0];
	}
	$bar  = '<div id="openplug-cache-trial" role="region" aria-label="' . esc_attr__( 'Private trial', 'openplug-cache' ) . '"><style>#openplug-cache-trial{all:initial;position:sticky;top:0;left:0;z-index:2147483000;display:block;width:100%;box-sizing:border-box;padding:12px 16px;background:#1d2327;color:#fff;font:14px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;text-align:left}#openplug-cache-trial *{all:revert;box-sizing:border-box;font:inherit;color:inherit}#openplug-cache-trial style{display:none}#openplug-cache-trial form{display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;max-width:1200px;margin:0 auto}#openplug-cache-trial p{flex:1 1 320px;margin:0}#openplug-cache-trial strong{font-weight:600}#openplug-cache-trial button{min-height:40px;padding:8px 16px;border:1px solid #fff;border-radius:4px;background:transparent;color:#fff;cursor:pointer}#openplug-cache-trial button[value=yes]{background:#fff;color:#1d2327;font-weight:600}#openplug-cache-trial button:focus-visible{outline:3px solid #72aee6;outline-offset:2px}@media(max-width:600px){#openplug-cache-trial button{flex:1 1 40%;padding:8px}}@media print{#openplug-cache-trial{display:none}}</style>';
	$bar .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="openplug_cache_trial"><input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
	$bar .= '<p><strong>' . esc_html__( 'Private trial: only you see this.', 'openplug-cache' ) . '</strong> ' . esc_html( $text ) . ' ' . esc_html__( 'Look around: does everything look right? To try a form, use a private window.', 'openplug-cache' ) . '</p>';
	return $bar . '<button type="submit" name="answer" value="yes">' . esc_html__( 'Switch on for everybody', 'openplug-cache' ) . '</button><button type="submit" name="answer" value="no">' . esc_html__( 'Leave it off', 'openplug-cache' ) . '</button></form></div>';
}

/**
 * Address that starts a trial.
 *
 * @param string $what on, or one of improvements().
 * @return string
 */
function trial_url( $what = 'on' ) {
	return add_query_arg(
		array(
			'action'   => 'openplug_cache_trial',
			'answer'   => 'start',
			'what'     => $what,
			'_wpnonce' => wp_create_nonce( 'openplug_cache_trial' ),
		),
		admin_url( 'admin-post.php' )
	);
}

/**
 * Starts the trial, or ends it with an answer.
 */
function handle_trial() {
	settings()->verify( 'openplug_cache_trial' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$answer = isset( $_REQUEST['answer'] ) ? sanitize_key( $_REQUEST['answer'] ) : '';
	$what   = isset( $_REQUEST['what'] ) ? sanitize_key( $_REQUEST['what'] ) : 'on';
	// phpcs:enable
	$user = get_current_user_id();
	if ( 'start' === $answer ) {
		$what = isset( improvements()[ $what ] ) ? $what : 'on';
		if ( settings()->get( $what ) ) {
			settings()->finish( '', 'on' === $what ? __( 'The copies are on already, for everybody.', 'openplug-cache' ) : __( 'This is on already, for everybody.', 'openplug-cache' ), 'info' );
		}
		start_trial( $user, $what );
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
	$trial = trial_of( $user );
	delete_transient( 'openplug_cache_trial_' . $user );
	if ( ! $trial ) {
		settings()->finish( '', __( 'The trial was over already: it lasts an hour. Nothing has changed.', 'openplug-cache' ), 'warning' );
	}
	if ( 'yes' !== $answer ) {
		'frames' === $trial['what'] && delete_covers();
		if ( 'fonts' === $trial['what'] ) {
			settings()->finish( '', __( 'The trial is over. For your visitors nothing has changed: the fonts come from Google, as before.', 'openplug-cache' ), 'info' );
		}
		settings()->finish( '', __( 'The trial is over. For your visitors nothing has changed.', 'openplug-cache' ), 'info' );
	}
	if ( isset( improvements()[ $trial['what'] ] ) ) {
		settings()->update( array( $trial['what'] => 1 ) );
		/* translators: %s: name of an improvement, such as "Videos and maps on click". */
		settings()->finish( '', sprintf( __( 'On for everybody: %s. To go back, switch it off here below.', 'openplug-cache' ), improvements()[ $trial['what'] ]['title'] ) );
	}
	begin_job( 'fonts' === $trial['what'] ? 'copy' : 'faster' );
	settings()->finish( '' );
}
