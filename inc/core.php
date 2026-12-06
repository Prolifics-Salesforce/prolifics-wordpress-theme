<?php
/**
 * Settings, helpers, post types, addresses and redirects.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ------------------------------------------------------------------ settings */

function pl_defaults() {
	return array(
		'hs_token'        => '',
		'hs_portal_id'    => '',
		'hs_form_id'      => '',
		'hs_blog_id'      => '',
		'hs_items_table'  => 'resource_items',
		'hs_events_table' => 'happenings',
		'hs_subscription' => '',
		'hs_interest'     => '',
		'hs_journey'      => 0,
		'hs_tracking'     => 0,
		'hs_track_load'   => 0,
		'hs_track_host'   => 'js.hs-scripts.com',
		'sync_enabled'    => 0,
		'sync_minutes'    => 15,
		'push_enabled'    => 0,
		'gtm_id'          => 'GTM-P5ZMJ49Q',
		'lead_guard'      => 1,
		'avif'            => 1,
		'csp_mode'        => 'enforce',
		'csp_policy'      => '',
	);
}

function pl_opt( $key ) {
	static $opts = null;
	if ( null === $opts || 'reset' === $key ) {
		$opts = wp_parse_args( (array) get_option( 'pl_settings', array() ), pl_defaults() );
		if ( 'reset' === $key ) {
			return null;
		}
	}
	// The token can live in wp-config.php instead of the database: define( 'PROLIFICS_HUBSPOT_TOKEN', '...' );
	if ( 'hs_token' === $key && defined( 'PROLIFICS_HUBSPOT_TOKEN' ) && PROLIFICS_HUBSPOT_TOKEN ) {
		return (string) PROLIFICS_HUBSPOT_TOKEN;
	}
	return isset( $opts[ $key ] ) ? $opts[ $key ] : '';
}

/* ------------------------------------------------------------------ helpers */

function pl_json_file( $name ) {
	static $cache = array();
	if ( ! isset( $cache[ $name ] ) ) {
		$file           = PROLIFICS_DIR . '/data/' . $name . '.json';
		$cache[ $name ] = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	return $cache[ $name ];
}

function pl_json( $data ) {
	return wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

/** Stores a value as JSON in post meta (slashed, because WordPress strips slashes on the way in). */
function pl_set_meta_json( $post_id, $key, $data ) {
	update_post_meta( $post_id, $key, wp_slash( pl_json( $data ) ) );
}

function pl_get_meta_json( $post_id, $key ) {
	$raw = get_post_meta( $post_id, $key, true );
	if ( is_array( $raw ) ) {
		return $raw;
	}
	$data = '' === $raw ? null : json_decode( (string) $raw, true );
	return is_array( $data ) ? $data : null;
}

/** The address being asked for, without the site's base folder, slashes or query string: "services/agentforce". */
function pl_request_path() {
	static $path = null;
	if ( null === $path ) {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$uri  = (string) wp_parse_url( 'http://x' . ( '/' === substr( $uri, 0, 1 ) ? '' : '/' ) . $uri, PHP_URL_PATH );
		$base = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$uri  = trim( rawurldecode( $uri ), '/' );
		if ( '' !== $base && 0 === strpos( $uri . '/', $base . '/' ) ) {
			$uri = trim( substr( $uri, strlen( $base ) ), '/' );
		}
		$path = preg_replace( '#^index\.php/?#', '', $uri );
	}
	return $path;
}

function pl_assets_uri() {
	return get_template_directory_uri() . '/assets';
}

function pl_seo_plugin_active() {
	return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' );
}

/* ------------------------------------------------------------------ theme setup and post types */

add_action(
	'after_setup_theme',
	function () {
		add_theme_support( 'title-tag' );
		add_theme_support( 'post-thumbnails' );
		add_theme_support( 'html5', array( 'style', 'script', 'gallery', 'caption' ) );
		add_theme_support( 'responsive-embeds' );
		add_post_type_support( 'page', 'excerpt' );
	}
);

function pl_resource_types() {
	// "kind" says where the type lives: an article (a Post with that category) or a resource item.
	return array(
		array( 'slug' => 'blog', 'label' => 'Blogs', 'one' => 'Blog', 'kind' => 'post', 'tag' => 'blog' ),
		array( 'slug' => 'news', 'label' => 'News', 'one' => 'News', 'kind' => 'post', 'tag' => 'news' ),
		array( 'slug' => 'case-study', 'label' => 'Case Studies', 'one' => 'Case Study', 'kind' => 'post', 'tag' => 'case study' ),
		array( 'slug' => 'planning-guide', 'label' => 'Planning Guides', 'one' => 'Planning Guide', 'kind' => 'post', 'tag' => 'planning guide' ),
		array( 'slug' => 'one-pager', 'label' => 'One Pagers', 'one' => 'One Pager', 'kind' => 'row', 'option' => 'one_pager' ),
		array( 'slug' => 'video', 'label' => 'Videos', 'one' => 'Video', 'kind' => 'row', 'option' => 'video' ),
	);
}

add_action(
	'init',
	function () {
		register_post_type(
			'pl_item',
			array(
				'labels'       => array(
					'name'          => 'Resource Items',
					'singular_name' => 'Resource Item',
					'menu_name'     => 'One Pagers & Videos',
					'add_new_item'  => 'Add a one pager or video',
					'edit_item'     => 'Edit resource item',
					'all_items'     => 'All one pagers & videos',
				),
				'description'  => 'One pagers (a file to download) and videos (a YouTube link) in the Resources library.',
				'public'       => true,
				'show_in_rest' => true,
				'has_archive'  => false,
				'rewrite'      => false,
				'query_var'    => 'pl_item',
				'menu_icon'    => 'dashicons-media-document',
				'menu_position' => 6,
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
			)
		);
		register_post_type(
			'pl_event',
			array(
				'labels'       => array(
					'name'          => 'Events',
					'singular_name' => 'Event',
					'add_new_item'  => 'Add an event',
					'edit_item'     => 'Edit event',
					'all_items'     => 'All events',
				),
				'description'  => 'Events, webinars and campaigns shown on the Events page.',
				'public'       => true,
				'show_in_rest' => true,
				'has_archive'  => false,
				'rewrite'      => false,
				'query_var'    => 'pl_event',
				'menu_icon'    => 'dashicons-calendar-alt',
				'menu_position' => 7,
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
			)
		);
	}
);

// Posts are the library's articles: say so in the admin menu.
add_filter(
	'post_type_labels_post',
	function ( $labels ) {
		$labels->menu_name = 'Articles';
		$labels->name      = 'Articles';
		$labels->all_items = 'All articles';
		$labels->add_new_item = 'Add an article (blog, news, case study, planning guide)';
		return $labels;
	}
);

/* ------------------------------------------------------------------ addresses
   /resources/article/<slug>  a Post          /resources/item/<slug>  a resource item          /events/<slug>  an event
   Done with the "request" filter, so no rewrite rules need flushing. */

function pl_public_path( $post ) {
	$post = get_post( $post );
	if ( ! $post ) {
		return '';
	}
	switch ( $post->post_type ) {
		case 'post':
			return '/resources/article/' . $post->post_name;
		case 'pl_item':
			return '/resources/item/' . $post->post_name;
		case 'pl_event':
			return '/events/' . $post->post_name;
	}
	return '';
}

function pl_filter_link( $link, $post ) {
	$post = get_post( $post );
	if ( ! $post || '' === $post->post_name || in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
		return $link;
	}
	$path = pl_public_path( $post );
	return $path ? home_url( user_trailingslashit( $path ) ) : $link;
}
add_filter( 'post_link', 'pl_filter_link', 10, 2 );
add_filter( 'post_type_link', 'pl_filter_link', 10, 2 );

add_filter(
	'request',
	function ( $vars ) {
		if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $vars;
		}
		$path = pl_request_path();
		if ( preg_match( '#^resources/article/([^/]+)$#', $path, $m ) ) {
			return array( 'name' => sanitize_title( $m[1] ), 'post_type' => 'post' );
		}
		if ( preg_match( '#^resources/item/([^/]+)$#', $path, $m ) ) {
			return array( 'name' => sanitize_title( $m[1] ), 'post_type' => 'pl_item', 'pl_item' => sanitize_title( $m[1] ) );
		}
		if ( preg_match( '#^events/([^/]+)$#', $path, $m ) && 'detail' !== $m[1] ) {
			$page = get_page_by_path( 'events/' . $m[1] );
			if ( ! $page ) {
				return array( 'name' => sanitize_title( $m[1] ), 'post_type' => 'pl_event', 'pl_event' => sanitize_title( $m[1] ) );
			}
		}
		return $vars;
	}
);

/* ------------------------------------------------------------------ early routes: JSON endpoints, old addresses, stray asset paths */

add_action(
	'init',
	function () {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$path = pl_request_path();
		// The page scripts use /pl-api/...; /api/... is the previous site's address and still answers where the host lets it through.
		$api = preg_match( '#^(?:pl-)?api/(lead|resources|happenings|token)$#', $path, $m ) ? $m[1] : '';
		if ( 'token' === $api ) {
			pl_guard_issue();
		}
		if ( 'llms.txt' === $path ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Cache-Control: public, max-age=3600' );
			echo pl_llms_txt(); // phpcs:ignore WordPress.Security.EscapeOutput -- plain text
			exit;
		}
		if ( 'lead' === $api ) {
			pl_lead_handle();
		}
		if ( 'resources' === $api ) {
			pl_api_resources();
		}
		if ( 'happenings' === $api ) {
			pl_api_happenings();
		}
		// A reference to /assets/... that was not rewritten still finds its file in the theme.
		if ( 0 === strpos( $path, 'assets/' ) && false === strpos( $path, '..' ) && is_file( PROLIFICS_DIR . '/' . $path ) ) {
			wp_safe_redirect( get_template_directory_uri() . '/' . $path, 301 );
			exit;
		}
		$moved = array(
			'happenings' => '/events',
			'solutions'  => '/services',
			'dark'       => '/?theme=dark',
			'light'      => '/?theme=light',
			'resources/forward-deployed-ai-vs-consulting' => '/resources/article/forward-deployed-ai-vs-consulting',
			'resources/ai-data-readiness'                 => '/resources/article/ai-data-readiness',
			'resources/enterprise-ai-evaluation'          => '/resources/article/enterprise-ai-evaluation',
			'resources/article'                           => '/resources',
			'resources/item'                              => '/resources',
			'events/detail'                               => '/events',
		);
		$to = isset( $moved[ $path ] ) ? $moved[ $path ] : '';
		if ( ! $to && preg_match( '#^happenings/([^/]+)$#', $path, $m ) ) {
			$to = '/events/' . $m[1];
		}
		if ( ! $to && 0 === strpos( $path, 'solutions/' ) ) {
			$to = '/services';
		}
		if ( $to && ! get_page_by_path( $path ) ) {
			wp_safe_redirect( home_url( $to ), 302 );
			exit;
		}
	},
	1
);

// The blog index, category, tag, author and date archives and site search all live in the Resources library.
add_action(
	'template_redirect',
	function () {
		if ( is_category() ) {
			$slug = get_queried_object() ? get_queried_object()->slug : '';
			wp_safe_redirect( home_url( '/resources' . ( in_array( $slug, wp_list_pluck( pl_resource_types(), 'slug' ), true ) ? '?type=' . $slug : '' ) . '#library' ), 302 );
			exit;
		}
		// Articles, items and events have one address each: any other route to them moves there.
		if ( is_singular( array( 'post', 'pl_item', 'pl_event' ) ) && ! is_preview() ) {
			$want = pl_public_path( get_queried_object() );
			if ( $want && 'publish' === get_queried_object()->post_status && trim( $want, '/' ) !== pl_request_path() ) {
				wp_safe_redirect( home_url( $want ), 301 );
				exit;
			}
		}
		if ( is_home() || is_archive() || is_search() ) {
			wp_safe_redirect( home_url( '/resources' ), 302 );
			exit;
		}
	}
);

/* ------------------------------------------------------------------ response headers (the same set the previous hosting sent) */

add_action(
	'send_headers',
	function () {
		if ( is_admin() || ( function_exists( 'pl_htaccess_active' ) && pl_htaccess_active() ) ) {
			return;   // the .htaccess block sends these for every response, cached pages included
		}
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()' );
	}
);

/* ------------------------------------------------------------------ sitemap: pages, articles, items and events; nothing marked "hide from search engines" */

add_filter(
	'wp_sitemaps_add_provider',
	function ( $provider, $name ) {
		return in_array( $name, array( 'users', 'taxonomies' ), true ) ? false : $provider;
	},
	10,
	2
);
add_filter(
	'wp_sitemaps_posts_query_args',
	function ( $args ) {
		$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array( 'key' => '_pl_noindex', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_pl_noindex', 'value' => '1', 'compare' => '!=' ),
			),
			array(
				'relation' => 'OR',
				array( 'key' => '_pl_ev_status', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_pl_ev_status', 'value' => 'hidden', 'compare' => '!=' ),
			),
		);
		return $args;
	}
);

// Lean front end: the site ships its own styles and does not use emoji scripts or the generator tag.
add_action(
	'init',
	function () {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_head', 'wp_generator' );
		remove_action( 'wp_head', 'wlwmanifest_link' );
		remove_action( 'wp_head', 'rsd_link' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
		remove_action( 'wp_head', 'feed_links', 2 );
		remove_action( 'wp_head', 'feed_links_extra', 3 );
	}
);
