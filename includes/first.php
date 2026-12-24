<?php
/**
 * The first big picture of the page, asked for before the rest.
 *
 * Which one it is can be told only by a browser, after the page is laid out. So the browser of the owner opens one page
 * of each kind, as wide as a phone and as a computer, and tells us which picture takes the most room at the top
 * (assets/first.js). We remember what tells that picture from the others, and find it again in the pages of that kind.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_openplug_cache_first', __NAMESPACE__ . '\\handle_first' );
add_action( 'switch_theme', __NAMESPACE__ . '\\forget_first' );

/**
 * What we know about the first picture of each kind of page.
 *
 * @return array time (0: never) and kinds: see page_kind() => phone and wide, each what (img or file), address, classes,
 *               nth and path (the page where it was seen); or null when the page has no big picture at the top.
 */
function first_pictures() {
	$first = get_option( 'openplug_cache_first' );
	return ( is_array( $first ) ? $first : array() ) + array(
		'time'  => 0,
		'kinds' => array(),
	);
}

/**
 * With another theme the pages are made in another way.
 */
function forget_first() {
	delete_option( 'openplug_cache_first' );
}

/**
 * One page of each kind, to look at.
 *
 * @return string[] Addresses.
 */
function pages_of_each_kind() {
	$urls  = array( home_url( '/' ) );
	$blog  = (int) get_option( 'page_for_posts' );
	$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	if ( $front && $blog ) {
		$urls[] = get_permalink( $blog );
	}
	foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
		if ( 'attachment' === $type || ! is_post_type_viewable( $type ) ) {
			continue;
		}
		$ids       = get_posts(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'has_password' => false,
				'numberposts'  => 30,
				'orderby'      => 'modified',
				'fields'       => 'ids',
				'exclude'      => array_filter( array( $blog, $front ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Two at most.
			)
		);
		$templates = array();
		foreach ( $ids as $id ) {
			$template = (string) get_page_template_slug( $id );
			if ( ! isset( $templates[ $template ] ) && count( $templates ) < 3 ) {
				$templates[ $template ] = get_permalink( $id );
			}
		}
		$urls   = array_merge( $urls, array_values( $templates ) );
		$urls[] = $ids ? get_post_type_archive_link( $type ) : '';
		foreach ( $ids ? get_object_taxonomies( $type ) : array() as $taxonomy ) {
			if ( ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'number'     => 1,
					'orderby'    => 'count',
					'order'      => 'DESC',
				)
			);
			$urls[] = is_array( $terms ) && $terms ? get_term_link( $terms[0] ) : '';
		}
	}
	$urls = array_filter(
		$urls,
		static function ( $url ) {
			return is_string( $url ) && Visitor::is_ours( $url );
		}
	);
	return array_slice( array_values( array_unique( $urls ) ), 0, 12 );
}

/**
 * Name of the file of a picture, the same for all its sizes.
 *
 * @param string $address Address.
 * @return string
 */
function picture_name( $address ) {
	$name = strtolower( rawurldecode( basename( explode( '#', explode( '?', $address )[0] )[0] ) ) );
	$name = (string) preg_replace( '~(\.(?:jpe?g|png|gif))\.(?:webp|avif)$~', '$1', $name );
	return (string) preg_replace( '~(?:-scaled|-rotated|-\d+x\d+)*\.\w+$~', '', $name );
}

/**
 * Address of a picture in the page. Who loads pictures when they come into view puts it aside.
 *
 * @param array  $attributes See tag_attributes().
 * @param string $kind       src or srcset.
 * @return string
 */
function picture_source( array $attributes, $kind = 'src' ) {
	foreach ( array( $kind, 'data-' . $kind, 'data-lazy-' . $kind ) as $name ) {
		$value = value_of( $attributes, $name );
		if ( '' !== $value && 0 !== stripos( $value, 'data:' ) ) {
			return $value;
		}
	}
	return '';
}

/**
 * Which picture of a page is the one we look for.
 *
 * @param array[] $pictures Attributes of each picture, in the order of the page.
 * @param array   $sign     See first_pictures().
 * @return int|null Its place.
 */
function find_picture( array $pictures, array $sign ) {
	$name = picture_name( $sign['address'] );
	foreach ( $pictures as $place => $attributes ) {
		if ( '' !== $name && $name === picture_name( picture_source( $attributes ) ) ) {
			return $place;
		}
	}
	if ( ! $sign['classes'] ) {
		return null;
	}
	$nth = 0;
	foreach ( $pictures as $place => $attributes ) {
		if ( ! array_diff( $sign['classes'], preg_split( '~\s+~', value_of( $attributes, 'class' ) ) ) && $nth++ === $sign['nth'] ) {
			return $place;
		}
	}
	return null;
}

/**
 * Has the browser ask for the first big picture before the rest.
 *
 * @param string $html Page.
 * @param string $kind See page_kind().
 * @param array  $note Becomes: name, the file of the picture.
 * @return string
 */
function raise_first( $html, $kind, array &$note ) {
	$kinds = first_pictures()['kinds'];
	if ( empty( $kinds[ $kind ] ) ) {
		return $html;
	}
	$pictures = array();
	walk_tags(
		$html,
		array( 'img' ),
		static function ( $name, $tag, $attributes, $inner, $no_js ) use ( &$pictures ) {
			$pictures[] = $no_js ? array() : $attributes;
			return null;
		}
	);
	$path   = (string) wp_parse_url( current_url(), PHP_URL_PATH );
	$target = array();
	foreach ( array( 'phone', 'wide' ) as $width ) {
		$sign             = $kinds[ $kind ][ $width ];
		$target[ $width ] = null;
		if ( ! $sign ) {
			continue;
		}
		if ( 'img' === $sign['what'] ) {
			$target[ $width ] = find_picture( $pictures, $sign );
		} elseif ( $path === $sign['path'] || false !== strpos( str_replace( '\\/', '/', $html ), (string) wp_parse_url( $sign['address'], PHP_URL_PATH ) ) ) {
			$target[ $width ] = $sign['address']; // In the background: it can be named only by a style.
		}
	}
	$phone = $target['phone'];
	$wide  = $target['wide'];
	if ( null === $phone && null === $wide ) {
		return $html;
	}
	$one          = null === $phone ? $wide : $phone;
	$same         = $phone === $wide || ( is_int( $one ) && ( null === $phone || null === $wide ) );
	$note['name'] = basename( explode( '?', is_int( $one ) ? picture_source( $pictures[ $one ] ) : $one )[0] );
	$raised       = $same && is_int( $one ) ? $one : null;
	$place        = -1;

	$html = walk_tags(
		$html,
		array( 'img' ),
		static function ( $name, $tag, $attributes ) use ( &$place, $raised ) {
			++$place;
			if ( $place !== $raised ) {
				if ( 'high' !== strtolower( value_of( $attributes, 'fetchpriority' ) ) ) {
					return null;
				}
				unset( $attributes['fetchpriority'] ); // WordPress had guessed another one.
				return tag( 'img', $attributes );
			}
			foreach ( array( 'src', 'srcset' ) as $kind ) {
				$source = picture_source( $attributes, $kind );
				if ( '' !== $source ) {
					$attributes[ $kind ] = attribute( $kind, $source );
				}
			}
			if ( isset( $attributes['sizes'] ) ) {
				// "auto" is only for pictures that wait until they come into view.
				$sizes = (string) preg_replace( '~^\s*auto\s*(?:,\s*|$)~i', '', $attributes['sizes'][0] );
				if ( '' === $sizes ) {
					unset( $attributes['sizes'] );
				} else {
					$attributes['sizes'] = attribute( 'sizes', $sizes );
				}
			}
			unset( $attributes['loading'] );
			$attributes['fetchpriority'] = attribute( 'fetchpriority', 'high' );
			return tag( 'img', $attributes );
		}
	);
	if ( null !== $raised ) {
		return $html;
	}
	$hints = '';
	foreach ( $same ? array( '' => $one ) : array(
		'(max-width: 767px)' => $phone,
		'(min-width: 768px)' => $wide,
	) as $media => $what ) {
		if ( null === $what ) {
			continue;
		}
		$hint = array(
			attribute( 'rel', 'preload' ),
			attribute( 'as', 'image' ),
			attribute( 'fetchpriority', 'high' ),
			attribute( 'href', is_int( $what ) ? picture_source( $pictures[ $what ] ) : $what ),
		);
		if ( '' !== $media ) {
			$hint[] = attribute( 'media', $media );
		}
		if ( is_int( $what ) && '' !== picture_source( $pictures[ $what ], 'srcset' ) ) {
			$hint[] = attribute( 'imagesrcset', picture_source( $pictures[ $what ], 'srcset' ) );
			$sizes  = (string) preg_replace( '~^\s*auto\s*(?:,\s*|$)~i', '', value_of( $pictures[ $what ], 'sizes' ) );
			$hint[] = attribute( 'imagesizes', '' !== $sizes ? $sizes : '100vw' );
		}
		$hints .= tag( 'link', $hint );
	}
	return put_first( $html, $hints );
}

/**
 * Saves what the browser of the owner has seen.
 */
function handle_first() {
	settings()->verify( 'openplug_cache_first' );
	$seen  = isset( $_POST['seen'] ) && is_string( $_POST['seen'] ) ? json_decode( wp_unslash( $_POST['seen'] ), true ) : null; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked by verify(); each value is cleaned below.
	$kinds = array();
	$found = 0;
	foreach ( is_array( $seen ) ? array_slice( $seen, 0, 60 ) : array() as $one ) {
		$text  = static function ( $key ) use ( $one ) {
			return is_array( $one ) && isset( $one[ $key ] ) && is_string( $one[ $key ] ) ? $one[ $key ] : '';
		};
		$kind  = $text( 'kind' );
		$width = $text( 'width' );
		if ( ! preg_match( '~^[a-z0-9_:\-]{1,120}$~', $kind ) || ! in_array( $width, array( 'phone', 'wide' ), true ) ) {
			continue;
		}
		$kinds += array( $kind => array( 'phone' => null, 'wide' => null ) );
		$url    = esc_url_raw( $text( 'address' ), array( 'http', 'https' ) );
		if ( '' === $url || strlen( $url ) > 1000 || $kinds[ $kind ][ $width ] || ! in_array( $text( 'what' ), array( 'img', 'file' ), true ) ) {
			continue;
		}
		$classes                  = isset( $one['classes'] ) && is_array( $one['classes'] ) ? array_filter( $one['classes'], 'is_string' ) : array();
		$kinds[ $kind ][ $width ] = array(
			'what'    => $text( 'what' ),
			'address' => $url,
			'classes' => array_values( array_slice( preg_grep( '~^[\w\-]{2,80}$~', $classes ), 0, 6 ) ),
			'nth'     => isset( $one['nth'] ) ? max( 0, min( 200, (int) $one['nth'] ) ) : 0,
			'path'    => (string) wp_parse_url( esc_url_raw( $text( 'page' ) ), PHP_URL_PATH ),
		);
		++$found;
	}
	if ( ! $kinds ) {
		wp_send_json_error();
	}
	update_option(
		'openplug_cache_first',
		array(
			'time'  => time(),
			'kinds' => $kinds,
		),
		false
	);
	if ( settings()->get( 'first' ) ) {
		purge_all();
	}
	wp_send_json_success(
		array(
			'found' => $found,
			'kinds' => count( $kinds ),
		)
	);
}

/**
 * Prints the button that looks for the pictures, and what was found the last time.
 *
 * @param bool $on Whether the improvement is on already.
 */
function render_first( $on ) {
	$first = first_pictures();
	$found = count(
		array_filter(
			$first['kinds'],
			static function ( $kind ) {
				return $kind['phone'] || $kind['wide'];
			}
		)
	);
	$data  = array(
		'url'     => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( 'openplug_cache_first' ),
		'pages'   => pages_of_each_kind(),
		'then'    => $on ? page_url() . '#openplug-cache-more' : trial_url( 'first' ),
		/* translators: 1: number of a page, 2: number of pages. */
		'wait'    => __( 'Looking at page %1$s of %2$s. Keep this page open.', 'openplug-cache' ),
		'nothing' => __( 'None of your pages has a big picture at the top, so there is nothing to gain here. Nothing has changed.', 'openplug-cache' ),
		'closed'  => __( 'Your browser could not look inside your pages. The site and its dashboard may have different addresses, or a security rule may keep pages from being shown inside others. Nothing has changed.', 'openplug-cache' ),
		'lost'    => __( 'The connection was lost and nothing has changed. Try again.', 'openplug-cache' ),
	);
	if ( $first['time'] ) {
		/* translators: 1: number, 2: number, 3: date. */
		echo '<p>' . esc_html( sprintf( __( 'Found on %1$s of %2$s kinds of pages, on %3$s.', 'openplug-cache' ), number_format_i18n( $found ), number_format_i18n( count( $first['kinds'] ) ), wp_date( (string) get_option( 'date_format' ), $first['time'] ) ) ) . '</p>';
	} elseif ( $on ) {
		echo '<p><strong>' . esc_html__( 'The theme has changed since the last look, so they are to be found again. Until then your pages load as they did before.', 'openplug-cache' ) . '</strong></p>';
	}
	echo '<p class="openplug-cache-first" role="status" hidden></p><div class="openplug-cache-more">';
	if ( ! $on && $found ) {
		echo '<a class="button" href="' . esc_url( trial_url( 'first' ) ) . '">' . esc_html__( 'Try it privately', 'openplug-cache' ) . '</a>';
	}
	echo '<button type="button" class="button hide-if-no-js" data-openplug-first="' . esc_attr( wp_json_encode( $data ) ) . '">' . esc_html( $first['time'] ? __( 'Look for them again', 'openplug-cache' ) : __( 'Find them, then try it privately', 'openplug-cache' ) ) . '</button><span class="hide-if-js">' . esc_html__( 'This needs JavaScript: your browser looks at the pages.', 'openplug-cache' ) . '</span></div>';
}
