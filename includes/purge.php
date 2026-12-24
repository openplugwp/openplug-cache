<?php
/**
 * Clears the copies when something changes.
 *
 * @package OpenPlug\Cache
 */

namespace OpenPlug\Cache;

defined( 'ABSPATH' ) || exit;

add_action( 'transition_post_status', __NAMESPACE__ . '\\on_status_change', 10, 3 );
add_action( 'clean_post_cache', __NAMESPACE__ . '\\on_post_change', 10, 2 );
add_action( 'post_updated', __NAMESPACE__ . '\\on_post_updated', 10, 3 );
foreach ( array( 'wp_trash_post', 'before_delete_post', 'delete_attachment' ) as $openplug_cache_hook ) {
	add_action( $openplug_cache_hook, __NAMESPACE__ . '\\before_post_change' );
}
add_filter( 'wp_insert_post_empty_content', __NAMESPACE__ . '\\before_post_save', 10, 2 );
add_filter( 'pre_wp_update_comment_count_now', __NAMESPACE__ . '\\before_comment_count' );
add_action( 'wp_update_comment_count', __NAMESPACE__ . '\\on_comment' );
add_action( 'profile_update', __NAMESPACE__ . '\\on_user_change' );
add_action( 'delete_user', __NAMESPACE__ . '\\on_user_change' );
foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $openplug_cache_hook ) {
	add_action( $openplug_cache_hook, __NAMESPACE__ . '\\on_option_change' );
}
foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'wp_delete_nav_menu', 'edited_term', 'delete_term', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'openplug_forward_changed' ) as $openplug_cache_hook ) {
	add_action( $openplug_cache_hook, __NAMESPACE__ . '\\clear_soon', 10, 0 );
}
unset( $openplug_cache_hook );
add_action( 'load-options.php', __NAMESPACE__ . '\\on_settings_saved' );
add_action( 'openplug_cache_tidy', __NAMESPACE__ . '\\tidy' );

/**
 * Deletes a folder and everything in it.
 *
 * @param string $folder Folder.
 */
function delete_tree( $folder ) {
	if ( ! is_dir( $folder ) || is_link( $folder ) ) {
		return;
	}
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Another request may be deleting too.
	foreach ( (array) @scandir( $folder ) as $name ) {
		if ( '.' === $name || '..' === $name || false === $name ) {
			continue;
		}
		$path = $folder . '/' . $name;
		is_dir( $path ) && ! is_link( $path ) ? delete_tree( $path ) : @unlink( $path );
	}
	@rmdir( $folder );
	// phpcs:enable
}

/**
 * Notes the time, so that pages being made right now are not stored.
 */
function mark_cleared() {
	if ( is_dir( folder() ) ) {
		write_file( folder() . '/cleared', sprintf( '%.6F', microtime( true ) ) );
	}
}

/**
 * Folders with the copies of a site: one for each of its hosts.
 *
 * @param int $id Site, the current one if missing.
 * @return string[]
 */
function places( $id = 0 ) {
	if ( ! is_multisite() ) {
		return array( folder() . '/pages' );
	}
	$id     = $id ? $id : get_current_blog_id();
	$config = engine_config();
	$places = array();
	foreach ( $config ? $config['sites'] : array() as $host => $paths ) {
		foreach ( $paths as $path => $site ) {
			if ( $site['id'] === $id ) {
				$places[] = folder() . '/pages/' . str_replace( ':', '_', $host ) . rtrim( $path, '/' );
			}
		}
	}
	return $places;
}

/**
 * Clears everything.
 */
function purge_all() {
	if ( ! is_dir( folder() ) ) {
		return;
	}
	mark_cleared();
	foreach ( places() as $place ) {
		delete_tree( $place );
	}
	if ( ! is_multisite() ) {
		wp_delete_file( folder() . '/size' );
	}
	schedule_preload();

	/** Fires after the whole cache is cleared, for example to clear a CDN too. */
	do_action( 'openplug_cache_cleared' );
}

/**
 * Clears one address, with its numbered pages.
 *
 * @param string $url Full address.
 */
function purge_url( $url ) {
	$part = wp_parse_url( $url );
	if ( empty( $part['host'] ) ) {
		return;
	}
	$file = copy_file( host_of( $url ), isset( $part['path'] ) ? $part['path'] : '/' );
	if ( null === $file ) {
		return;
	}
	mark_cleared();
	$folder = dirname( $file );
	foreach ( glob_in( $folder, 'index*.html*' ) as $copy ) {
		wp_delete_file( $copy );
	}
	global $wp_rewrite;
	delete_tree( $folder . '/' . ( $wp_rewrite ? $wp_rewrite->pagination_base : 'page' ) );
	foreach ( glob_in( $folder, ( $wp_rewrite ? $wp_rewrite->comments_pagination_base : 'comment-page' ) . '-*' ) as $comments ) {
		delete_tree( $comments );
	}

	/**
	 * Fires after one address is cleared.
	 *
	 * @param string $url Full address.
	 */
	do_action( 'openplug_cache_cleared_url', $url );
}

/**
 * Clears what is under the address of a post: its other pages, comments, and what plugins add there.
 *
 * @param string $url Full address.
 */
function purge_below( $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( false !== strpos( $url, '?' ) || '' === trim( $path, '/' ) || trailingslashit( $url ) === trailingslashit( home() ) ) {
		return; // The whole site is under the home page.
	}
	$file = copy_file( host_of( $url ), $path );
	if ( $file ) {
		mark_cleared();
		delete_tree( dirname( $file ) );
	}
}

/**
 * Files of a folder that match a pattern.
 *
 * @param string $folder  Folder.
 * @param string $pattern Pattern for glob().
 * @return string[]
 */
function glob_in( $folder, $pattern ) {
	$found = is_dir( $folder ) ? glob( addcslashes( $folder, '*?[]\\' ) . '/' . $pattern ) : array();
	return $found ? $found : array();
}

/**
 * Notes what to clear at the end of this request, when everything is saved, and once for many changes.
 *
 * @param true|int|\WP_Post|string[] $what Everything, the pages about a post as it will be or as it is now, or some addresses.
 */
function clear_soon( $what = true ) {
	static $all = false, $posts = array(), $urls = array(), $links = array(), $planned = false;
	if ( ! is_dir( folder() ) ) {
		return;
	}
	if ( is_multisite() && ms_is_switched() ) {
		purge_all(); // Another site of the network: later on we would be back on ours.
		return;
	}
	if ( true === $what ) {
		$all = true;
	} elseif ( is_array( $what ) ) {
		$urls += array_flip( array_filter( $what, 'is_string' ) );
	} elseif ( $what instanceof \WP_Post ) {
		$urls   += array_flip( related_urls( $what ) );
		$links[] = (string) get_permalink( $what );
	} else {
		$posts[ $what ] = true;
	}
	if ( $planned ) {
		return;
	}
	$planned = true;
	$clear   = function () use ( &$all, &$posts, &$urls, &$links, &$planned ) {
		$planned = false;
		if ( ! $all ) {
			foreach ( array_keys( $posts ) as $id ) {
				$post = get_post( $id );
				if ( $post && is_post_status_viewable( $post->post_status ) ) {
					$urls   += array_flip( related_urls( $post ) );
					$links[] = (string) get_permalink( $post );
				}
			}
			array_map( __NAMESPACE__ . '\\purge_below', array_unique( $links ) );
			array_map( __NAMESPACE__ . '\\purge_url', array_map( 'strval', array_keys( $urls ) ) );
		} else {
			purge_all();
		}
		$all   = false;
		$posts = array();
		$urls  = array();
		$links = array();
	};
	if ( did_action( 'shutdown' ) ) {
		$clear();
	} else {
		add_action( 'shutdown', $clear, 100 );
	}
}

/**
 * Whether visitors can open a post at its own address.
 *
 * @param \WP_Post $post Post.
 * @return bool
 */
function has_page( $post ) {
	return is_post_type_viewable( $post->post_type ) && ( is_post_status_viewable( $post->post_status ) || 'inherit' === $post->post_status );
}

/**
 * Clears what shows a post when it is published, changed or taken away.
 *
 * @param string   $new  New status.
 * @param string   $old  Old status.
 * @param \WP_Post $post Post.
 */
function on_status_change( $new, $old, $post ) {
	if ( ! is_post_status_viewable( $new ) && ! is_post_status_viewable( $old ) ) {
		return;
	}
	if ( is_post_type_viewable( $post->post_type ) ) {
		clear_soon( 'all' === settings()->get( 'clear' ) ? true : (int) $post->ID );
	} elseif ( shows_elsewhere( $post->post_type ) ) {
		clear_soon();
	}
}

/**
 * Whether posts without a page of their own may be part of other pages. What visitors send, such as the message of a form, must not clear the cache.
 *
 * @param string $type Post type.
 * @return bool
 */
function shows_elsewhere( $type ) {
	/**
	 * Filters the post types that have no page of their own and appear in others: a change to them clears everything.
	 *
	 * @param string[] $types Post types.
	 */
	$types = apply_filters( 'openplug_cache_post_types', array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'nav_menu_item', 'custom_css', 'openplug_form' ) );
	if ( in_array( $type, $types, true ) ) {
		return true;
	}
	// Others, such as slides, only when who writes on the site changes them.
	$type = in_array( $type, array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request' ), true ) ? null : get_post_type_object( $type );
	return $type && $type->show_ui && current_user_can( 'edit_posts' ) && current_user_can( $type->cap->edit_posts );
}

/**
 * Clears what shows a post when its data change in other ways, as the price or the stock of a product.
 *
 * @param int      $id   Post ID.
 * @param \WP_Post $post Post.
 */
function on_post_change( $id, $post ) {
	if ( $post instanceof \WP_Post && ! before_comment_count( null, 'ask' ) && 'inherit' !== $post->post_status && has_page( $post ) ) {
		clear_soon( 'all' === settings()->get( 'clear' ) ? true : (int) $id );
	}
}

/**
 * Notes the addresses of a post while it still has them: soon it may be somewhere else, or nowhere.
 *
 * @param int $id Post ID.
 */
function before_post_change( $id ) {
	$post = get_post( $id );
	if ( $post && ! has_page( $post ) ) {
		doing_action( 'before_delete_post' ) && on_status_change( 'trash', $post->post_status, $post );
	} elseif ( $post ) {
		clear_soon( 'all' === settings()->get( 'clear' ) ? true : $post );
	}
}

/**
 * The first hook of a save: the ones after it come when a post in the trash has already lost its address.
 *
 * @param bool  $empty Passed through.
 * @param array $data  Post data.
 * @return bool
 */
function before_post_save( $empty, $data ) {
	empty( $data['ID'] ) || before_post_change( $data['ID'] );
	return $empty;
}

/**
 * Clears everything when a page moves with the ones under it.
 *
 * @param int      $id     Post ID.
 * @param \WP_Post $after  New version.
 * @param \WP_Post $before Old version.
 */
function on_post_updated( $id, $after, $before ) {
	if ( is_post_type_hierarchical( $after->post_type ) && has_page( $before ) && ( $after->post_name !== $before->post_name || $after->post_parent !== $before->post_parent ) ) {
		get_children( array( 'post_parent' => $id, 'post_type' => $after->post_type, 'numberposts' => 1, 'fields' => 'ids' ) ) && clear_soon();
	}
}

/**
 * Addresses that show a post: its own, the archives, and every page above it.
 *
 * @param \WP_Post $post Post.
 * @return string[]
 */
function related_urls( $post ) {
	$link   = (string) get_permalink( $post );
	$urls   = array( home_url( '/' ), $link, get_post_type_archive_link( $post->post_type ), get_author_posts_url( $post->post_author ) );
	$urls[] = get_option( 'page_for_posts' ) ? get_permalink( get_option( 'page_for_posts' ) ) : '';
	if ( 'post' === $post->post_type ) {
		list( $year, $month, $day ) = explode( '-', substr( $post->post_date, 0, 10 ) );
		array_push( $urls, get_year_link( $year ), get_month_link( $year, $month ), get_day_link( $year, $month, $day ) );
	}
	// "/it/wines/red/" is also about "/it/wines/" and "/it/", the home page of a language.
	$path = (string) wp_parse_url( $link, PHP_URL_PATH );
	$root = substr( $link, 0, (int) strpos( $link, '/', 8 ) );
	while ( strlen( $path ) > 1 && false === strpos( $link, '?' ) ) {
		$path   = substr( $path, 0, (int) strrpos( rtrim( $path, '/' ), '/' ) + 1 );
		$urls[] = $root . $path;
	}
	foreach ( get_object_taxonomies( $post ) as $taxonomy ) {
		foreach ( is_taxonomy_viewable( $taxonomy ) ? (array) get_the_terms( $post, $taxonomy ) : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$urls[] = get_term_link( $term );
				foreach ( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) as $ancestor ) {
					$urls[] = get_term_link( $ancestor, $taxonomy );
				}
			}
		}
	}

	/**
	 * Filters the addresses cleared when a post changes.
	 *
	 * @param array    $urls Addresses.
	 * @param \WP_Post $post Post.
	 */
	$urls = apply_filters( 'openplug_cache_related_urls', $urls, $post );
	return array_values( array_unique( array_filter( $urls, function ( $url ) { return is_string( $url ) && '' !== $url; } ) ) );
}

/**
 * Remembers that comments are being counted: it cleans the data of the post, but only its page changes.
 *
 * @param int|null    $count Passed through.
 * @param string|bool $set   True or false to change it, 'ask' to know.
 * @return int|null|bool
 */
function before_comment_count( $count, $set = true ) {
	static $counting = false;
	if ( 'ask' === $set ) {
		return $counting;
	}
	$counting = false !== $set;
	return $count;
}

/**
 * Clears a post when its comments change.
 *
 * @param int $id Post ID.
 */
function on_comment( $id ) {
	before_comment_count( null, false );
	clear_soon( array( (string) get_permalink( $id ) ) );
}

/**
 * Clears everything when the name of an author changes. Customers and members don't appear on the pages.
 *
 * @param int $id User ID.
 */
function on_user_change( $id ) {
	user_can( $id, 'edit_posts' ) && clear_soon();
}

/**
 * Clears everything when a setting that visitors can see changes.
 *
 * @param string $name Option.
 */
function on_option_change( $name ) {
	if ( preg_match( '~^(?:widget_.*|theme_mods_.*|sidebars_widgets|blogname|blogdescription|site_icon|permalink_structure|category_base|tag_base|show_on_front|page_on_front|page_for_posts|posts_per_page|date_format|time_format|start_of_week|timezone_string|gmt_offset|sticky_posts|WPLANG|woocommerce_(?:currency.*|price_.*|tax_.*|calc_taxes|prices_include_tax|manage_stock|stock_format|hide_out_of_stock_items|default_catalog_orderby|coming_soon|demo_store.*|store_notice|.*_page_id))$~', $name ) || is_settings_page( $name ) ) {
		clear_soon();
	}
}

/**
 * Whether an option changes because somebody saves a page of settings that does not go through options.php, as those of
 * shops and of many plugins.
 *
 * @param string $name Option.
 * @return bool
 */
function is_settings_page( $name ) {
	return is_admin() && ! wp_doing_ajax() && isset( $_SERVER['REQUEST_METHOD'], $GLOBALS['pagenow'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
		&& in_array( $GLOBALS['pagenow'], array( 'admin.php', 'options-general.php', 'themes.php' ), true )
		&& ! preg_match( '~^(?:_(?:site_)?transient_|cron$|openplug_)~', $name ) && function_exists( 'wp_get_current_user' ) && current_user_can( 'manage_options' );
}

/**
 * Clears everything when a page of settings is saved, of WordPress or of a plugin: titles, colors, notices.
 */
function on_settings_saved() {
	isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && current_user_can( 'manage_options' ) && clear_soon();
}

/**
 * Deletes the copies that are too old, and counts the space again.
 */
function tidy() {
	$limit = time() - max( 1, (int) settings()->get( 'hours' ) ) * HOUR_IN_SECONDS - 300;
	foreach ( places() as $place ) {
		tidy_folder( $place, $limit );
	}
	is_dir( folder() ) && write_file( folder() . '/size', str_repeat( '.', (int) ceil( usage( folder() . '/pages' )[1] / 4096 ) ) );
}

/**
 * Deletes the old files of a folder, and the folder if it stays empty.
 *
 * @param string $folder Folder.
 * @param int    $limit  Time.
 */
function tidy_folder( $folder, $limit ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Another request may be deleting too.
	foreach ( is_dir( $folder ) ? (array) @scandir( $folder ) : array() as $name ) {
		$path = $folder . '/' . $name;
		if ( '.' === $name || '..' === $name || false === $name ) {
			continue;
		}
		if ( is_dir( $path ) ) {
			tidy_folder( $path, $limit );
			@rmdir( $path ); // Only succeeds when empty.
		} elseif ( @filemtime( $path ) < $limit ) {
			@unlink( $path );
		}
	}
	// phpcs:enable
}

/**
 * Number of pages and bytes in the cache.
 *
 * @param string $folder Folder, for the inner calls. If missing, those of this site.
 * @return int[]
 */
function usage( $folder = '' ) {
	$total = array( 0, 0 );
	if ( '' === $folder ) {
		foreach ( places() as $place ) {
			$inner     = usage( $place );
			$total[0] += $inner[0];
			$total[1] += $inner[1];
		}
		return $total;
	}
	foreach ( is_dir( $folder ) ? (array) @scandir( $folder ) : array() as $name ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$path = $folder . '/' . $name;
		if ( '.' === $name || '..' === $name || false === $name ) {
			continue;
		}
		if ( is_dir( $path ) ) {
			$inner     = usage( $path );
			$total[0] += $inner[0];
			$total[1] += $inner[1];
		} else {
			$total[0] += '.html' === substr( $name, -5 ) ? 1 : 0;
			$total[1] += (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
	return $total;
}
