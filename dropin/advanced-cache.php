<?php
/**
 * OPSpeed drop-in. WordPress loads this file before anything else when WP_CACHE is on.
 *
 * Installed and removed by the OPSpeed plugin: changes made here get lost.
 *
 * @package OpenPlug\Cache
 */

defined( 'ABSPATH' ) || exit;

if ( is_readable( '__ENGINE__' ) ) {
	require_once '__ENGINE__';
	\OpenPlug\Cache\run();
}
