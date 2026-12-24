<?php
/**
 * What comes here from other plugins. The page that does it is in move.php.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Page caches: two together serve old pages.
 *
 * @return array[] See sdk/INTERFACE.md.
 */
function moves() {
	return Move::same(
		array(
			'WP Rocket' => array( 'wp-rocket/wp-rocket.php' ),
			'W3 Total Cache' => array( 'w3-total-cache/w3-total-cache.php' ),
			'WP Super Cache' => array( 'wp-super-cache/wp-cache.php' ),
			'WP Fastest Cache' => array( 'wp-fastest-cache/wpFastestCache.php' ),
			'LiteSpeed Cache' => array( 'litespeed-cache/litespeed-cache.php' ),
			'Cache Enabler' => array( 'cache-enabler/cache-enabler.php' ),
			'Hummingbird' => array( 'hummingbird-performance/wp-hummingbird.php' ),
			'Breeze' => array( 'breeze/breeze.php' ),
			'SiteGround Speed Optimizer' => array( 'sg-cachepress/sg-cachepress.php' ),
			'Autoptimize' => array( 'autoptimize/autoptimize.php' ),
		),
		__( 'There is nothing to copy: a cache fills up again by itself. Its exceptions, if you wrote some, go in the settings by hand.', 'openplug-cache' )
	);
}
