<?php
/**
 * What changes a page while it is being sent, to make it show sooner: scripts that can wait, videos and maps on click,
 * the first big picture, the styles. Each one is off until the owner has seen it in the private trial.
 *
 * Nothing in the theme or in the content is touched: switching one off takes one click. The changed page is what
 * the cache keeps.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

// After start_fonts(), so inside it: the fonts named by the styles written in the page are changed too. The last look
// of OPConsent is even further inside: what must wait for a yes is already marked when we read the page.
add_action( 'template_redirect', __NAMESPACE__ . '\\start_improving', PHP_INT_MAX );
add_action( 'admin_post_openplug_cache_improve', __NAMESPACE__ . '\\handle_improvement' );

/**
 * Each improvement: its setting, and what to tell about it.
 *
 * @return array[] Name of the setting => title, text and, for the last one, careful.
 */
function improvements() {
	return array(
		'late'   => array(
			'title' => __( 'Chats, ads and statistics start later', 'openplug-cache' ),
			'text'  => __( 'They start when the visitor moves, touches or scrolls, or after ten seconds, so the page comes first. Who leaves before that is not counted by your statistics.', 'openplug-cache' ),
		),
		'frames' => array(
			'title' => __( 'Videos and maps on click', 'openplug-cache' ),
			'text'  => __( 'Visitors see a cover with a button, and the video or the map comes when they press it. To have the covers, your server asks YouTube and Vimeo for them once.', 'openplug-cache' ),
		),
		'first'  => array(
			'title' => __( 'The first big picture comes sooner', 'openplug-cache' ),
			'text'  => __( 'Your browser opens one page of each kind, finds the largest picture at the top, on a phone and on a computer, and from then on visitors receive it before the rest.', 'openplug-cache' ),
		),
		'styles' => array(
			'title'   => __( 'Only the styles a page needs, first', 'openplug-cache' ),
			'text'    => __( 'Each page starts with the few styles it uses, and the complete ones come right after. For a moment something may look different, such as a menu or a row of sliding pictures. If you see it, leave this off.', 'openplug-cache' ),
			'careful' => true,
		),
	);
}

/**
 * Which improvements are at work on this page.
 *
 * @return string[]
 */
function active_improvements() {
	$trial  = trial();
	$active = array();
	if ( $trial && 'look' === $trial['what'] ) {
		return array( 'late' ); // Our own look at the page: nobody must count it as a visit.
	}
	foreach ( array_keys( improvements() ) as $name ) {
		if ( settings()->get( $name ) || ( $trial && $name === $trial['what'] ) ) {
			$active[] = $name;
		}
	}
	return $active;
}

/**
 * Collects the page, when there is something to improve.
 */
function start_improving() {
	$active = active_improvements();
	if ( ! $active || ! is_visit() || is_feed() || is_embed() || is_robots() || is_preview() || is_customize_preview() ) {
		return;
	}
	$kind = page_kind();
	ob_start(
		static function ( $html ) use ( $active, $kind ) {
			if ( false === stripos( $html, '</html>' ) || preg_match( '~<html\b[^>]*\s(?:amp|⚡)[\s=>]~i', substr( $html, 0, 3000 ) ) || preg_grep( '~^content-type:(?!\s*(?:text/html|application/xhtml))~i', headers_list() ) ) {
				return $html;
			}
			try {
				return improve( $html, $active, $kind );
			} catch ( \Throwable $error ) {
				return $html; // Better a slow page than no page.
			}
		}
	);
}

/**
 * Improves a page.
 *
 * @param string   $html   Page.
 * @param string[] $active See active_improvements().
 * @param string   $kind   See page_kind().
 * @return string
 */
function improve( $html, array $active, $kind ) {
	$strict = has_strict_policy( $html );
	$trial  = trial();
	if ( $trial && 'look' === $trial['what'] ) {
		$html = put_first( $html, '<meta name="openplug-speed" content="' . esc_attr( $kind ) . '">' ); // For first.js.
	}
	$notes = array();
	foreach ( $active as $name ) {
		if ( $strict && 'first' !== $name ) {
			$notes[ $name ] = array( 'strict' => true );
			continue;
		}
		$note = array();
		switch ( $name ) {
			case 'late':
				$html = start_later( $html, $note );
				break;
			case 'frames':
				$html = frames_on_click( $html, $note );
				break;
			case 'first':
				$html = raise_first( $html, $kind, $note );
				break;
			case 'styles':
				$html = trim_styles( $html, $note );
				break;
		}
		$notes[ $name ] = $note;
	}
	improved( $notes );
	return $html;
}

/**
 * What was done to this page, for the bar of the trial.
 *
 * @param array|null $set Improvement => what each function noted.
 * @return array
 */
function improved( $set = null ) {
	static $notes = array();
	$notes = null === $set ? $notes : $set;
	return $notes;
}

/**
 * Whether the site forbids scripts and styles written in the page: ours would not run, and what waits for them would never come.
 *
 * @param string $html Page.
 * @return bool
 */
function has_strict_policy( $html ) {
	return (bool) preg_grep( '~^content-security-policy\s*:.*\b(?:script|style|default)-src~i', headers_list() ) || preg_match( '~<meta\b[^>]*http-equiv\s*=\s*["\']?content-security-policy~i', $html );
}

/**
 * Whether something is to be left as it is, because the owner said so.
 *
 * @param string $address Address of a script, a video or a style.
 * @return bool
 */
function is_left( $address ) {
	foreach ( (array) settings()->get( 'leave' ) as $piece ) {
		if ( '' !== trim( (string) $piece ) && false !== stripos( $address, trim( (string) $piece ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * What kind of page this is. Pages of the same kind are made in the same way.
 *
 * @return string Such as front, single-post, tax-category.
 */
function page_kind() {
	if ( is_front_page() ) {
		return 'front';
	}
	if ( is_home() ) {
		return 'blog';
	}
	if ( is_singular() ) {
		$template = (string) get_page_template_slug( get_queried_object_id() );
		return 'single-' . get_post_type( get_queried_object_id() ) . ( '' !== $template ? ':' . sanitize_key( $template ) : '' );
	}
	$object = get_queried_object();
	if ( $object instanceof \WP_Term ) {
		return 'tax-' . $object->taxonomy;
	}
	if ( is_post_type_archive() ) {
		$type = get_query_var( 'post_type' );
		return 'archive-' . ( is_array( $type ) ? (string) reset( $type ) : (string) $type );
	}
	return is_archive() ? 'archive' : 'other';
}

/**
 * Goes through the tags of a page as a browser does: what is written in a comment, or in the code of a script, is not a tag.
 *
 * @param string   $html  Page.
 * @param string[] $names Tags to look at, in small letters. A closing one starts with a slash.
 * @param callable $visit Is given the name, the tag as written, its attributes (see tag_attributes()), what an element
 *                        such as a script holds, and whether it is inside <noscript>. What it returns takes the place
 *                        of the tag; null leaves it.
 * @return string
 */
function walk_tags( $html, array $names, $visit ) {
	$result = '';
	$done   = 0; // Up to here the page is already in the result.
	$at     = 0;
	$no_js  = false;
	while ( false !== ( $at = strpos( $html, '<', $at ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition, WordPress.CodeAnalysis.AssignmentInCondition
		if ( '<!--' === substr( $html, $at, 4 ) ) {
			$at = strpos( $html, '-->', $at + 2 );
			if ( false === $at ) {
				break;
			}
			continue;
		}
		if ( ! preg_match( '~\G<(/?[a-z][^\s/>]*+)((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>~i', $html, $match, 0, $at ) ) {
			++$at;
			continue;
		}
		$name = strtolower( $match[1] );
		$end  = $at + strlen( $match[0] );
		$next = $end;
		if ( in_array( $name, array( 'script', 'style', 'textarea', 'title', 'iframe', 'xmp', 'noembed', 'noframes', 'template' ), true ) ) {
			$next = stripos( $html, '</' . $name, $end );
			$next = false === $next ? strlen( $html ) : $next;
		}
		if ( 'noscript' === $name || '/noscript' === $name ) {
			$no_js = 'noscript' === $name;
		}
		$new = in_array( $name, $names, true ) ? $visit( $name, $match[0], tag_attributes( $match[2] ), substr( $html, $end, $next - $end ), $no_js ) : null;
		if ( null !== $new ) {
			$result .= substr( $html, $done, $at - $done ) . $new;
			$done    = $end;
		}
		$at = $next;
	}
	return $result . substr( $html, $done );
}

/**
 * Attributes of a tag. When one is repeated, only the first counts, as in browsers.
 *
 * @param string $text Attributes as written.
 * @return array Name => array( value, as written ).
 */
function tag_attributes( $text ) {
	$attributes = array();
	preg_match_all( '~([^\s/>=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>"\'][^\s>]*+))?+)?+~', $text, $matches, PREG_SET_ORDER );
	foreach ( $matches as $match ) {
		$name = strtolower( $match[1] );
		if ( ! isset( $attributes[ $name ] ) ) {
			$attributes[ $name ] = array( count( $match ) > 2 ? trim( html_entity_decode( (string) end( $match ), ENT_QUOTES | ENT_HTML5 ) ) : '', $match[0] );
		}
	}
	return $attributes;
}

/**
 * An attribute, ready to be put among those of a tag.
 *
 * @param string $name  Name.
 * @param string $value Value.
 * @return array See tag_attributes().
 */
function attribute( $name, $value ) {
	// Not esc_attr(): it leaves what looks encoded already, and a page inside an attribute must come out as it went in.
	return array( $value, $name . '="' . htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"' );
}

/**
 * Writes a tag.
 *
 * @param string $name       Name.
 * @param array  $attributes See tag_attributes().
 * @return string
 */
function tag( $name, array $attributes ) {
	return '<' . $name . rtrim( ' ' . implode( ' ', array_column( $attributes, 1 ) ) ) . '>';
}

/**
 * Value of an attribute.
 *
 * @param array  $attributes See tag_attributes().
 * @param string $name       Name.
 * @return string Empty when it is not there.
 */
function value_of( array $attributes, $name ) {
	return isset( $attributes[ $name ] ) ? $attributes[ $name ][0] : '';
}

/**
 * Puts something in the head of the page, before the first tag that loads or runs anything.
 *
 * @param string $html Page.
 * @param string $code What to put.
 * @return string
 */
function put_first( $html, $code ) {
	$put = false;
	return walk_tags(
		$html,
		array( 'script', 'link', 'style', 'noscript', '/head', 'body' ),
		static function ( $name, $tag ) use ( &$put, $code ) {
			if ( $put ) {
				return null;
			}
			$put = true;
			return $code . $tag;
		}
	);
}

/**
 * A script of ours to write in the page. The attributes ask what joins or delays scripts to leave it where it is, and
 * OPConsent not to hold it back: it loads nothing.
 *
 * @param string $code Code.
 * @return string
 */
function own_script( $code ) {
	return '<script data-openplug-own data-cfasync="false" data-noptimize="1" data-no-optimize="1" nowprocket>' . $code . '</script>';
}

/**
 * Whether OPConsent is on this site: it decides what may start, and we only make it start later.
 *
 * @return bool
 */
function has_consent() {
	return function_exists( 'OpenPlug\\Consent\\hold_back' );
}

/**
 * Whether the page has a cookie banner that is not OPConsent. Those look for scripts and frames as they were written: if
 * we changed them first, something could start without a yes.
 *
 * @param string $html Page.
 * @return bool
 */
function has_other_banner( $html ) {
	$found = false;
	walk_tags(
		$html,
		array( 'script' ),
		static function ( $name, $tag, $attributes, $code ) use ( &$found ) {
			$found = $found || preg_match( '~iubenda\.com/(?:cs|autoblocking)|cs\.iubenda\.com|_iub\.csConfiguration|cookiebot\.com|cookielaw\.org|onetrust|cookieyes|cookie-law-info|cookie-notice|cmplz|complianz|borlabs|usercentrics|termly\.io|didomi|axept\.io|axeptio|klaroconfig|tarteaucitron|osano\.com|cookiefirst|cookie-script\.com|real-cookie-banner|moove_gdpr|consentmanager\.net|trustarc|cookiehub|quantcast\.mgr|cookieinformation~i', $tag . str_replace( '\\/', '/', $code ) );
			return null;
		}
	);
	return (bool) $found;
}

/**
 * Remembers what a page could do better, while we read it for something else.
 *
 * @param array  $memory Memory of the job.
 * @param string $html   Page.
 * @param string $url    Its address. The same page can come more than once, and counts once.
 * @return array
 */
function note_gains( array $memory, $html, $url ) {
	if ( isset( $memory['weighed'][ $url ] ) ) {
		return $memory;
	}
	$memory['weighed'][ $url ] = 1;
	$gains = ( isset( $memory['gains'] ) ? $memory['gains'] : array() ) + array(
		'pages'  => 0,
		'late'   => array(),
		'frames' => array(),
		'styles' => 0,
		'banner' => false,
	);
	++$gains['pages'];
	$gains['styles'] = max( $gains['styles'], style_bytes( $html ) );
	$gains['banner'] = $gains['banner'] || has_other_banner( $html );
	$gains['late']  += array_fill_keys( late_names( $html ), 1 );
	foreach ( count_frames( $html ) as $name => $count ) {
		$gains['frames'][ $name ] = $count + ( isset( $gains['frames'][ $name ] ) ? $gains['frames'][ $name ] : 0 );
	}
	$memory['gains'] = $gains;
	return $memory;
}

/**
 * Saves what the pages could do better.
 *
 * @param array $memory See note_gains().
 * @param bool  $whole  Whether the site was looked at for this. Otherwise it was only a few pages, which add to what is
 *                      known and take nothing away.
 */
function save_gains( array $memory, $whole = true ) {
	if ( empty( $memory['gains']['pages'] ) ) {
		return;
	}
	$gains = $memory['gains'];
	$old   = gains();
	if ( ! $whole && $old['pages'] > $gains['pages'] ) {
		$gains = array(
			'pages'  => $old['pages'],
			'late'   => $gains['late'] + $old['late'],
			'frames' => $old['frames'] + $gains['frames'],
			'styles' => max( $gains['styles'], $old['styles'] ),
			'banner' => $gains['banner'],
		);
	}
	update_option( 'openplug_cache_found', array( 'time' => time() ) + $gains, false );
}

/**
 * What the pages could do better, from the last time we read them.
 *
 * @return array time (0: never), pages (how many), late (names of the services => 1), frames (names => how many videos
 *               and maps), styles (the most bytes a page waits for), banner (whether there is a cookie banner that is not OPConsent).
 */
function gains() {
	$gains = get_option( 'openplug_cache_found' );
	return ( is_array( $gains ) ? $gains : array() ) + array(
		'time'   => 0,
		'pages'  => 0,
		'late'   => array(),
		'frames' => array(),
		'styles' => 0,
		'banner' => false,
	);
}

/**
 * Says what we found for an improvement on the pages we read.
 *
 * @param string $name Improvement.
 * @return array{0:bool|null,1:string} Whether it is of use (null: we can't tell), and what to say.
 */
function gain_in_words( $name ) {
	$gains = gains();
	if ( 'styles' === $name && ! settings()->get( 'on' ) ) {
		return array( false, __( 'It needs the ready-made pages: it is worked out once, when a copy is made. Make your site faster first, with the button above.', 'openplug-cache' ) );
	}
	if ( ! $gains['time'] ) {
		return array( null, '' );
	}
	if ( 'late' === $name ) {
		$names = array_keys( $gains['late'] );
		if ( ! $names ) {
			return array( false, __( 'On the pages we read there is nothing of this kind, so there is nothing to gain.', 'openplug-cache' ) );
		}
		/* translators: %s: names of services, such as Google Analytics. */
		$text = sprintf( __( 'On your pages: %s.', 'openplug-cache' ), implode( ', ', $names ) );
		return array( true, $gains['banner'] ? $text . ' ' . __( 'Your cookie banner goes first: what it looks after in the page stays as it is, so some may not wait.', 'openplug-cache' ) : $text );
	}
	if ( 'frames' === $name ) {
		if ( ! $gains['frames'] ) {
			return array( false, __( 'The pages we read have no videos or maps, so there is nothing to gain.', 'openplug-cache' ) );
		}
		if ( $gains['banner'] && ! has_consent() ) {
			return array( false, __( 'Your cookie banner looks after your videos and maps already: we leave them to it.', 'openplug-cache' ) );
		}
		$list = array();
		foreach ( $gains['frames'] as $who => $count ) {
			$list[] = $who . ' (' . number_format_i18n( $count ) . ')';
		}
		/* translators: %s: names and numbers, such as "YouTube (3), Google Maps (1)". */
		return array( true, sprintf( __( 'On the pages we read: %s.', 'openplug-cache' ), implode( ', ', $list ) ) );
	}
	if ( 'styles' === $name ) {
		if ( $gains['styles'] < 60 * KB_IN_BYTES ) {
			return array( false, __( 'Your styles are light already, so there is nothing to gain.', 'openplug-cache' ) );
		}
		/* translators: %s: size, such as 410 KB. */
		return array( true, sprintf( __( 'Now a page can wait for up to %s of styles, before they are compressed.', 'openplug-cache' ), size_format( $gains['styles'] ) ) );
	}
	return array( null, '' );
}

/**
 * Says in the bar of the trial what an improvement did to this page.
 *
 * @param string $name Improvement.
 * @return string
 */
function trial_text( $name ) {
	$notes = improved();
	$note  = isset( $notes[ $name ] ) ? $notes[ $name ] : array();
	if ( ! empty( $note['strict'] ) ) {
		return __( 'Your site has a security rule that forbids code written in the page (Content-Security-Policy), so this page stays as it is.', 'openplug-cache' );
	}
	if ( 'late' === $name ) {
		if ( empty( $note['names'] ) ) {
			return __( 'This page has no chat, ads or statistics that we know.', 'openplug-cache' );
		}
		/* translators: %s: names of services. */
		$text = sprintf( __( 'These wait until you move, or for ten seconds: %s.', 'openplug-cache' ), implode( ', ', $note['names'] ) );
		return empty( $note['banner'] ) ? $text : $text . ' ' . __( 'Your cookie banner goes first: what it looks after in the page starts when it says so.', 'openplug-cache' );
	}
	if ( 'frames' === $name ) {
		if ( ! empty( $note['banner'] ) ) {
			return __( 'Your cookie banner looks after the videos and the maps of this page, so they stay as they are.', 'openplug-cache' );
		}
		if ( empty( $note['count'] ) ) {
			return __( 'This page has no videos or maps that can wait for a click.', 'openplug-cache' );
		}
		/* translators: %s: number of videos and maps. */
		$text = sprintf( _n( '%s video or map waits for a click.', '%s videos and maps wait for a click.', $note['count'], 'openplug-cache' ), number_format_i18n( $note['count'] ) );
		return $note['waiting'] ? $text . ' ' . __( 'The covers are on their way: load the page again in a minute.', 'openplug-cache' ) : $text;
	}
	if ( 'first' === $name ) {
		/* translators: %s: name of a file. */
		return empty( $note['name'] ) ? __( 'We know of no big picture at the top of this page: it stays as it is.', 'openplug-cache' ) : sprintf( __( 'The browser asks for %s before the other pictures.', 'openplug-cache' ), $note['name'] );
	}
	if ( 'styles' === $name ) {
		if ( empty( $note['before'] ) ) {
			return __( 'The styles of this page can’t be shortened, so it stays as it is.', 'openplug-cache' );
		}
		if ( '' !== $note['why'] ) {
			return 'big' === $note['why'] ? __( 'This page uses most of its styles, so it stays as it is.', 'openplug-cache' ) : __( 'The styles of this page are too many to look at in a short time, so it stays as it is.', 'openplug-cache' );
		}
		/* translators: 1: size, such as 38 KB, 2: size, such as 410 KB. */
		return sprintf( __( 'This page starts with %1$s of styles in place of %2$s, and the rest comes right after. Try the menus and what opens or slides.', 'openplug-cache' ), size_format( $note['after'] ), size_format( $note['before'] ) );
	}
	return '';
}

/**
 * Prints the improvements, each with how it is and its button.
 */
function render_improvements() {
	settings()->open_panel( __( 'Show the page sooner', 'openplug-cache' ), __( 'These change how your pages load, so you try each one privately first: only you see it, then you decide.', 'openplug-cache' ), false, 'openplug-cache-more' );
	if ( ! gains()['time'] && 'running' !== job()['state'] ) {
		echo '<div class="openplug-cache-in"><p>' . esc_html__( 'We have not looked at your pages yet. We only read them, and tell you which of these are of use.', 'openplug-cache' ) . '</p>';
		job_button( 'look', __( 'Look at my pages', 'openplug-cache' ) );
		echo '</div>';
	}
	echo '<ul class="openplug-cache-gains">';
	foreach ( improvements() as $name => $item ) {
		$on                    = (bool) settings()->get( $name );
		list( $useful, $text ) = $on ? array( true, '' ) : gain_in_words( $name );
		echo '<li><h3>' . esc_html( $item['title'] ) . ' <span class="openplug-mood openplug-' . ( $on ? 'good' : 'off' ) . '">' . esc_html( $on ? __( 'On', 'openplug-cache' ) : __( 'Off', 'openplug-cache' ) ) . '</span>';
		if ( ! empty( $item['careful'] ) ) {
			echo ' <span class="openplug-mood openplug-warning">' . esc_html__( 'Experimental', 'openplug-cache' ) . '</span>';
		}
		echo '</h3><p>' . esc_html( $item['text'] ) . '</p>';
		if ( '' !== $text ) {
			echo '<p><strong>' . esc_html( $text ) . '</strong></p>';
		}
		if ( 'first' === $name ) {
			render_first( $on );
		}
		echo '<div class="openplug-cache-more">';
		if ( $on ) {
			settings()->open_form( 'openplug_cache_improve' );
			echo '<input type="hidden" name="what" value="' . esc_attr( $name ) . '"><button type="submit" class="button">' . esc_html__( 'Switch off', 'openplug-cache' ) . '</button></form>';
		} elseif ( false !== $useful && 'first' !== $name ) {
			echo '<a class="button" href="' . esc_url( trial_url( $name ) ) . '">' . esc_html__( 'Try it privately', 'openplug-cache' ) . '<span class="screen-reader-text">: ' . esc_html( $item['title'] ) . '</span></a>';
		}
		echo '</div></li>';
	}
	echo '</ul>';
	if ( gains()['time'] && 'running' !== job()['state'] ) {
		echo '<div class="openplug-cache-in">';
		job_button( 'look', __( 'Look at my pages again', 'openplug-cache' ) );
		echo '</div>';
	}
	settings()->close_panel();
}

/**
 * Switches an improvement off. They go on only from the trial.
 */
function handle_improvement() {
	settings()->verify( 'openplug_cache_improve' );
	$name = isset( $_POST['what'] ) ? sanitize_key( $_POST['what'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( ! isset( improvements()[ $name ] ) ) {
		settings()->finish( '' );
	}
	settings()->update( array( $name => 0 ) );
	'frames' === $name && delete_covers();
	settings()->finish( '', __( 'Off: your pages load as they did before.', 'openplug-cache' ) );
}
