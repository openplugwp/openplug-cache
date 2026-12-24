<?php
/**
 * Removes the settings and the fonts. Deactivating has already removed the other files.
 *
 * @package OpenPlug\Cache
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/leave.php';

( static function () {
	$sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
	foreach ( $sites as $site ) {
		$site && switch_to_blog( $site );
		global $wpdb;
		foreach ( array( '', '_queue', '_job', '_speed', '_check', '_fonts', '_found', '_covers', '_first', '_cloudflare' ) as $name ) {
			delete_option( 'openplug_cache' . $name );
		}
		delete_transient( 'openplug_cache_heal' );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient%openplug\_cache\_%'" ); // phpcs:ignore WordPress.DB
		foreach ( array( 'tidy', 'preload', 'check', 'job', 'fonts_gone', 'covers', 'cloudflare' ) as $job ) {
			wp_clear_scheduled_hook( 'openplug_cache_' . $job );
		}
		foreach ( array( 'openplug-fonts', 'openplug-covers' ) as $name ) {
			$folder = wp_upload_dir( null, false )['basedir'] . '/' . $name;
			foreach ( array( '*.woff2', '*.css', '*.jpg', '*.tmp', 'index.html' ) as $kind ) {
				array_map( 'wp_delete_file', (array) glob( addcslashes( $folder, '*?[]\\' ) . '/' . $kind ) );
			}
			is_dir( $folder ) && @rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Only succeeds when empty.
		}
		$site && restore_current_blog();
	}
} )();
