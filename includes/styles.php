<?php
/**
 * Only the styles a page needs, first. Experimental.
 *
 * A browser shows nothing until every style has arrived, and most of them speak of things that are not on the page. So
 * we write in the page the rules that name something it has, and let the complete files come right after, without
 * waiting for them. Nothing is ever missing for good: what a script adds later finds its rules in the complete files.
 *
 * When in doubt a rule stays, and a file we can't read in full is left as it was.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * File on this server of a style in the page.
 *
 * @param string $address Address, as in the page.
 * @return string Empty when it is somewhere else.
 */
function style_file( $address ) {
	$plain = static function ( $url ) {
		return (string) preg_replace( '~^https?:~i', '', $url );
	};
	$url   = $plain( explode( '#', explode( '?', $address )[0] )[0] );
	if ( '.css' !== strtolower( substr( $url, -4 ) ) || false !== strpos( $url, '..' ) || false !== strpos( $url, "\0" ) ) {
		return '';
	}
	foreach ( array(
		array( content_url(), WP_CONTENT_DIR ),
		array( includes_url(), ABSPATH . WPINC ),
	) as $place ) {
		$start = untrailingslashit( $place[0] );
		foreach ( array( $plain( $start ), wp_make_link_relative( $start ) ) as $one ) {
			if ( '' !== $one && 0 === strpos( $url, $one . '/' ) ) {
				$file = $place[1] . rawurldecode( substr( $url, strlen( $one ) ) );
				return is_file( $file ) && is_readable( $file ) ? $file : '';
			}
		}
	}
	return '';
}

/**
 * Goes through the styles the browser waits for, among those on this server.
 *
 * @param string   $html  Page.
 * @param callable $visit Is given the file, the address, and the attributes. What it returns takes the place of the tag;
 *                        null leaves it.
 * @return string
 */
function walk_styles( $html, $visit ) {
	return walk_tags(
		$html,
		array( 'link' ),
		static function ( $name, $tag, $attributes, $inner, $no_js ) use ( $visit ) {
			$address = value_of( $attributes, 'href' );
			if ( $no_js || '' === $address || 'stylesheet' !== strtolower( value_of( $attributes, 'rel' ) ) || isset( $attributes['disabled'] ) || isset( $attributes['onload'] ) || isset( $attributes['data-openplug-media'] ) || preg_match( '~^\s*(?:print|speech|not )~i', value_of( $attributes, 'media' ) ) || is_left( $address ) ) {
				return null;
			}
			$file = style_file( $address );
			return '' === $file ? null : $visit( $file, $address, $attributes );
		}
	);
}

/**
 * Bytes of the styles a page waits for.
 *
 * @param string $html Page.
 * @return int
 */
function style_bytes( $html ) {
	$bytes = 0;
	walk_styles(
		$html,
		static function ( $file ) use ( &$bytes ) {
			$bytes += (int) filesize( $file );
			return null;
		}
	);
	return $bytes;
}

/**
 * Whether the work is worth it here: it takes a moment, so only for a page that is going to be kept, or tried.
 *
 * @return bool
 */
function may_trim_styles() {
	if ( trial() ) {
		return true;
	}
	$config = defined( 'OPENPLUG_CACHE_RUN' ) && ! is_user_logged_in() ? request_config() : null;
	return $config && null !== request_file( $config );
}

/**
 * Writes in the page the styles it needs, and lets the complete ones come after.
 *
 * @param string $html Page.
 * @param array  $note Becomes: before and after (bytes the browser waits for), and why (big or slow) when the page stays as
 *                     it is.
 * @return string
 */
function trim_styles( $html, array &$note ) {
	$note = array(
		'before' => 0,
		'after'  => 0,
		'why'    => '',
	);
	if ( ! may_trim_styles() ) {
		return $html;
	}
	$started = microtime( true );
	$seen    = names_in_page( $html );
	$new     = walk_styles(
		$html,
		static function ( $file, $address, $attributes ) use ( $seen, $started, &$note ) {
			if ( '' !== $note['why'] ) {
				return null;
			}
			if ( microtime( true ) - $started > 2 ) {
				$note['why'] = 'slow';
				return null;
			}
			$size = (int) filesize( $file );
			$css  = $size < MB_IN_BYTES ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
			$kept = '' === $css ? null : needed_rules( (string) preg_replace( '~^\xEF\xBB\xBF~', '', $css ), $seen, $address );
			if ( null === $kept ) {
				return null; // The browser waits for this one, as before.
			}
			$note['before'] += $size;
			$note['after']  += strlen( $kept );
			$media           = value_of( $attributes, 'media' );
			$media           = '' === $media ? 'all' : $media;
			$whole           = tag( 'link', $attributes );
			// Browsers don't wait for what is for paper. When it has arrived, it becomes for the screen: see below.
			$attributes['media']               = attribute( 'media', 'print' );
			$attributes['data-openplug-media'] = attribute( 'data-openplug-media', $media );
			return '<style data-openplug-own' . ( 'all' !== $media ? ' ' . attribute( 'media', $media )[1] : '' ) . '>' . $kept . '</style>' . tag( 'link', $attributes ) . '<noscript>' . $whole . '</noscript>';
		}
	);
	if ( ! $note['before'] ) {
		return $html;
	}
	if ( '' === $note['why'] && $note['after'] > 200 * KB_IN_BYTES ) {
		$note['why'] = 'big'; // The page itself would become heavy, and nobody would gain.
	}
	$end = '' === $note['why'] ? strripos( $new, '</body' ) : false;
	if ( false === $end ) {
		return $html;
	}
	$code = 'document.querySelectorAll("link[data-openplug-media]").forEach((l)=>{const go=()=>{l.media=l.dataset.openplugMedia;l.removeAttribute("data-openplug-media")};if(l.sheet){go()}else{l.addEventListener("load",go,{once:true})}});';
	return substr( $new, 0, $end ) . own_script( $code ) . substr( $new, $end );
}

/**
 * Every name a style can find in a page: tags, classes and identifiers. The words in its scripts count too, because a
 * script may add them at once.
 *
 * @param string $html Page.
 * @return array tags, names: each name => true.
 */
function names_in_page( $html ) {
	$names = array();
	preg_match_all( '~\b(?:class|id)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $html, $found, PREG_SET_ORDER );
	foreach ( $found as $match ) {
		foreach ( preg_split( '~\s+~', html_entity_decode( (string) end( $match ), ENT_QUOTES | ENT_HTML5 ), -1, PREG_SPLIT_NO_EMPTY ) as $name ) {
			$names[ $name ] = true;
		}
	}
	walk_tags(
		$html,
		array( 'script' ),
		static function ( $tag, $text, $attributes, $code ) use ( &$names ) {
			if ( ! isset( $attributes['data-openplug-own'] ) && strlen( $code ) < 200000 ) {
				preg_match_all( '~[a-z_][\w\-]*~i', $code, $words );
				$names += array_fill_keys( $words[0], true );
			}
			return null;
		}
	);
	preg_match_all( '~<([a-z][a-z0-9\-]*)~i', $html, $tags );
	return array(
		'names' => $names,
		// Browsers add <tbody> to the tables that don't have it.
		'tags'  => array_fill_keys( array_map( 'strtolower', $tags[1] ), true ) + array_fill_keys( array( 'html', 'body', 'tbody' ), true ),
	);
}

/**
 * The rules of a style that name something the page has.
 *
 * @param string $css     Style.
 * @param array  $seen    See names_in_page().
 * @param string $address Address of its file: what it names is relative to that.
 * @return string|null Null when it can't be read in full, or can't be written in a page.
 */
function needed_rules( $css, array $seen, $address ) {
	// Comments go, but not what looks like one inside a text.
	$css = preg_replace( '~("(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\')|/\*[^*]*\*+(?:[^/*][^*]*\*+)*/~s', '$1', $css );
	if ( ! is_string( $css ) || false !== stripos( $css, '</style' ) || false !== strpos( $css, '/*' ) || preg_match( '~@import\b|\bimage-set\(\s*["\']|\bbehavior\s*:~i', $css ) ) {
		return null;
	}
	$kept = rules_for( $css, $seen );
	if ( null === $kept ) {
		return null;
	}
	$folder = (string) preg_replace( '~[^/]*$~', '', explode( '?', $address )[0] );
	return preg_replace_callback(
		'~\burl\(\s*(["\']?)(?![a-z][a-z0-9+.\-]*:|/|#|%23)([^"\')]+)\1\s*\)~i',
		static function ( $match ) use ( $folder ) {
			return 'url("' . $folder . trim( $match[2] ) . '")';
		},
		$kept
	);
}

/**
 * Where the next of some characters is, outside of texts and parentheses.
 *
 * @param string $css   Style.
 * @param int    $at    From where.
 * @param string $stops Characters.
 * @return int The length of the style when there is none.
 */
function next_in_css( $css, $at, $stops ) {
	$size  = strlen( $css );
	$depth = 0;
	while ( $at < $size ) {
		$at += strcspn( $css, '\\"\'()' . $stops, $at );
		if ( $at >= $size ) {
			break;
		}
		$char = $css[ $at ];
		if ( '\\' === $char ) {
			$at += 2;
			continue;
		}
		if ( '"' === $char || "'" === $char ) {
			++$at;
			while ( $at < $size ) {
				$at += strcspn( $css, '\\' . $char, $at );
				if ( $at < $size && '\\' === $css[ $at ] ) {
					$at += 2;
					continue;
				}
				break;
			}
		} elseif ( '(' === $char ) {
			++$depth;
		} elseif ( ')' === $char ) {
			$depth = max( 0, $depth - 1 );
		} elseif ( ! $depth ) {
			return $at;
		}
		++$at;
	}
	return $size;
}

/**
 * Goes through the rules, one after the other, and keeps those the page needs.
 *
 * @param string $css  Style, without comments.
 * @param array  $seen See names_in_page().
 * @return string|null Null when it is not written as we expect.
 */
function rules_for( $css, array $seen ) {
	$size = strlen( $css );
	$kept = '';
	$at   = 0;
	while ( true ) {
		$at += strspn( $css, " \t\r\n\f", $at );
		if ( $at >= $size ) {
			return $kept;
		}
		$stop = next_in_css( $css, $at, '{};' );
		if ( $stop >= $size || '}' === $css[ $stop ] ) {
			return null;
		}
		$head = trim( substr( $css, $at, $stop - $at ) );
		if ( ';' === $css[ $stop ] ) {
			$kept .= '' === $head || 0 === stripos( $head, '@charset' ) ? '' : $head . ';';
			$at    = $stop + 1;
			continue;
		}
		// Where the block ends.
		$level = 1;
		$end   = $stop + 1;
		while ( $level ) {
			$end = next_in_css( $css, $end, '{}' );
			if ( $end >= $size ) {
				return null;
			}
			$level += '{' === $css[ $end ] ? 1 : -1;
			++$end;
		}
		$body = substr( $css, $stop + 1, $end - $stop - 2 );
		$at   = $end;
		if ( '' === $head ) {
			return null;
		}
		if ( '@' !== $head[0] ) {
			$kept .= is_needed( $head, $seen ) ? $head . '{' . trim( $body ) . '}' : '';
			continue;
		}
		if ( preg_match( '~^@media\s+print\s*$~i', $head ) ) {
			continue; // It comes with the complete file.
		}
		if ( preg_match( '~^@(?:media|supports|layer|container)\b~i', $head ) ) {
			$inner = rules_for( $body, $seen );
			if ( null === $inner ) {
				return null;
			}
			// An empty layer still says which layer comes first.
			$kept .= '' !== $inner || 0 === stripos( $head, '@layer' ) ? $head . '{' . $inner . '}' : '';
			continue;
		}
		$kept .= $head . '{' . trim( $body ) . '}'; // Fonts, movements and the rest: they cost little, and nothing is loaded until it is used.
	}
}

/**
 * Whether a rule may be about something in the page. When in doubt, yes.
 *
 * @param string $selectors Its selectors, separated by commas.
 * @param array  $seen      See names_in_page().
 * @return bool
 */
function is_needed( $selectors, array $seen ) {
	$size = strlen( $selectors );
	$at   = 0;
	while ( $at < $size ) {
		$stop = next_in_css( $selectors, $at, ',' );
		$one  = substr( $selectors, $at, $stop - $at );
		$at   = $stop + 1;
		// What is between brackets or parentheses, such as in :not(), is not looked at.
		$one = (string) preg_replace( '~\[(?:[^\]"\']++|"[^"]*+"|\'[^\']*+\')*+\]~', '', $one );
		$one = (string) preg_replace( '~(\((?:[^()]++|(?1))*+\))~', '', $one );
		if ( false !== strpos( $one, '\\' ) ) {
			if ( preg_match( '~\\\\[0-9a-f]~i', $one ) ) {
				return true; // A letter written with its number.
			}
		}
		$is_here = true;
		preg_match_all( '~[.#]((?:[\w\-]|[^\x00-\x7F]|\\\\.)+)~', $one, $names );
		foreach ( $names[1] as $name ) {
			if ( ! isset( $seen['names'][ stripslashes( $name ) ] ) ) {
				$is_here = false;
				break;
			}
		}
		if ( ! $is_here ) {
			continue;
		}
		// Without classes, identifiers and states, what is left are the tags.
		$rest = (string) preg_replace( '~[.#:](?:[\w\-:]|[^\x00-\x7F]|\\\\.)+~', '', $one );
		preg_match_all( '~[a-z][\w\-]*~i', $rest, $tags );
		foreach ( $tags[0] as $tag ) {
			if ( ! isset( $seen['tags'][ strtolower( $tag ) ] ) ) {
				$is_here = false;
				break;
			}
		}
		if ( $is_here ) {
			return true;
		}
	}
	return false;
}
