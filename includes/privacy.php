<?php
/**
 * Suggests what to write in the privacy policy about this plugin.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_init', __NAMESPACE__ . '\\suggest_policy' );

/**
 * Adds a text to the guide of WordPress for the privacy policy.
 */
function suggest_policy() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) || ( ! settings()->get( 'on' ) && ! settings()->get( 'fonts' ) && ! settings()->get( 'frames' ) ) ) {
		return;
	}
	$text = '';
	if ( settings()->get( 'on' ) ) {
		$text .= '<p>' . esc_html__( 'To answer sooner, our site keeps ready-made copies of its public pages. They hold nothing about who reads them, and use no cookies. Pages made for one person, such as the cart or the account, are never kept.', 'openplug-cache' ) . '</p>';
	}
	if ( settings()->get( 'fonts' ) ) {
		$text .= '<p>' . esc_html__( 'The fonts of our pages are on our own site: your browser does not contact Google to get them.', 'openplug-cache' ) . '</p>';
		if ( 0 !== fonts()['left'] ) {
			$text .= '<p><em>' . esc_html__( 'Note for who writes this page: some fonts may still come from Google. Look at OpenPlugWP, Speed before publishing the sentence above.', 'openplug-cache' ) . '</em></p>';
		}
	}
	if ( settings()->get( 'frames' ) ) {
		$text .= '<p>' . esc_html__( 'In place of the videos and the maps of other sites, such as YouTube, Vimeo and Google Maps, our pages show a cover that is on our own site. Your browser contacts them only when you press it.', 'openplug-cache' ) . '</p>';
	}
	if ( '' !== cloudflare()['zone'] ) {
		$text .= '<p>' . esc_html__( 'When we change a page, our site tells Cloudflare its address, so that the old copy is thrown away. Nothing about visitors is sent.', 'openplug-cache' ) . '</p>';
	}
	wp_add_privacy_policy_content( 'OPSpeed', wp_kses_post( $text ) );
}
