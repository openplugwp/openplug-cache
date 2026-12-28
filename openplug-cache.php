<?php
/**
 * Plugin Name:       OPSpeed
 * Description:       Keeps ready-made copies of your pages, so visitors get them without waiting for WordPress.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            OpenPlugWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openplug-cache
 * Update URI:        https://openplugwp.com/plugins/openplug-cache/
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.1.0';

require_once __DIR__ . '/includes/suite.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/visitor.php';
require_once __DIR__ . '/includes/engine.php';
require_once __DIR__ . '/includes/setup.php';
require_once __DIR__ . '/includes/purge.php';
require_once __DIR__ . '/includes/preload.php';
require_once __DIR__ . '/includes/trial.php';
require_once __DIR__ . '/includes/fonts.php';
require_once __DIR__ . '/includes/improve.php';
require_once __DIR__ . '/includes/late.php';
require_once __DIR__ . '/includes/frames.php';
require_once __DIR__ . '/includes/first.php';
require_once __DIR__ . '/includes/styles.php';
require_once __DIR__ . '/includes/page.php';
require_once __DIR__ . '/includes/cloudflare.php';
require_once __DIR__ . '/includes/check.php';
require_once __DIR__ . '/includes/job.php';
require_once __DIR__ . '/includes/privacy.php';

/**
 * Loads what only the dashboard needs, and who asks for it from outside: see actions.php.
 */
function load_admin() {
	require_once __DIR__ . '/includes/admin.php';
	require_once __DIR__ . '/includes/abilities.php';
	require_once __DIR__ . '/includes/moves.php';
}
if ( is_admin() ) {
	load_admin();
}

/**
 * Settings of the plugin.
 *
 * @return Settings
 */
function settings() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = new Settings(
			'openplug_cache',
			array(
				'on'             => 0,
				'hours'          => 24,
				'clear'          => 'all',
				'preload'        => 0,
				'skip_urls'      => array(),
				'skip_cookies'   => array(),
				'ignore_queries' => array( 'utm_*', 'fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'mc_cid', 'mc_eid', '_ga', '_gl' ),
				'browser'        => 0,
				'fonts'          => 0,
				'late'           => 0,
				'frames'         => 0,
				'first'          => 0,
				'styles'         => 0,
				'leave'          => array(),
			),
			__NAMESPACE__ . '\\settings_page'
		);
	}
	return $settings;
}
settings();

add_filter( 'nonce_user_logged_out', __NAMESPACE__ . '\\on_nonce', PHP_INT_MAX, 2 );

register_activation_hook(
	__FILE__,
	function () {
		settings()->begin();
		apply_settings();
	}
);
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\take_down' );
