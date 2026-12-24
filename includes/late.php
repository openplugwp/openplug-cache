<?php
/**
 * Chats, ads and statistics that start when the visitor moves.
 *
 * Only the files of services we know wait, and only those their makers let load at any moment. The code written in the
 * page runs at once, as before: it prepares the list of things to tell the service, which reads it when it comes. So
 * nothing is lost, and what other scripts call is there.
 *
 * With OPConsent, what needs a yes is held back by it first: here it can only start later, never sooner.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Services that can start later, with an expression that finds their address. It is good for PHP and for JavaScript.
 *
 * Not here, on purpose: tests of two versions of a page, which would show one and then the other; payments; what
 * keeps robots away; cookie banners; what draws a part of the page, such as forms and calendars.
 *
 * @return string[]
 */
function late_services() {
	$services = array(
		'Google Tag Manager'    => 'googletagmanager\.com\/gtm\.js',
		'Google Analytics'      => 'googletagmanager\.com\/gtag\/js\?id=(?:G|UA)-|google-analytics\.com\/',
		'Google Ads'            => 'googletagmanager\.com\/gtag\/js\?id=(?:AW|DC)-|googleadservices\.com\/|googlesyndication\.com\/|doubleclick\.net\/|googletagservices\.com\/',
		'Google tag'            => 'googletagmanager\.com\/gtag\/js(?!\?id=(?:G|UA|AW|DC)-)',
		'Facebook'              => 'connect\.facebook\.net\/',
		'TikTok'                => 'analytics\.tiktok\.com\/',
		'X'                     => 'static\.ads-twitter\.com\/',
		'LinkedIn'              => 'snap\.licdn\.com\/',
		'Pinterest'             => 's\.pinimg\.com\/ct\/',
		'Snapchat'              => 'sc-static\.net\/scevent',
		'Reddit'                => 'redditstatic\.com\/ads\/',
		'Quora'                 => 'a\.quora\.com\/qevents',
		'Microsoft Advertising' => 'bat\.bing\.(?:com|net)\/',
		'Microsoft Clarity'     => 'clarity\.ms\/',
		'Hotjar'                => '(?:static|script)\.hotjar\.com\/',
		'Contentsquare'         => 't\.contentsquare\.net\/',
		'Yandex Metrica'        => 'mc\.yandex\.\w+\/',
		'Matomo Cloud'          => 'cdn\.matomo\.cloud\/',
		'Jetpack Stats'         => 'stats\.wp\.com\/[es]-',
		'Mixpanel'              => 'cdn4?\.mxpnl\.com\/',
		'Segment'               => 'cdn\.segment\.com\/',
		'FullStory'             => 'edge\.fullstory\.com\/',
		'Mouseflow'             => 'cdn\.mouseflow\.com\/',
		'Lucky Orange'          => '\.luckyorange\.(?:com|net)\/',
		'Crazy Egg'             => 'script\.crazyegg\.com\/',
		'Smartlook'             => '(?:web-sdk|rec)\.smartlook\.com\/',
		'HubSpot'               => '\.hs-(?:scripts\.com|analytics\.net)\/',
		'Klaviyo'               => 'static\.klaviyo\.com\/',
		'Mailchimp'             => 'chimpstatic\.com\/',
		'ActiveCampaign'        => 'trackcmp\.net\/',
		'Brevo'                 => 'sibautomation\.com\/|cdn\.brevo\.com\/js',
		'Omnisend'              => 'omnisnippet1\.com\/',
		'Pardot'                => '(?:pi|cdn)\.pardot\.com\/',
		'Leadfeeder'            => '\.lfeeder\.com\/',
		'OptinMonster'          => 'a\.(?:omappapi|opmnstr)\.com\/',
		'Privy'                 => 'widget\.privy\.com\/',
		'Criteo'                => 'static\.criteo\.net\/|dynamic\.criteo\.com\/',
		'Taboola'               => 'cdn\.taboola\.com\/',
		'Outbrain'              => '(?:amplify|widgets)\.outbrain\.com\/',
		'AdRoll'                => 's\.adroll\.com\/',
		'Tawk.to'               => 'embed\.tawk\.to\/',
		'Intercom'              => 'widget\.intercom\.io\/',
		'Crisp'                 => 'client\.crisp\.chat\/',
		'Zendesk'               => 'static\.zdassets\.com\/',
		'LiveChat'              => 'cdn\.livechatinc\.com\/',
		'Tidio'                 => 'code\.tidio\.co\/',
		'Drift'                 => 'js\.driftt\.com\/',
		'Olark'                 => 'static\.olark\.com\/',
		'Smartsupp'             => 'smartsuppchat\.com\/',
		'JivoChat'              => 'code\.jivo(?:site)?\.\w+\/',
		'Freshchat'             => '\.freshchat\.com\/',
		'Help Scout'            => 'beacon-v2\.helpscout\.net\/',
		'Gorgias'               => 'config\.gorgias\.chat\/',
	);

	/**
	 * Filters the services that start when the visitor moves.
	 *
	 * @param string[] $services Name => expression, without delimiters and with each slash as "\/".
	 */
	return array_filter( (array) apply_filters( 'openplug_cache_late', $services ), 'is_string' );
}

/**
 * Names of the services in a piece of page.
 *
 * @param string $text Address or code.
 * @return string[]
 */
function late_in( $text ) {
	$text  = str_replace( '\\/', '/', $text );
	$names = array();
	foreach ( late_services() as $name => $pattern ) {
		if ( preg_match( '~' . $pattern . '~i', $text ) ) {
			$names[] = (string) $name;
		}
	}
	return $names;
}

/**
 * Names of the services that start in a page.
 *
 * @param string $html Page.
 * @return string[]
 */
function late_names( $html ) {
	$names = array();
	walk_tags(
		$html,
		array( 'script' ),
		static function ( $name, $tag, $attributes, $code, $no_js ) use ( &$names ) {
			if ( ! $no_js && ! isset( $attributes['data-openplug-own'] ) && ! is_left( value_of( $attributes, 'src' ) ) ) {
				$names = array_merge( $names, late_in( isset( $attributes['src'] ) ? $attributes['src'][0] : $code ) );
			}
			return null;
		}
	);
	return array_values( array_unique( $names ) );
}

/**
 * Makes the services of a page wait for the visitor.
 *
 * @param string $html Page.
 * @param array  $note Becomes: names (the services that wait) and banner (whether a cookie banner looks after some).
 * @return string
 */
function start_later( $html, array &$note ) {
	$note['names']  = late_names( $html );
	$note['banner'] = has_consent() || has_other_banner( $html );
	$services       = late_services();
	if ( ! $services || false === stripos( $html, '<script' ) ) {
		return $html;
	}
	// OPConsent looks after the tags of the page, and another banner looks for them as they were written. What they let
	// start passes from our script all the same.
	if ( $note['names'] && ! $note['banner'] ) {
		$pattern = '~' . implode( '|', $services ) . '~i';
		$html    = walk_tags(
			$html,
			array( 'script' ),
			static function ( $name, $tag, $attributes, $code, $no_js ) use ( $pattern ) {
				$source = value_of( $attributes, 'src' );
				$type   = value_of( $attributes, 'type' );
				if ( '' === $source || $no_js || isset( $attributes['data-openplug-own'] ) || ( '' !== $type && ! preg_match( '~^(?:module|(?:text|application)/(?:x-)?(?:java|ecma)script)~i', $type ) ) || ! preg_match( $pattern, $source ) || is_left( $source ) ) {
					return null;
				}
				if ( ! isset( $attributes['async'] ) && ! isset( $attributes['defer'] ) && 'module' !== strtolower( $type ) ) {
					return null; // The browser stops for it: the code after it may count on it.
				}
				unset( $attributes['type'] );
				return tag( 'script', array( 'type' => attribute( 'type', 'text/openplug-late' ) ) + ( '' !== $type ? array( 'data-openplug-type' => attribute( 'data-openplug-type', $type ) ) : array() ) + $attributes );
			}
		);
	}
	$trial = trial();
	$data  = array(
		'leave' => array_values( array_filter( array_map( 'strtolower', array_map( 'trim', (array) settings()->get( 'leave' ) ) ), 'strlen' ) ),
		'never' => $trial && 'look' === $trial['what'],
	);
	$code  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/late.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of ours.
	$code  = trim( (string) preg_replace( array( '~^\s*//.*\n~m', '~^\t+~m' ), '', $code ) ); // It is in every page: without what is only for who reads it.
	return put_first( $html, own_script( $code . '(/' . implode( '|', $services ) . '/i,' . wp_json_encode( $data, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE ) . ');' ) );
}
