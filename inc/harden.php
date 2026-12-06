<?php
/**
 * Hardening and housekeeping (1.0.7): login surface, response headers, the site's .htaccess block,
 * /favicon.ico, /llms.txt and page-cache clearing.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ------------------------------------------------------------------ XML-RPC: off (nothing on this site uses it) */

if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && apply_filters( 'prolifics_block_xmlrpc', true ) ) {
	status_header( 403 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'XML-RPC is disabled on this site.';
	exit;
}
add_filter( 'xmlrpc_enabled', '__return_false' );
add_filter( 'pings_open', '__return_false', 99 );
add_filter(
	'wp_headers',
	function ( $headers ) {
		unset( $headers['X-Pingback'] );
		return $headers;
	}
);
remove_action( 'wp_head', 'rsd_link' );

/* ------------------------------------------------------------------ user names are not public */

add_filter(
	'rest_endpoints',
	function ( $endpoints ) {
		if ( ! is_user_logged_in() ) {
			foreach ( array_keys( $endpoints ) as $route ) {
				if ( 0 === strpos( $route, '/wp/v2/users' ) ) {
					unset( $endpoints[ $route ] );
				}
			}
		}
		return $endpoints;
	}
);

add_action(
	'init',
	function () {
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}
		$path = pl_request_path();
		// phpcs:ignore WordPress.Security.NonceVerification -- read-only check of a public address
		if ( isset( $_GET['author'] ) || 0 === strpos( $path, 'author/' ) || 'author' === $path ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	},
	1
);
// oEmbed answers would otherwise name the author of a page.
add_filter(
	'oembed_response_data',
	function ( $data ) {
		unset( $data['author_name'], $data['author_url'] );
		return $data;
	}
);

/* ------------------------------------------------------------------ sign-in attempts: 5 wrong passwords lock that address for 15 minutes */

function pl_login_key( $what = 'll' ) {
	return 'pl_' . $what . '_' . md5( pl_lead_ip() );
}

add_filter(
	'authenticate',
	function ( $user, $username ) {
		if ( '' === (string) $username || ! apply_filters( 'prolifics_limit_logins', true ) ) {
			return $user;
		}
		if ( (int) get_transient( pl_login_key() ) >= 5 ) {
			return new WP_Error( 'pl_locked', '<strong>Too many attempts.</strong> Sign-in from your address is paused for 15 minutes.' );
		}
		return $user;
	},
	99,
	2
);
add_action(
	'wp_login_failed',
	function () {
		$key = pl_login_key();
		set_transient( $key, (int) get_transient( $key ) + 1, 15 * MINUTE_IN_SECONDS );
	}
);
// The same wording for a wrong user name and a wrong password: the form does not confirm which accounts exist.
add_filter(
	'login_errors',
	function ( $error ) {
		global $errors;
		if ( is_wp_error( $errors ) && array_intersect( array( 'invalid_username', 'incorrect_password', 'invalid_email', 'invalidcombo' ), $errors->get_error_codes() ) ) {
			return 'The user name or password is not right.';
		}
		return $error;
	}
);
add_action(
	'lostpassword_post',
	function ( $errors ) {
		$key = pl_login_key( 'lp' );
		$n   = (int) get_transient( $key );
		if ( $n >= 3 && is_wp_error( $errors ) ) {
			$errors->add( 'pl_locked', 'Too many requests. Try again in 15 minutes.' );
			return;
		}
		set_transient( $key, $n + 1, 15 * MINUTE_IN_SECONDS );
	}
);

/* ------------------------------------------------------------------ headers */

/** The Content-Security-Policy for public pages. Scripts: this site, Google Tag Manager / Analytics / Ads, HubSpot, LinkedIn. */
function pl_csp() {
	$custom = trim( (string) pl_opt( 'csp_policy' ) );
	if ( '' !== $custom ) {
		return preg_replace( '/[\r\n"]+/', ' ', $custom );
	}
	$scripts = 'https://*.googletagmanager.com https://*.google-analytics.com https://*.googleadservices.com https://*.doubleclick.net https://*.google.com'
		. ' https://*.hs-scripts.com https://*.hs-analytics.net https://*.hs-banner.com https://*.hscollectedforms.net https://*.hsadspixel.net https://*.hubspot.com https://*.hsforms.net https://*.hsforms.com https://*.usemessages.com'
		. ' https://snap.licdn.com';
	return "default-src 'self'; script-src 'self' 'unsafe-inline' " . $scripts . "; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: https:; font-src 'self' data: https:;"
		. " connect-src 'self' https:; frame-src 'self' https:; media-src 'self' https:; object-src 'none'; base-uri 'self'; form-action 'self' https://*.hubspot.com https://*.hsforms.com; frame-ancestors 'self'; upgrade-insecure-requests";
}

function pl_csp_header_name() {
	$mode = (string) pl_opt( 'csp_mode' );
	if ( 'off' === $mode ) {
		return '';
	}
	return 'report' === $mode ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
}

function pl_htaccess_active() {
	$sig = (string) get_option( 'pl_htaccess_sig', '' );
	return '' !== $sig && 0 !== strpos( $sig, 'failed:' ) && 0 !== strpos( $sig, 'none:' );
}

add_action(
	'send_headers',
	function () {
		if ( function_exists( 'header_remove' ) ) {
			header_remove( 'X-Powered-By' );
		}
		if ( is_admin() || pl_htaccess_active() ) {
			return;   // the .htaccess block sends these for every response, cached pages included
		}
		if ( is_ssl() ) {
			header( 'Strict-Transport-Security: max-age=31536000' );
		}
		$name = pl_csp_header_name();
		if ( $name ) {
			header( $name . ': ' . pl_csp() );
		}
	},
	20
);
foreach ( array( 'login_init', 'admin_init', 'rest_api_init' ) as $pl_hook ) {
	add_action(
		$pl_hook,
		function () {
			if ( ! headers_sent() && function_exists( 'header_remove' ) ) {
				header_remove( 'X-Powered-By' );
			}
		},
		1
	);
}
// The sign-in page should not be listed or framed.
add_action(
	'login_init',
	function () {
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'X-Frame-Options: SAMEORIGIN' );
		}
	}
);

/* ------------------------------------------------------------------ the site's .htaccess (Apache hosting): headers for every response, files that should not be public */

function pl_htaccess_lines() {
	$lines = array(
		'# Written by the Prolifics theme. Change it under Settings > HubSpot > Security, not here.',
		'<IfModule mod_headers.c>',
		'Header always set Strict-Transport-Security "max-age=31536000"',
		'Header always set X-Content-Type-Options "nosniff"',
		'Header always set X-Frame-Options "SAMEORIGIN"',
		'Header always set Referrer-Policy "strict-origin-when-cross-origin"',
		'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()"',
		'Header always unset X-Powered-By',
		'Header unset X-Powered-By',
	);
	$name = pl_csp_header_name();
	if ( $name ) {
		$lines[] = '<IfModule mod_setenvif.c>';
		$lines[] = 'SetEnvIf Request_URI "/(wp-admin|wp-login\.php|wp-includes|wp-json|wp-cron\.php)" pl_backend';
		$lines[] = 'Header always set ' . $name . ' "' . str_replace( '"', '', pl_csp() ) . '" env=!pl_backend';
		$lines[] = '</IfModule>';
	}
	$lines[] = '</IfModule>';
	$lines[] = '<IfModule mod_authz_core.c>';
	$lines[] = '<FilesMatch "^(readme\.html|license\.txt|xmlrpc\.php|wp-config-sample\.php)$">';
	$lines[] = 'Require all denied';
	$lines[] = '</FilesMatch>';
	$lines[] = '</IfModule>';
	return (array) apply_filters( 'prolifics_htaccess_lines', $lines );
}

/** Writes (or removes) the block. After writing, the home page is requested once: if the server then errors, the block is taken out again. */
function pl_htaccess_sync( $force = false ) {
	global $is_apache, $is_litespeed;
	$lines = apply_filters( 'prolifics_write_htaccess', true ) ? pl_htaccess_lines() : array();
	$want  = md5( implode( "\n", $lines ) . PROLIFICS_VERSION );
	$have  = (string) get_option( 'pl_htaccess_sig', '' );
	if ( ! $force && ( $have === $want || $have === 'failed:' . $want || $have === 'none:' . $want ) ) {
		return $have;
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	$file = get_home_path() . '.htaccess';
	if ( ( ! $is_apache && ! $is_litespeed ) || ! is_file( $file ) || ! wp_is_writable( $file ) ) {
		update_option( 'pl_htaccess_sig', 'none:' . $want, false );
		return 'none:' . $want;
	}
	$ok = insert_with_markers( $file, 'Prolifics', $lines );
	if ( $ok && $lines ) {
		$r    = wp_remote_get( add_query_arg( 'pl_check', time(), home_url( '/' ) ), array( 'timeout' => 10, 'redirection' => 2 ) );
		$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		if ( $code >= 500 ) {
			insert_with_markers( $file, 'Prolifics', array() );
			$ok = false;
		}
	}
	$sig = ( $ok ? '' : 'failed:' ) . $want;
	update_option( 'pl_htaccess_sig', $sig, false );
	return $sig;
}
add_action(
	'admin_init',
	function () {
		if ( current_user_can( 'manage_options' ) && ! wp_doing_ajax() ) {
			pl_htaccess_sync();
		}
	}
);
add_action(
	'switch_theme',
	function () {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$file = get_home_path() . '.htaccess';
		if ( is_file( $file ) && wp_is_writable( $file ) ) {
			insert_with_markers( $file, 'Prolifics', array() );
		}
		delete_option( 'pl_htaccess_sig' );
	}
);
add_action(
	'admin_notices',
	function () {
		if ( current_user_can( 'manage_options' ) && 0 === strpos( (string) get_option( 'pl_htaccess_sig', '' ), 'failed:' ) ) {
			echo '<div class="notice notice-warning"><p><strong>Prolifics theme:</strong> the security block could not be added to .htaccess (the server refused it), so it was taken out again. The headers are sent by the theme instead; cached pages may not carry them.</p></div>';
		}
	}
);

/* ------------------------------------------------------------------ AVIF copies of theme images (1.0.9)
 * dev/make_avif.py writes photo.webp.avif beside photo.webp. These rules, added to the theme's own assets/.htaccess,
 * send the AVIF copy to browsers that say they accept it. Tested after writing: if a theme file then fails to load,
 * the rules are taken out again.
 */

function pl_avif_rules() {
	return array(
		'<IfModule mod_mime.c>',
		'AddType image/avif .avif',
		'</IfModule>',
		'<IfModule mod_rewrite.c>',
		'RewriteEngine On',
		'RewriteCond %{HTTP_ACCEPT} image/avif',
		'RewriteCond %{REQUEST_FILENAME}.avif -f',
		'RewriteRule ^(.+)\\.(webp|png|jpe?g)$ $1.$2.avif [T=image/avif,L]',
		'</IfModule>',
		'<IfModule mod_headers.c>',
		'<FilesMatch "\\.(webp|png|jpe?g|avif)$">',
		'Header append Vary Accept',
		'</FilesMatch>',
		'</IfModule>',
	);
}

function pl_avif_sync( $force = false ) {
	global $is_apache, $is_litespeed;
	$on   = (bool) apply_filters( 'prolifics_avif', (bool) pl_opt( 'avif' ) );
	$want = ( $on ? 'on:' : 'off:' ) . PROLIFICS_VERSION;
	$have = (string) get_option( 'pl_avif_sig', '' );
	if ( ! $force && ( $have === $want || $have === 'failed:' . $want || $have === 'none:' . $want ) ) {
		return $have;
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	$file = PROLIFICS_DIR . '/assets/.htaccess';
	if ( ( ! $is_apache && ! $is_litespeed ) || ! is_file( $file ) || ! wp_is_writable( $file ) ) {
		update_option( 'pl_avif_sig', 'none:' . $want, false );
		return 'none:' . $want;
	}
	$ok = insert_with_markers( $file, 'Prolifics AVIF', $on ? pl_avif_rules() : array() );
	if ( $ok && $on ) {
		$probe = pl_assets_uri() . '/img/p_app.webp?pl_check=' . time();
		$plain = wp_remote_get( $probe, array( 'timeout' => 10 ) );
		$avif  = wp_remote_get( $probe . '1', array( 'timeout' => 10, 'headers' => array( 'Accept' => 'image/avif,image/webp,*/*' ) ) );
		// The rules stay unless the server shows they broke something. A host that cannot call itself gives no answer
		// either way; Settings > HubSpot > Security has the switch to turn AVIF off.
		$code  = is_wp_error( $plain ) ? 0 : (int) wp_remote_retrieve_response_code( $plain );
		$code2 = is_wp_error( $avif ) ? 0 : (int) wp_remote_retrieve_response_code( $avif );
		$good  = ( 0 === $code || 200 === $code ) && ( 0 === $code2 || 200 === $code2 );
		if ( ! $good ) {
			insert_with_markers( $file, 'Prolifics AVIF', array() );
			$ok = false;
		}
	}
	$sig = ( $ok ? '' : 'failed:' ) . $want;
	update_option( 'pl_avif_sig', $sig, false );
	return $sig;
}
add_action(
	'admin_init',
	function () {
		if ( current_user_can( 'manage_options' ) && ! wp_doing_ajax() ) {
			pl_avif_sync();
		}
	},
	11
);

/* ------------------------------------------------------------------ /favicon.ico: the site's own icon, not the WordPress logo */

add_action(
	'do_faviconico',
	function () {
		if ( has_site_icon() ) {
			return;
		}
		$file = PROLIFICS_DIR . '/assets/favicon.png';
		if ( is_readable( $file ) ) {
			status_header( 200 );
			header( 'Content-Type: image/png' );
			header( 'Cache-Control: public, max-age=604800' );
			header( 'Content-Length: ' . filesize( $file ) );
			readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit;
		}
	},
	1
);

/* ------------------------------------------------------------------ /llms.txt: a plain-text guide to the site for AI assistants */

function pl_llms_txt() {
	$cached = get_transient( 'pl_llms' );
	if ( is_string( $cached ) && '' !== $cached ) {
		return $cached;
	}
	$line = function ( $title, $url, $desc ) {
		$title = trim( preg_replace( '/\s*\|\s*Prolifics\s*$/', '', wp_strip_all_tags( (string) $title ) ) );
		$desc  = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $desc ) ) );
		return '- [' . str_replace( array( '[', ']' ), '', $title ) . '](' . $url . ')' . ( '' !== $desc ? ': ' . $desc : '' );
	};
	$groups = array();
	$pages  = get_posts(
		array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'menu_order title', 'order' => 'ASC' )
	);
	$home_d = '';
	foreach ( $pages as $p ) {
		if ( get_post_meta( $p->ID, '_pl_noindex', true ) ) {
			continue;
		}
		$url   = get_permalink( $p );
		$path  = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$title = (string) get_post_meta( $p->ID, '_pl_seo_title', true );
		$desc  = (string) get_post_meta( $p->ID, '_pl_seo_desc', true );
		if ( '' === $path ) {
			$home_d = $desc;
			continue;
		}
		$first = explode( '/', $path )[0];
		$name  = in_array( $first, array( 'services', 'industries', 'technologies', 'partners', 'ai' ), true ) ? ucfirst( $first ) : 'Company';
		if ( 'Ai' === $name ) {
			$name = 'Services';
		}
		$groups[ $name ][] = $line( $title ? $title : get_the_title( $p ), $url, $desc );
	}
	$out   = array( '# Prolifics', '' );
	$out[] = '> ' . ( $home_d ? trim( preg_replace( '/\s+/', ' ', $home_d ) ) : get_bloginfo( 'description' ) );
	$out[] = '';
	$out[] = 'This file lists the main pages of ' . home_url( '/' ) . ' for AI assistants and other readers. Articles, case studies and events change often: see the resource library and the sitemap.';
	foreach ( array( 'Services', 'Industries', 'Technologies', 'Partners', 'Company' ) as $name ) {
		if ( ! empty( $groups[ $name ] ) ) {
			$out[] = '';
			$out[] = '## ' . $name;
			$out   = array_merge( $out, $groups[ $name ] );
		}
	}
	$recent = array_slice( pl_library_items(), 0, 20 );
	if ( $recent ) {
		$out[] = '';
		$out[] = '## Recent resources';
		foreach ( $recent as $x ) {
			$out[] = $line( $x['title'], home_url( pl_public_path( get_post( $x['id'] ) ) ), pl_short( $x['summary'] ) );
		}
	}
	$out[] = '';
	$out[] = '## More';
	$out[] = '- [Resource library](' . home_url( '/resources' ) . ')';
	$out[] = '- [Events](' . home_url( '/events' ) . ')';
	$out[] = '- [Contact](' . home_url( '/contact' ) . ')';
	$out[] = '- [Sitemap](' . home_url( '/wp-sitemap.xml' ) . ')';
	$text  = implode( "\n", $out ) . "\n";
	set_transient( 'pl_llms', $text, HOUR_IN_SECONDS );
	return $text;
}

/* ------------------------------------------------------------------ page cache: clear it whenever content changes */

function pl_cache_purge() {
	static $queued = false;
	if ( $queued ) {
		return;
	}
	$queued = true;
	add_action(
		'shutdown',
		function () {
			delete_transient( 'pl_llms' );
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				wp_cache_clear_cache();                    // WP Super Cache
			}
			if ( function_exists( 'w3tc_flush_all' ) ) {
				w3tc_flush_all();                          // W3 Total Cache
			}
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();                     // WP Rocket
			}
			do_action( 'litespeed_purge_all' );            // LiteSpeed Cache
			do_action( 'prolifics_cache_purged' );
		}
	);
}
// After a HubSpot sync, clear the cache only when the sync changed something (most runs change nothing).
add_action(
	'prolifics_synced',
	function ( $report ) {
		$n = 0;
		foreach ( array( 'added', 'updated', 'removed', 'pushed', 'unpublished', 'created' ) as $k ) {
			$n += isset( $report[ $k ] ) ? (int) $report[ $k ] : 0;
		}
		if ( $n > 0 ) {
			pl_cache_purge();
		}
	}
);
// Saves made by an unchanged sync or by autosave are not content changes.
function pl_cache_purge_on_save( $post_id = 0 ) {
	if ( $post_id && ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'auto-draft' === get_post_status( $post_id ) ) ) {
		return;
	}
	pl_cache_purge();
}
add_action( 'save_post', 'pl_cache_purge_on_save', 99, 1 );
foreach ( array( 'trashed_post', 'untrashed_post', 'deleted_post', 'update_option_pl_settings', 'update_option_pl_chrome_header', 'update_option_pl_chrome_footer', 'after_switch_theme', 'upgrader_process_complete' ) as $pl_hook ) {
	add_action( $pl_hook, 'pl_cache_purge', 99, 0 );
}

/**
 * Release deploys: the GitHub workflow writes the commit id to `.deploy` in the theme folder. When that id
 * changes, the page cache is cleared once so visitors get pages built by the new code.
 */
function pl_deploy_check() {
	$file = PROLIFICS_DIR . '/.deploy';
	if ( ! is_readable( $file ) ) {
		return;
	}
	$id = substr( preg_replace( '/[^A-Za-z0-9._-]/', '', (string) file_get_contents( $file ) ), 0, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( '' === $id || get_option( 'pl_deploy_id', '' ) === $id ) {
		return;
	}
	update_option( 'pl_deploy_id', $id, false );
	pl_cache_purge();
}
add_action( 'init', 'pl_deploy_check', 30 );
