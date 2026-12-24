<?php
/**
 * Makes the copies again after a clear, a few at a time.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_cache_preload', __NAMESPACE__ . '\\preload' );

/**
 * Plans the work for a minute from now, so that several changes in a row count once.
 */
function schedule_preload() {
	if ( ! settings()->get( 'on' ) || ! settings()->get( 'preload' ) ) {
		return;
	}
	delete_option( 'openplug_cache_queue' );
	wp_clear_scheduled_hook( 'openplug_cache_preload' );
	wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'openplug_cache_preload' );
}

/**
 * Visits the next pages, for at most 15 seconds, then plans the rest.
 */
function preload() {
	$queue = get_option( 'openplug_cache_queue' );
	if ( ! is_array( $queue ) ) {
		$ids   = get_posts(
			array(
				'post_type'   => array_values( get_post_types( array( 'public' => true, 'exclude_from_search' => false ) ) ),
				'post_status' => 'publish',
				'numberposts' => 500,
				'orderby'     => 'modified',
				'fields'      => 'ids',
			)
		);
		$queue = array_values( array_unique( array_merge( array( home_url( '/' ) ), array_map( 'get_permalink', $ids ) ) ) );
	}
	$config = engine_config();
	$end    = time() + 15;
	while ( $queue && time() < $end ) {
		$url = array_shift( $queue );
		// Some links lead to other sites, and an address with a query has no copy.
		if ( ! isset( $config['sites'][ host_of( $url ) ] ) || false !== strpos( $url, '?' ) ) {
			continue;
		}
		$started = microtime( true );
		wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'OPSpeed preload',
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions -- WordPress filter for requests to the same site.
			)
		);
		// As long to rest as to work: visitors come first.
		usleep( (int) ( 1000000 * min( 5, microtime( true ) - $started ) ) );
	}
	// If the cache was cleared in the meantime, the work starts again from the first page.
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'cron', 'options' );
	if ( wp_next_scheduled( 'openplug_cache_preload' ) ) {
		return;
	}
	if ( $queue ) {
		update_option( 'openplug_cache_queue', $queue, false );
		wp_schedule_single_event( time() + 30, 'openplug_cache_preload' );
	} else {
		delete_option( 'openplug_cache_queue' );
	}
}
