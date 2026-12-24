<?php
/**
 * Videos and maps that come when the visitor presses their button.
 *
 * The frame stays where it is, with its size and its style. Inside, in place of the video, there is a page of ours with
 * a cover and a link: a browser shows that one, and does not open the address of the video. It works without
 * JavaScript, and nothing is asked to who holds the video until somebody presses the link.
 *
 * With OPConsent, its own notice comes first. Our cover waits next to the address it holds back, and appears when the
 * visitor has said yes to everything. Who presses "Show" on that notice sees the video at once, without a second cover.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_cache_covers', __NAMESPACE__ . '\\fetch_covers' );

/**
 * What a frame shows, if it is a video or a map we know.
 *
 * @param string $address Address of the frame.
 * @return array|null name (of who holds it), kind (video or map) and cover (what to ask a cover for, or empty).
 */
function frame_of( $address ) {
	$known = array(
		array( 'YouTube', 'video', '~^(?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/(?!videoseries)([\w-]{6,20})~i', 'youtube:' ),
		array( 'YouTube', 'video', '~^(?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/videoseries()~i', '' ),
		array( 'Vimeo', 'video', '~^(?:https?:)?//player\.vimeo\.com/video/(\d+)~i', 'vimeo:' ),
		array( 'Dailymotion', 'video', '~^(?:https?:)?//(?:www\.dailymotion\.com/embed/|geo\.dailymotion\.com/player)()~i', '' ),
		array( 'Google Maps', 'map', '~^(?:https?:)?//(?:(?:www\.)?google\.[a-z.]{2,6}/maps|maps\.google\.[a-z.]{2,6}/)()~i', '' ),
		array( 'OpenStreetMap', 'map', '~^(?:https?:)?//(?:www\.)?openstreetmap\.org/export/embed()~i', '' ),
		array( 'Bing Maps', 'map', '~^(?:https?:)?//(?:www\.)?bing\.com/maps/embed()~i', '' ),
	);
	foreach ( $known as $one ) {
		if ( preg_match( $one[2], $address, $match ) ) {
			$cover = '' !== $one[3] ? $one[3] . $match[1] : '';
			// A video that only who has the link can see says so in its address.
			if ( 'vimeo:' === $one[3] && preg_match( '~[?&]h=([a-f0-9]+)~i', $address, $hash ) ) {
				$cover .= '/' . $hash[1];
			}
			return array(
				'name'  => $one[0],
				'kind'  => $one[1],
				'cover' => $cover,
			);
		}
	}
	return null;
}

/**
 * Goes through the frames of a page that can wait for a click.
 *
 * @param string   $html  Page.
 * @param callable $visit Is given what frame_of() says, the address, and the attributes. What it returns takes the place
 *                        of the tag; null leaves it.
 * @return string
 */
function walk_frames( $html, $visit ) {
	if ( false === stripos( $html, '<iframe' ) ) {
		return $html;
	}
	return walk_tags(
		$html,
		array( 'iframe' ),
		static function ( $name, $tag, $attributes, $inner, $no_js ) use ( $visit ) {
			if ( $no_js || isset( $attributes['srcdoc'] ) || isset( $attributes['data-openplug-srcdoc'] ) || isset( $attributes['sandbox'] ) || in_array( value_of( $attributes, 'width' ), array( '0', '1' ), true ) || in_array( value_of( $attributes, 'height' ), array( '0', '1' ), true ) ) {
				return null;
			}
			// The address can be put aside by OPConsent, or by who loads frames when they come into view.
			foreach ( array( 'src', 'data-openplug-src', 'data-src', 'data-lazy-src' ) as $place ) {
				$address = value_of( $attributes, $place );
				$frame   = '' !== $address ? frame_of( $address ) : null;
				if ( $frame ) {
					// Those that play by themselves are part of the look of the page, and those that a script commands need it.
					$alone = preg_match( '~[?&](?:autoplay|background|enablejsapi|api)=(?:1|true)\b~i', $address );
					return $alone || is_left( $address ) ? null : $visit( $frame, $address, $attributes );
				}
			}
			return null;
		}
	);
}

/**
 * How many videos and maps a page has, by who holds them.
 *
 * @param string $html Page.
 * @return int[] Name => how many.
 */
function count_frames( $html ) {
	$count = array();
	walk_frames(
		$html,
		static function ( $frame ) use ( &$count ) {
			$count[ $frame['name'] ] = isset( $count[ $frame['name'] ] ) ? $count[ $frame['name'] ] + 1 : 1;
			return null;
		}
	);
	return $count;
}

/**
 * Puts a cover on the videos and the maps of a page.
 *
 * @param string $html Page.
 * @param array  $note Becomes: count, waiting (how many covers are still to come) and banner (whether a cookie banner
 *                     that is not OPConsent looks after them).
 * @return string
 */
function frames_on_click( $html, array &$note ) {
	$note = array(
		'count'   => 0,
		'waiting' => 0,
		'banner'  => false,
	);
	if ( ! count_frames( $html ) ) {
		return $html;
	}
	if ( ! has_consent() && has_other_banner( $html ) ) {
		$note['banner'] = true;
		return $html;
	}
	list( $folder, $url ) = fonts_place( 'openplug-covers' );
	$wanted               = array();
	$held                 = false;
	$html                 = walk_frames(
		$html,
		static function ( $frame, $address, $attributes ) use ( $folder, $url, &$note, &$wanted, &$held ) {
			++$note['count'];
			$cover = '';
			if ( '' !== $frame['cover'] ) {
				$file = md5( $frame['cover'] ) . '.jpg';
				if ( is_file( $folder . '/' . $file ) ) {
					$cover = $url . '/' . $file;
				} else {
					$wanted[] = $frame['cover'];
				}
			}
			$title = value_of( $attributes, 'title' );
			$title = preg_match( '~^(?:youtube video player|vimeo-player|google maps?|dailymotion video player)?$~i', $title ) ? '' : $title;
			$page  = cover_page( $frame, $address, $title, $cover );
			if ( isset( $attributes['data-openplug-consent'] ) ) {
				$held                                = true;
				$attributes['data-openplug-srcdoc'] = attribute( 'data-openplug-srcdoc', $page );
			} else {
				$attributes['srcdoc'] = attribute( 'srcdoc', $page );
			}
			if ( 'video' === $frame['kind'] && false === stripos( value_of( $attributes, 'allow' ), 'autoplay' ) ) {
				// Otherwise the visitor would have to press twice.
				$attributes['allow'] = attribute( 'allow', ltrim( rtrim( value_of( $attributes, 'allow' ), '; ' ) . '; autoplay', '; ' ) );
			}
			if ( '' === value_of( $attributes, 'title' ) ) {
				$attributes['title'] = attribute( 'title', $frame['name'] );
			}
			return tag( 'iframe', $attributes );
		}
	);
	$note['waiting'] = want_covers( $wanted );
	if ( $held ) {
		// Who has pressed "Show" on the notice of OPConsent has chosen this video already.
		$html = put_first( $html, own_script( 'document.addEventListener("click",(e)=>{const n=e.target.closest&&e.target.closest(".openplug-consent-blocked"),f=n&&n.nextElementSibling;if(f&&e.target.closest("button")){delete f.dataset.openplugSrcdoc}},true);' ) );
	}
	return $html;
}

/**
 * What a visitor reads on a cover, in the language of the page.
 *
 * @param string $kind video or map.
 * @return string
 */
function cover_words( $kind ) {
	$words = array(
		'en' => array( 'Play the video', 'Show the map' ),
		'it' => array( 'Guarda il video', 'Mostra la mappa' ),
		'es' => array( 'Ver el vídeo', 'Mostrar el mapa' ),
		'fr' => array( 'Lire la vidéo', 'Afficher la carte' ),
		'de' => array( 'Video abspielen', 'Karte anzeigen' ),
		'pt' => array( 'Ver o vídeo', 'Mostrar o mapa' ),
		'nl' => array( 'Video afspelen', 'Kaart tonen' ),
		'pl' => array( 'Odtwórz film', 'Pokaż mapę' ),
		'sv' => array( 'Spela videon', 'Visa kartan' ),
		'da' => array( 'Afspil videoen', 'Vis kortet' ),
		'nb' => array( 'Spill av videoen', 'Vis kartet' ),
		'fi' => array( 'Toista video', 'Näytä kartta' ),
		'cs' => array( 'Přehrát video', 'Zobrazit mapu' ),
		'sk' => array( 'Prehrať video', 'Zobraziť mapu' ),
		'sl' => array( 'Predvajaj video', 'Prikaži zemljevid' ),
		'hr' => array( 'Pokreni video', 'Prikaži kartu' ),
		'ro' => array( 'Redă videoclipul', 'Arată harta' ),
		'hu' => array( 'Videó lejátszása', 'Térkép megjelenítése' ),
		'el' => array( 'Αναπαραγωγή βίντεο', 'Εμφάνιση χάρτη' ),
	);
	$language = apply_filters( 'openplug_current_language', null );
	$language = strtolower( substr( is_string( $language ) && '' !== $language ? $language : get_locale(), 0, 2 ) );
	$text     = $words[ isset( $words[ $language ] ) ? $language : 'en' ][ 'map' === $kind ? 1 : 0 ];

	/**
	 * Filters what a visitor reads on the cover of a video or a map.
	 *
	 * @param string $text     Text.
	 * @param string $kind     video or map.
	 * @param string $language Language of the page, two letters.
	 */
	return (string) apply_filters( 'openplug_cache_cover_text', $text, $kind, $language );
}

/**
 * The small page inside a frame, until the visitor presses.
 *
 * @param array  $frame   See frame_of().
 * @param string $address Address of the video or the map.
 * @param string $title   Title of the video, if we know it.
 * @param string $cover   Address of the cover on this site, if there is one.
 * @return string
 */
function cover_page( array $frame, $address, $title, $cover ) {
	$safe   = static function ( $text ) {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	};
	$is_map = 'map' === $frame['kind'];
	$to     = $is_map ? $address : add_query_arg( 'autoplay', '1', $address );
	$icon   = $is_map ? '<path d="M12 2a7 7 0 0 0-7 7c0 5 7 13 7 13s7-8 7-13a7 7 0 0 0-7-7zm0 9.5a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5z"/>' : '<path d="M8 5v14l11-7z"/>';
	$back   = '' !== $cover ? '#1d2327 url("' . esc_url( $cover, null, 'raw' ) . '") center/cover no-repeat' : ( $is_map ? 'repeating-linear-gradient(35deg,transparent 0 70px,#fff 70px 78px),repeating-linear-gradient(-55deg,transparent 0 110px,#fff 110px 116px),#dfe5e0' : 'linear-gradient(160deg,#2c3338,#101517)' );
	return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>html,body{height:100%;margin:0}a{position:absolute;inset:0;box-sizing:border-box;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;padding:12px;overflow:hidden;background:' . str_replace( '<', '', $back ) . ';font:600 16px/1.35 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;text-align:center;text-decoration:none}b,i{max-width:90%;padding:8px 14px;border-radius:6px;background:rgba(0,0,0,.78);color:#fff;font-style:normal}i{font-weight:400;font-size:14px}b{display:inline-flex;align-items:center;gap:8px}svg{flex:none;width:24px;height:24px;fill:currentColor}a:hover b{background:#000}a:focus-visible{outline:4px solid #fff;outline-offset:-8px;box-shadow:inset 0 0 0 4px #000}</style></head><body><a href="' . $safe( $to ) . '" referrerpolicy="strict-origin-when-cross-origin">' . ( '' !== $title ? '<i>' . $safe( $title ) . '</i>' : '' ) . '<b><svg viewBox="0 0 24 24" aria-hidden="true">' . $icon . '</svg>' . $safe( cover_words( $frame['kind'] ) . ' (' . $frame['name'] . ')' ) . '</b></a></body></html>';
}

/**
 * The covers to ask for, and those that did not come.
 *
 * @return array wanted (what => pages where it is) and failed (what => when).
 */
function covers() {
	$covers = get_option( 'openplug_cache_covers' );
	return ( is_array( $covers ) ? $covers : array() ) + array(
		'wanted' => array(),
		'failed' => array(),
	);
}

/**
 * Notes the covers to ask for. They are fetched later: nobody waits for them.
 *
 * @param string[] $wanted See frame_of().
 * @return int How many are on their way.
 */
function want_covers( array $wanted ) {
	$covers = covers();
	$before = $covers;
	$page   = current_url();
	$coming = 0;
	foreach ( array_unique( $wanted ) as $one ) {
		if ( isset( $covers['failed'][ $one ] ) && $covers['failed'][ $one ] > time() - WEEK_IN_SECONDS ) {
			continue;
		}
		++$coming;
		unset( $covers['failed'][ $one ] );
		if ( isset( $covers['wanted'][ $one ] ) ? ! in_array( $page, $covers['wanted'][ $one ], true ) && count( $covers['wanted'][ $one ] ) < 20 : count( $covers['wanted'] ) < 200 ) {
			$covers['wanted'][ $one ][] = $page;
		}
	}
	if ( $covers !== $before ) {
		update_option( 'openplug_cache_covers', $covers, false );
	}
	if ( $coming && ! wp_next_scheduled( 'openplug_cache_covers' ) ) {
		wp_schedule_single_event( time(), 'openplug_cache_covers' );
	}
	return $coming;
}

/**
 * Asks YouTube and Vimeo for the covers, a few at a time, then has the pages that show them made again.
 */
function fetch_covers() {
	$end    = time() + 15;
	$pages  = array();
	$covers = covers();
	foreach ( $covers['wanted'] as $one => $where ) {
		if ( time() >= $end ) {
			break;
		}
		if ( fetch_cover( $one ) ) {
			$pages = array_merge( $pages, $where );
			unset( $covers['failed'][ $one ] );
		} else {
			$covers['failed'][ $one ] = time();
		}
		unset( $covers['wanted'][ $one ] );
		usleep( 200000 );
	}
	// Other pages may have asked for theirs in the meantime.
	wp_cache_delete( 'openplug_cache_covers', 'options' );
	$now              = covers();
	$covers['wanted'] = array_filter(
		$now['wanted'],
		static function ( $one ) use ( $covers ) {
			return ! isset( $covers['failed'][ $one ] ) && ! is_file( cover_file( $one ) );
		},
		ARRAY_FILTER_USE_KEY
	);
	$covers['failed'] = array_slice( $covers['failed'], -200, null, true );
	update_option( 'openplug_cache_covers', $covers, false );
	array_map( __NAMESPACE__ . '\\purge_url', array_unique( $pages ) );
	if ( $covers['wanted'] ) {
		wp_schedule_single_event( time() + 30, 'openplug_cache_covers' );
	}
}

/**
 * File of a cover.
 *
 * @param string $one See frame_of().
 * @return string
 */
function cover_file( $one ) {
	return fonts_place( 'openplug-covers' )[0] . '/' . md5( $one ) . '.jpg';
}

/**
 * Asks for something at one of the addresses we know, without saying which site it is for.
 *
 * @param string $address Address.
 * @return string Empty when it did not work.
 */
function ask_for_cover( $address ) {
	if ( ! preg_match( '~^https://(?:i\.ytimg\.com|vimeo\.com|i\.vimeocdn\.com)/~', $address ) ) {
		return '';
	}
	$response = wp_safe_remote_get(
		$address,
		array(
			'timeout'             => 8,
			'redirection'         => 0,
			'limit_response_size' => 2 * MB_IN_BYTES,
			'user-agent'          => 'Mozilla/5.0 (compatible; OPSpeed)',
			'headers'             => array( 'Accept' => 'image/jpeg,application/json' ),
		)
	);
	return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ? (string) wp_remote_retrieve_body( $response ) : '';
}

/**
 * Copies one cover to this site.
 *
 * @param string $one See frame_of().
 * @return bool
 */
function fetch_cover( $one ) {
	$file = cover_file( $one );
	if ( is_file( $file ) ) {
		return true;
	}
	list( $who, $id ) = array_pad( explode( ':', $one, 2 ), 2, '' );
	$address          = 'https://i.ytimg.com/vi/' . rawurlencode( $id ) . '/hqdefault.jpg';
	if ( 'vimeo' === $who ) {
		$about   = json_decode( ask_for_cover( 'https://vimeo.com/api/oembed.json?width=1280&url=' . rawurlencode( 'https://vimeo.com/' . $id ) ), true );
		$address = is_array( $about ) && isset( $about['thumbnail_url'] ) && is_string( $about['thumbnail_url'] ) ? $about['thumbnail_url'] : '';
	}
	$picture = ask_for_cover( $address );
	$size    = '' !== $picture ? @getimagesizefromstring( $picture ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- What arrives may not be a picture.
	return $size && IMAGETYPE_JPEG === $size[2] && prepare_fonts_folder( 'openplug-covers' ) && write_file( $file, $picture );
}

/**
 * Deletes the covers, when nobody uses them any more.
 */
function delete_covers() {
	wp_clear_scheduled_hook( 'openplug_cache_covers' );
	delete_option( 'openplug_cache_covers' );
	delete_tree( fonts_place( 'openplug-covers' )[0] );
}
