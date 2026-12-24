<?php
/**
 * Fonts from Google, copied to this site: visitors get the same letters without contacting Google.
 *
 * The addresses change only while the page is being sent, so going back takes one click. Nothing in the theme or
 * in the pages is touched. The files are fetched by the job "fonts" (see job.php), after a click.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

// After the first look of OPConsent, which starts later at the same moment, and before its last one.
add_action( 'template_redirect', __NAMESPACE__ . '\\start_fonts', PHP_INT_MAX );
add_action( 'openplug_cache_fonts_gone', __NAMESPACE__ . '\\delete_fonts' );

/**
 * Whether the page being made takes the fonts from this site.
 *
 * @return bool
 */
function fonts_on() {
	$trial = trial();
	return settings()->get( 'fonts' ) || ( $trial && 'fonts' === $trial['what'] );
}

/**
 * Where the copies are.
 *
 * @param string $name Name of the folder in the uploads.
 * @return array{0:string,1:string} Folder and address. The address has no host when it is the one of the site, so
 *                                  that it is right with and without HTTPS and on each domain of a site with many.
 */
function fonts_place( $name = 'openplug-fonts' ) {
	$uploads = wp_upload_dir( null, false );
	$url     = $uploads['baseurl'] . '/' . $name;
	return array( $uploads['basedir'] . '/' . $name, in_array( host_of( $url ), array( host_of( home() ), host_of( (string) get_option( 'siteurl' ) ) ), true ) ? wp_make_link_relative( $url ) : set_url_scheme( $url ) );
}

/**
 * The address of a list of fonts at Google, always written in the same way.
 *
 * @param string $raw As it is in the page.
 * @return string Empty when it is something else.
 */
function font_list_address( $raw ) {
	$raw = str_replace( array( ' ', '|' ), array( '+', '%7C' ), trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5 ) ) );
	if ( strlen( $raw ) > 2000 || ! preg_match( '~^(?:https?:)?//fonts\.googleapis\.com/(css2?|icon)\?([\w\-+:;,.@%&=\~!*\'()/\[\]]+)$~iD', $raw, $match ) ) {
		return '';
	}
	// WordPress adds a version that means nothing to Google.
	$query = trim( (string) preg_replace( '~(^|&)ver=[^&]*~', '', $match[2] ), '&' );
	return '' === $query ? '' : 'https://fonts.googleapis.com/' . strtolower( $match[1] ) . '?' . $query;
}

/**
 * The address of a font file at Google.
 *
 * @param string $raw As it is in the page.
 * @return string Empty when it is something else.
 */
function font_file_address( $raw ) {
	return strlen( $raw ) < 2000 && preg_match( '~^(?:https?:)?(//fonts\.gstatic\.com/[\w\-./=?&%+]+)$~iD', trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5 ) ), $match ) ? 'https:' . $match[1] : '';
}

/**
 * Names of the fonts in an address, for people.
 *
 * @param string $address See font_list_address().
 * @return string[]
 */
function font_names( $address ) {
	preg_match_all( '~(?:[?&]|%7C)?family=([^&]+)~i', $address, $found );
	$names = array();
	foreach ( $found[1] as $value ) {
		foreach ( explode( '|', rawurldecode( $value ) ) as $name ) {
			$names[] = trim( str_replace( '+', ' ', explode( ':', $name )[0] ) );
		}
	}
	return array_values( array_unique( array_filter( $names ) ) );
}

/**
 * Goes through what can load a font in a page: the links to styles, the hints, and the styles written in it.
 *
 * @param string   $html  Page.
 * @param callable $visit Is given the kind (list, file, sheet, hint) and the address as written. What it returns takes
 *                        its place; null leaves it.
 * @return string
 */
function walk_fonts( $html, $visit ) {
	$in_code = static function ( $code ) use ( $visit ) {
		$new = preg_replace_callback(
			'~(?:https?:)?//fonts\.(googleapis|gstatic)\.com/[^"\'()\s<>]+~i',
			static function ( $match ) use ( $visit ) {
				$other = $visit( 'googleapis' === strtolower( $match[1] ) ? 'list' : 'file', $match[0] );
				return null === $other ? $match[0] : $other;
			},
			$code
		);
		return is_string( $new ) ? $new : $code;
	};
	$new = preg_replace_callback(
		'~<link\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i',
		static function ( $match ) use ( $visit ) {
			if ( ! preg_match( '~\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $match[0], $href ) ) {
				return $match[0];
			}
			$raw  = (string) end( $href );
			$rel  = preg_match( '~\brel\s*=\s*["\']?([^"\'>]+)~i', $match[0], $found ) ? strtolower( $found[1] ) : '';
			$kind = preg_match( '~preconnect|dns-prefetch~', $rel ) ? 'hint' : ( preg_match( '~^\s*(?:https?:)?//fonts\.googleapis\.com/~i', $raw ) ? 'list' : ( preg_match( '~^\s*(?:https?:)?//fonts\.gstatic\.com/~i', $raw ) ? 'file' : ( false !== strpos( $rel, 'stylesheet' ) ? 'sheet' : '' ) ) );
			$other = '' === $kind ? null : $visit( $kind, $raw );
			if ( null === $other ) {
				return $match[0];
			}
			return 'hint' === $kind ? $other : str_replace( $raw, esc_attr( $other ), $match[0] );
		},
		$html
	);
	$html = is_string( $new ) ? $new : $html;

	// The styles written in the page, one at a time: some are too long for one expression.
	$result = '';
	$done   = 0;
	while ( preg_match( '~<style\b[^>]*+>~i', $html, $match, PREG_OFFSET_CAPTURE, $done ) ) {
		$start = $match[0][1] + strlen( $match[0][0] );
		$end   = stripos( $html, '</style', $start );
		$end   = false === $end ? strlen( $html ) : $end;
		$code  = substr( $html, $start, $end - $start );
		$result .= substr( $html, $done, $start - $done ) . ( false === stripos( $code, '//fonts.g' ) ? $code : $in_code( $code ) );
		$done   = $end;
	}
	return $result . substr( $html, $done );
}

/**
 * What a page takes from Google.
 *
 * @param string $html Page.
 * @return array lists and files (addresses), sheets (files of this site that call Google by themselves) and script
 *               (whether a script asks for fonts).
 */
function fonts_in( $html ) {
	$found = array(
		'lists'  => array(),
		'files'  => array(),
		'sheets' => array(),
		'script' => (bool) preg_match( '~/webfont(?:loader)?(?:\.min)?\.js|\bWebFontConfig\b|\bWebFont\.load\b~i', $html ),
	);
	walk_fonts(
		$html,
		static function ( $kind, $raw ) use ( &$found ) {
			if ( 'list' === $kind ) {
				$address = font_list_address( $raw );
				if ( '' !== $address ) {
					$found['lists'][ $address ] = $address;
				} else {
					$found['sheets'][ $raw ] = 'fonts.googleapis.com';
				}
			} elseif ( 'file' === $kind ) {
				$address = font_file_address( $raw );
				if ( '' !== $address ) {
					$found['files'][ $address ] = $address;
				}
			} elseif ( 'sheet' === $kind ) {
				$name = google_in_sheet( $raw );
				if ( '' !== $name ) {
					$found['sheets'][ $name ] = $name;
				}
			}
			return null;
		}
	);
	foreach ( array( 'lists', 'files', 'sheets' ) as $kind ) {
		$found[ $kind ] = array_values( $found[ $kind ] );
	}
	return $found;
}

/**
 * Whether a style of this site calls the fonts of Google by itself. We read it from the disk, and never change it.
 *
 * @param string $raw Address of the style.
 * @return string Its name, from the folder of the plugin or theme. Empty when it doesn't.
 */
function google_in_sheet( $raw ) {
	static $known = array();
	$url     = explode( '?', html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5 ) )[0];
	$content = preg_replace( '~^https?:~i', '', content_url() );
	$url     = preg_replace( '~^https?:~i', '', $url );
	$start   = 0 === strpos( $url, $content . '/' ) ? $content : ( 0 === strpos( $url, wp_make_link_relative( content_url() ) . '/' ) ? wp_make_link_relative( content_url() ) : null );
	if ( null === $start || '.css' !== substr( $url, -4 ) || false !== strpos( $url, '..' ) ) {
		return '';
	}
	$name = rawurldecode( substr( $url, strlen( $start ) + 1 ) );
	if ( ! isset( $known[ $name ] ) ) {
		$file           = WP_CONTENT_DIR . '/' . $name;
		$known[ $name ] = is_file( $file ) && is_readable( $file ) && preg_match( '~//fonts\.(?:googleapis|gstatic)\.com/~i', (string) file_get_contents( $file, false, null, 0, 2 * MB_IN_BYTES ) ) ? $name : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
	}
	return $known[ $name ];
}

/**
 * Puts the copies in place of the addresses of Google. A font that has no copy stays as it was.
 *
 * @param string $html Page.
 * @return string
 */
function swap_fonts( $html ) {
	if ( false === stripos( $html, '//fonts.g' ) ) {
		return $html;
	}
	list( $folder, $url ) = fonts_place();
	$left = false;
	$new  = walk_fonts(
		$html,
		static function ( $kind, $raw ) use ( $folder, $url, &$left ) {
			if ( 'list' !== $kind && 'file' !== $kind ) {
				return null;
			}
			$address = 'list' === $kind ? font_list_address( $raw ) : font_file_address( $raw );
			$name    = md5( $address ) . ( 'list' === $kind ? '.css' : '.woff2' );
			if ( '' === $address || ! is_file( $folder . '/' . $name ) ) {
				$left = true;
				return null;
			}
			return $url . '/' . $name;
		}
	);
	if ( $left || preg_match( '~/webfont(?:loader)?(?:\.min)?\.js|\bWebFont~i', $new ) ) {
		return $new;
	}
	// Nothing comes from Google any more: the browser has no reason to get ready to contact it.
	return walk_fonts(
		$new,
		static function ( $kind, $raw ) {
			return 'hint' === $kind && preg_match( '~^\s*(?:https?:)?//fonts\.(?:googleapis|gstatic)\.com/?\s*$~i', $raw ) ? '' : null;
		}
	);
}

/**
 * Collects the page, when the fonts come from this site.
 */
function start_fonts() {
	if ( ! fonts_on() || is_feed() || is_admin() || is_customize_preview() ) {
		return;
	}
	ob_start(
		static function ( $html ) {
			return false === stripos( $html, '<html' ) || preg_grep( '~^content-type:(?!\s*(?:text/html|application/xhtml))~i', headers_list() ) ? $html : swap_fonts( $html );
		}
	);
}

/**
 * Asks Google for something. Only its two official addresses, and never who asks: the usual signature of
 * WordPress holds the address of the site.
 *
 * @param string $address Address, already checked.
 * @param int    $size    The most bytes to accept.
 * @return array|\WP_Error Body and type.
 */
function ask_google( $address, $size ) {
	if ( ! preg_match( '~^https://fonts\.(?:googleapis|gstatic)\.com/~', $address ) ) {
		return new \WP_Error( 'address', __( 'This is not an address of Google Fonts.', 'openplug-cache' ) );
	}
	$response = wp_safe_remote_get(
		$address,
		array(
			'timeout'             => 15,
			'redirection'         => 0,
			'limit_response_size' => $size + 1,
			// Google chooses the kind of file from the browser: this one gets the lightest.
			'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
		)
	);
	if ( is_wp_error( $response ) ) {
		/* translators: %s: message of the server. */
		return new \WP_Error( 'closed', sprintf( __( 'Your server could not reach Google: %s', 'openplug-cache' ), $response->get_error_message() ) );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$body   = (string) wp_remote_retrieve_body( $response );
	if ( 200 !== $status ) {
		/* translators: %s: number of an error, such as 400. */
		return new \WP_Error( 'status', sprintf( __( 'Google does not give this font (error %s).', 'openplug-cache' ), $status ) );
	}
	if ( strlen( $body ) > $size ) {
		return new \WP_Error( 'size', __( 'Google sent a file that is too big to be a font.', 'openplug-cache' ) );
	}
	return array( $body, strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) ) );
}

/**
 * Reads the list of the files of a font, and writes it again with our addresses. Only what belongs to a font is kept.
 *
 * @param string $address See font_list_address().
 * @return array|\WP_Error css and files (addresses at Google).
 */
function fetch_font_list( $address ) {
	$answer = ask_google( $address, 2 * MB_IN_BYTES );
	if ( is_wp_error( $answer ) ) {
		return $answer;
	}
	if ( 0 !== strpos( $answer[1], 'text/css' ) ) {
		return new \WP_Error( 'type', __( 'Google answered with something that is not a font.', 'openplug-cache' ) );
	}
	$css   = '';
	$files = array();
	$rest  = preg_replace_callback(
		'~@font-face\s*\{([^{}]*)\}~i',
		static function ( $match ) use ( &$css, &$files ) {
			if ( ! preg_match( '~\bsrc\s*:[^;]*?url\(\s*["\']?([^"\')\s]+)~i', $match[1], $source ) || '' === font_file_address( $source[1] ) ) {
				return '@broken';
			}
			$file    = font_file_address( $source[1] );
			$files[] = $file;
			$lines   = array();
			foreach ( explode( ';', $match[1] ) as $line ) {
				list( $name, $value ) = array_pad( array_map( 'trim', explode( ':', $line, 2 ) ), 2, '' );
				if ( preg_match( '~^(?:font-(?:family|style|weight|stretch|display|feature-settings|variation-settings)|unicode-range|size-adjust|(?:ascent|descent|line-gap)-override)$~', $name ) && preg_match( '~^[\w\s"\'\-+%.,?]+$~', $value ) ) {
					$lines[] = $name . ':' . $value;
				}
			}
			$css .= '@font-face{' . implode( ';', $lines ) . ';src:url(' . md5( $file ) . '.woff2) format("woff2")}' . "\n";
			return '';
		},
		(string) preg_replace( '~/\*.*?\*/~s', '', $answer[0] )
	);
	if ( ! $files || ! is_string( $rest ) || false !== strpos( $rest, '@broken' ) ) {
		return new \WP_Error( 'type', __( 'Google answered with something that is not a font.', 'openplug-cache' ) );
	}
	// The fonts of icons come with the rule that turns a word into a drawing.
	preg_match_all( '~(\.[a-z][a-z\-]*)\s*\{([^{}]*)\}~i', $rest, $rules, PREG_SET_ORDER );
	foreach ( $rules as $rule ) {
		if ( preg_match( '~^[\w\s:;"\'\-.,%]*$~', $rule[2] ) ) {
			$css .= $rule[1] . '{' . trim( (string) preg_replace( '~\s+~', ' ', $rule[2] ) ) . "}\n";
		}
	}
	return array(
		'css'   => $css,
		'files' => array_values( array_unique( $files ) ),
	);
}

/**
 * Copies one file of a font, after checking that it is one.
 *
 * @param string $address See font_file_address().
 * @return int|\WP_Error Bytes.
 */
function fetch_font_file( $address ) {
	list( $folder ) = fonts_place();
	$file           = $folder . '/' . md5( $address ) . '.woff2';
	if ( is_file( $file ) ) {
		return (int) filesize( $file );
	}
	$answer = ask_google( $address, 4 * MB_IN_BYTES );
	if ( is_wp_error( $answer ) ) {
		return $answer;
	}
	if ( 'wOF2' !== substr( $answer[0], 0, 4 ) || ! preg_match( '~^(?:font/woff2|application/(?:font-woff2|x-font-woff2|octet-stream))\b~', $answer[1] ) ) {
		return new \WP_Error( 'type', __( 'Google answered with something that is not a font.', 'openplug-cache' ) );
	}
	return prepare_fonts_folder() && write_file( $file, $answer[0] ) ? strlen( $answer[0] ) : new \WP_Error( 'write', __( 'WordPress cannot write in the folder of the uploads. Ask your hosting to allow it.', 'openplug-cache' ) );
}

/**
 * Makes the folder of the copies.
 *
 * @param string $name Name of the folder in the uploads.
 * @return bool
 */
function prepare_fonts_folder( $name = 'openplug-fonts' ) {
	list( $folder ) = fonts_place( $name );
	return wp_mkdir_p( $folder ) && ( is_file( $folder . '/index.html' ) || write_file( $folder . '/index.html', '' ) );
}

/**
 * What we know about the fonts of the site.
 *
 * @return array looked (when, 0: never), read (pages), lists (address => page where it is), files (the same), sheets
 *               (names of styles that call Google by themselves), script, number and bytes of the copies, left (what
 *               still came from Google in the last look, or null if we have not looked since), wrong (address => why it could
 *               not be copied) and gone (when the copies go away).
 */
function fonts() {
	$fonts = get_option( 'openplug_cache_fonts' );
	return ( is_array( $fonts ) ? $fonts : array() ) + array(
		'looked' => 0,
		'read'   => 0,
		'lists'  => array(),
		'files'  => array(),
		'sheets' => array(),
		'script' => false,
		'copies' => 0,
		'bytes'  => 0,
		'left'   => null,
		'wrong'  => array(),
	);
}

/**
 * Names of the fonts found, those with a copy or those without.
 *
 * @param bool $copied Which ones.
 * @return string[]
 */
function font_names_found( $copied = null ) {
	list( $folder ) = fonts_place();
	$names          = array();
	foreach ( array_keys( fonts()['lists'] ) as $address ) {
		if ( null === $copied || is_file( $folder . '/' . md5( $address ) . '.css' ) === $copied ) {
			$names = array_merge( $names, font_names( $address ) );
		}
	}
	foreach ( array_keys( fonts()['files'] ) as $address ) {
		if ( ( null === $copied || is_file( $folder . '/' . md5( $address ) . '.woff2' ) === $copied ) && preg_match( '~/s/([a-z0-9]+)/~', $address, $match ) ) {
			$names[] = ucfirst( $match[1] );
		}
	}
	$seen = array();
	foreach ( $names as $name ) {
		$seen += array( strtolower( str_replace( ' ', '', $name ) ) => $name );
	}
	return array_values( $seen );
}

/**
 * Deletes the copies, unless they are in use again.
 *
 * @param bool $sure Whether to do it all the same.
 */
function delete_fonts( $sure = false ) {
	if ( true === $sure || ! settings()->get( 'fonts' ) ) {
		delete_tree( fonts_place()[0] );
	}
}
