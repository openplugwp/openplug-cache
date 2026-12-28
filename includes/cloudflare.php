<?php
/**
 * Cloudflare, when it keeps copies of the pages too: after a change its copies must go away with ours.
 *
 * Most sites behind Cloudflare don't need this, because it keeps only pictures, styles and scripts. So we look at what
 * it says when it sends one of our pages, and show the connection only if it keeps those as well.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_cache_cloudflare', __NAMESPACE__ . '\\handle_cloudflare' );
add_action( 'wp_ajax_openplug_cache_edge', __NAMESPACE__ . '\\handle_edge' );
add_action( 'openplug_cache_cleared', __NAMESPACE__ . '\\clear_cloudflare', 10, 0 );
add_action( 'openplug_cache_cleared_url', __NAMESPACE__ . '\\clear_cloudflare' );
add_action( 'openplug_cache_cloudflare', __NAMESPACE__ . '\\clear_cloudflare_again' );

/**
 * What we know about Cloudflare on this site.
 *
 * @return array looked (when, 0: never), keeps (whether it keeps the pages), token, zone and name (of the site at
 *               Cloudflare), since (when it was connected) and problem (why the last clearing did not work).
 */
function cloudflare() {
	$cloudflare = get_option( 'openplug_cache_cloudflare' );
	return ( is_array( $cloudflare ) ? $cloudflare : array() ) + array(
		'looked'  => 0,
		'keeps'   => false,
		'token'   => '',
		'zone'    => '',
		'name'    => '',
		'since'   => 0,
		'problem' => '',
	);
}

/**
 * Changes what we know.
 *
 * @param array $values Values.
 */
function update_cloudflare( array $values ) {
	update_option( 'openplug_cache_cloudflare', $values + cloudflare(), false );
}

/**
 * Reads, from what comes with a page, whether Cloudflare keeps it.
 *
 * @param string $status Its header cf-cache-status. Empty when the page did not come through Cloudflare.
 */
function note_cloudflare( $status ) {
	if ( '' === $status ) {
		return; // The site may reach itself without going through it: that says nothing.
	}
	update_cloudflare(
		array(
			'looked' => time(),
			// DYNAMIC and BYPASS: it asks us each time.
			'keeps'  => in_array( strtoupper( $status ), array( 'HIT', 'MISS', 'EXPIRED', 'STALE', 'REVALIDATED', 'UPDATING' ), true ),
		)
	);
}

/**
 * Asks something to Cloudflare. Only after the owner has connected it.
 *
 * @param string     $token Key.
 * @param string     $path  Path, after /client/v4/.
 * @param array|null $body  What to send. Null only reads.
 * @return array|\WP_Error The result, or what happened in words.
 */
function ask_cloudflare( $token, $path, $body = null ) {
	$response = wp_safe_remote_request(
		'https://api.cloudflare.com/client/v4/' . $path,
		array(
			'method'      => null === $body ? 'GET' : 'POST',
			'timeout'     => 8,
			'redirection' => 0,
			'user-agent'  => 'OPSpeed/' . VERSION,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		) + ( null === $body ? array() : array( 'body' => wp_json_encode( $body ) ) )
	);
	if ( is_wp_error( $response ) ) {
		/* translators: %s: message of the server. */
		return new \WP_Error( 'closed', sprintf( __( 'Your server could not reach Cloudflare: %s', 'openplug-cache' ), $response->get_error_message() ) );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( in_array( $status, array( 400, 401, 403 ), true ) ) {
		return new \WP_Error( 'refused', __( 'Cloudflare does not accept the key, or the key may not do this. Make a new one with the two permissions written here below.', 'openplug-cache' ) );
	}
	if ( 429 === $status ) {
		return new \WP_Error( 'busy', __( 'Cloudflare has had too many requests in a short time. We try again by ourselves in a few minutes.', 'openplug-cache' ) );
	}
	if ( 200 !== $status || ! is_array( $answer ) || empty( $answer['success'] ) ) {
		/* translators: %s: number of an error, such as 500. */
		return new \WP_Error( 'status', sprintf( __( 'Cloudflare answered with an error (%s).', 'openplug-cache' ), $status ) );
	}
	return isset( $answer['result'] ) && is_array( $answer['result'] ) ? $answer['result'] : array();
}

/**
 * Finds this site at Cloudflare. There it has the name of the domain, without what comes before it.
 *
 * @param string $token Key.
 * @return array|\WP_Error id and name.
 */
function find_zone( $token ) {
	$parts = explode( '.', (string) preg_replace( '~:\d+$~', '', host_of( home() ) ) );
	while ( count( $parts ) > 1 ) {
		$name  = implode( '.', $parts );
		$found = ask_cloudflare( $token, 'zones?name=' . rawurlencode( $name ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( isset( $found[0]['id'] ) && is_string( $found[0]['id'] ) && preg_match( '~^[a-f0-9]{32}$~', $found[0]['id'] ) ) {
			return array(
				'id'   => $found[0]['id'],
				'name' => $name,
			);
		}
		array_shift( $parts );
	}
	return new \WP_Error( 'none', __( 'The key works, but it does not see this site. When you make it, choose this site, or all of them, under “Zone Resources”.', 'openplug-cache' ) );
}

/**
 * Has Cloudflare throw away its copies, once at the end of this request.
 *
 * @param string $url One address, or empty for all.
 */
function clear_cloudflare( $url = '' ) {
	static $urls = array(), $all = false, $planned = false;
	if ( '' === cloudflare()['zone'] ) {
		return;
	}
	$all          = $all || '' === $url;
	$urls[ $url ] = 1;
	if ( $planned ) {
		return;
	}
	$planned = true;
	$send    = static function () use ( &$urls, &$all, &$planned ) {
		$list    = $all ? array() : array_map( 'strval', array_keys( $urls ) );
		$urls    = array();
		$all     = false;
		$planned = false;
		send_to_cloudflare( $list );
	};
	// Ours are cleared at 100, at the end of the request: see clear_soon().
	if ( did_action( 'shutdown' ) && ! doing_action( 'shutdown' ) ) {
		$send();
	} else {
		add_action( 'shutdown', $send, 200 );
	}
}

/**
 * Asks to throw away some copies, or all. If it does not work, says so and tries again.
 *
 * @param string[] $urls Addresses. Empty for all.
 */
function send_to_cloudflare( array $urls ) {
	$cloudflare = cloudflare();
	$problem    = '';
	// It takes thirty addresses at a time. With many, all of them is one request.
	foreach ( ! $urls || count( $urls ) > 90 ? array( null ) : array_chunk( $urls, 30 ) as $some ) {
		$answer = ask_cloudflare( $cloudflare['token'], 'zones/' . $cloudflare['zone'] . '/purge_cache', null === $some ? array( 'purge_everything' => true ) : array( 'files' => $some ) );
		if ( is_wp_error( $answer ) ) {
			$problem = $answer->get_error_message();
			break;
		}
	}
	if ( $problem !== $cloudflare['problem'] ) {
		update_cloudflare( array( 'problem' => $problem ) );
	}
	if ( '' !== $problem && ! wp_next_scheduled( 'openplug_cache_cloudflare' ) ) {
		// Not at every minute: with a key that was taken away, it would go on for ever.
		wp_schedule_single_event( time() + ( doing_action( 'openplug_cache_cloudflare' ) ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS ), 'openplug_cache_cloudflare' );
	}
}

/**
 * Tries again after a clearing that did not work. All of them: we no longer know which ones were left.
 */
function clear_cloudflare_again() {
	if ( '' !== cloudflare()['zone'] ) {
		send_to_cloudflare( array() );
	}
}

/**
 * Connects Cloudflare, or forgets it.
 */
function handle_cloudflare() {
	settings()->verify( 'openplug_cache_cloudflare' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$what  = isset( $_POST['what'] ) ? sanitize_key( $_POST['what'] ) : '';
	$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';
	// phpcs:enable
	if ( 'forget' === $what ) {
		wp_clear_scheduled_hook( 'openplug_cache_cloudflare' );
		update_cloudflare(
			array(
				'token'   => '',
				'zone'    => '',
				'name'    => '',
				'since'   => 0,
				'problem' => '',
			)
		);
		settings()->finish( '', __( 'Disconnected, and the key is deleted from this site. Delete it at Cloudflare too, in “API Tokens”.', 'openplug-cache' ) );
	}
	if ( 'again' === $what ) {
		clear_cloudflare_again();
		$problem = cloudflare()['problem'];
		settings()->finish( '', '' === $problem ? __( 'Done: Cloudflare has thrown its copies away.', 'openplug-cache' ) : $problem, '' === $problem ? 'success' : 'error' );
	}
	if ( ! preg_match( '~^[\w\-]{20,200}$~', $token ) ) {
		settings()->finish( '', __( 'This does not look like a key of Cloudflare: it is a long word with letters and numbers. Nothing has changed.', 'openplug-cache' ), 'error' );
	}
	$zone = find_zone( $token );
	// The only way to know whether the key may clear is to clear.
	$try = is_wp_error( $zone ) ? $zone : ask_cloudflare( $token, 'zones/' . $zone['id'] . '/purge_cache', array( 'purge_everything' => true ) );
	if ( is_wp_error( $try ) ) {
		settings()->finish( '', $try->get_error_message() . ' ' . __( 'Nothing has changed.', 'openplug-cache' ), 'error' );
	}
	update_cloudflare(
		array(
			'token'   => $token,
			'zone'    => $zone['id'],
			'name'    => $zone['name'],
			'since'   => time(),
			'problem' => '',
		)
	);
	settings()->finish( '', __( 'Connected. We have just cleared its copies to try, and it worked: from now on, when a page changes, both copies go away.', 'openplug-cache' ) );
}

/**
 * The browser of the owner tells what came with a page: the site may reach itself without going through Cloudflare.
 */
function handle_edge() {
	settings()->verify( 'openplug_cache_edge' );
	$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	$before = cloudflare()['keeps'];
	note_cloudflare( '' !== $status ? $status : 'dynamic' );
	wp_send_json_success( array( 'changed' => cloudflare()['keeps'] !== $before ) );
}

/**
 * Prints the connection, only when it is of use. Otherwise, at most, asks the browser to look.
 */
function render_cloudflare() {
	$cloudflare = cloudflare();
	if ( ! settings()->get( 'on' ) && '' === $cloudflare['zone'] ) {
		return;
	}
	if ( isset( $_SERVER['HTTP_CF_RAY'] ) && $cloudflare['looked'] < time() - DAY_IN_SECONDS ) {
		$data = array(
			'url'   => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'openplug_cache_edge' ),
			'page'  => home_url( '/' ),
		);
		echo '<div hidden data-openplug-edge="' . esc_attr( wp_json_encode( $data ) ) . '"></div>';
	}
	if ( '' === $cloudflare['zone'] && ! $cloudflare['keeps'] ) {
		return;
	}
	settings()->open_panel( __( 'Cloudflare', 'openplug-cache' ), '' !== $cloudflare['zone'] ? __( 'When a page changes, its copy at Cloudflare goes away together with ours.', 'openplug-cache' ) : __( 'Cloudflare, in front of your site, keeps copies of your pages too. When you change something we clear ours, but its copies stay, and visitors may go on seeing the old page.', 'openplug-cache' ), false, 'openplug-cache-cloudflare' );
	echo '<div class="openplug-cache-in">';
	if ( '' !== $cloudflare['zone'] ) {
		if ( '' !== $cloudflare['problem'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( __( 'The last clearing did not work, so visitors may see old pages.', 'openplug-cache' ) . ' ' . $cloudflare['problem'] ) . '</p></div>';
		}
		/* translators: 1: name of the site, 2: date. */
		echo '<p>' . esc_html( sprintf( __( 'Connected to %1$s since %2$s.', 'openplug-cache' ), $cloudflare['name'], wp_date( (string) get_option( 'date_format' ), $cloudflare['since'] ) ) . ( settings()->get( 'on' ) ? '' : ' ' . __( 'It works while the ready-made pages are on.', 'openplug-cache' ) ) ) . '</p>';
		settings()->open_form( 'openplug_cache_cloudflare' );
		echo '<div class="openplug-cache-more">';
		if ( '' !== $cloudflare['problem'] ) {
			echo '<button type="submit" class="button button-primary" name="what" value="again">' . esc_html__( 'Try again', 'openplug-cache' ) . '</button> ';
		}
		echo '<button type="submit" class="button" name="what" value="forget">' . esc_html__( 'Disconnect', 'openplug-cache' ) . '</button></div></form>';
		if ( '' === $cloudflare['problem'] ) {
			echo '</div>';
			settings()->close_panel();
			return;
		}
	}
	// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link to press: nothing is loaded from there.
	echo '<ol class="openplug-cache-plan"><li><a href="https://dash.cloudflare.com/profile/api-tokens" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open “API Tokens” at Cloudflare', 'openplug-cache' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'openplug-cache' ) . '</span></a>. ' . esc_html__( 'Press “Create Token”, then “Create Custom Token”.', 'openplug-cache' ) . '</li><li>' . esc_html__( 'Give it two permissions: “Zone, Cache Purge, Purge” and “Zone, Zone, Read”. It can do nothing else.', 'openplug-cache' ) . '</li><li>' . esc_html__( 'Create it, copy the key and paste it here.', 'openplug-cache' ) . '</li></ol>';
	settings()->open_form( 'openplug_cache_cloudflare' );
	echo '<input type="hidden" name="what" value="connect"><p><label for="openplug-cache-token"><strong>' . esc_html__( 'Key', 'openplug-cache' ) . '</strong></label><br><input type="password" id="openplug-cache-token" name="token" class="regular-text" autocomplete="off" spellcheck="false" required></p><p><button type="submit" class="button button-primary">' . esc_html__( 'Connect Cloudflare', 'openplug-cache' ) . '</button></p><p class="description">' . esc_html__( 'To try the key we clear its copies once. Your server sends Cloudflare the addresses of the pages that change, and nothing about your visitors.', 'openplug-cache' ) . '</p></form></div>';
	settings()->close_panel();
}
