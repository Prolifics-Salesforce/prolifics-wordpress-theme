<?php
/**
 * HubSpot connection.
 *
 * READ  Blog posts and HubDB rows published in HubSpot are copied into WordPress on a schedule ("sync"), so the
 *       Resources library and the Events page show WordPress and HubSpot content together. HubSpot stays the
 *       place to edit that content: a copy changed in WordPress is overwritten by the next sync.
 * WRITE Lead forms are sent to HubSpot by inc/lead.php.
 *
 * The private app token is only ever used on the server.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pl_hs_base( $forms = false ) {
	// Both can be pointed at a test server from wp-config.php.
	if ( $forms ) {
		return defined( 'PROLIFICS_HUBSPOT_FORMS_API' ) ? rtrim( PROLIFICS_HUBSPOT_FORMS_API, '/' ) : 'https://api.hsforms.com';
	}
	return defined( 'PROLIFICS_HUBSPOT_API' ) ? rtrim( PROLIFICS_HUBSPOT_API, '/' ) : 'https://api.hubapi.com';
}

/** GET a HubSpot API path. Returns the decoded answer, or a WP_Error that never contains the token. */
function pl_hs_get( $path ) {
	$token = pl_opt( 'hs_token' );
	if ( ! $token ) {
		return new WP_Error( 'pl_no_token', 'No HubSpot access token is saved yet.' );
	}
	$r = wp_remote_get( pl_hs_base() . $path, array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ) ) );
	if ( is_wp_error( $r ) ) {
		return new WP_Error( 'pl_unreachable', 'HubSpot could not be reached (' . $r->get_error_message() . ').' );
	}
	$code = (int) wp_remote_retrieve_response_code( $r );
	$name = strtok( $path, '?' );
	if ( 401 === $code ) {
		return new WP_Error( 'pl_401', 'HubSpot did not accept the access token (status 401).' );
	}
	if ( 403 === $code ) {
		return new WP_Error( 'pl_403', 'The token is missing a permission (scope) needed for ' . $name . ' (status 403).' );
	}
	if ( 404 === $code ) {
		return new WP_Error( 'pl_404', 'HubSpot has nothing at ' . $name . ' (status 404). Check the blog ID or table name.' );
	}
	if ( $code < 200 || $code >= 300 ) {
		return new WP_Error( 'pl_http', 'HubSpot answered with status ' . $code . ' for ' . $name . '.' );
	}
	$j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
	return is_array( $j ) ? $j : new WP_Error( 'pl_json', 'HubSpot sent an answer that could not be read for ' . $name . '.' );
}

/** Every page of a HubSpot list: follows the "after" cursor until there is none. */
function pl_hs_pages( $path, $max ) {
	$out   = array();
	$after = '';
	for ( $i = 0; $i < $max; $i++ ) {
		$j = pl_hs_get( $path . ( $after ? '&after=' . rawurlencode( $after ) : '' ) );
		if ( is_wp_error( $j ) ) {
			return $j;
		}
		foreach ( (array) ( isset( $j['results'] ) ? $j['results'] : array() ) as $x ) {
			$out[] = $x;
		}
		$after = isset( $j['paging']['next']['after'] ) ? (string) $j['paging']['next']['after'] : '';
		if ( ! $after ) {
			break;
		}
	}
	return $out;
}

function pl_hs_text( $v ) {
	return is_scalar( $v ) ? trim( (string) $v ) : '';
}

/** A HubDB select value arrives as an object: its name (or label), lower case with underscores. */
function pl_hs_opt( $x ) {
	$v = is_array( $x ) ? ( isset( $x['name'] ) ? $x['name'] : ( isset( $x['label'] ) ? $x['label'] : '' ) ) : $x;
	return preg_replace( '/[\s-]+/', '_', strtolower( pl_hs_text( $v ) ) );
}

function pl_hs_label( $x ) {
	return pl_hs_text( is_array( $x ) ? ( isset( $x['label'] ) ? $x['label'] : ( isset( $x['name'] ) ? $x['name'] : '' ) ) : $x );
}

function pl_hs_stamp( $v ) {
	if ( is_int( $v ) || is_float( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) {
		return (int) $v;
	}
	$t = is_string( $v ) && '' !== $v ? strtotime( $v ) : false;
	return false === $t ? null : $t * 1000;
}

function pl_hs_https( $u ) {
	$u = pl_hs_text( $u );
	return preg_match( '~^https://~i', $u ) ? $u : '';
}

/**
 * Body HTML written in HubSpot, reduced to simple formatting, links, images and tables: no script, style, frame
 * or event handler can reach the page.
 */
function pl_hs_clean_body( $html ) {
	$s = trim( (string) $html );
	if ( '' === $s ) {
		return '';
	}
	if ( ! preg_match( '/<[a-z][\s\S]*>/i', $s ) ) {
		$out = '';
		foreach ( preg_split( '/\n\s*\n/', $s ) as $p ) {
			$out .= '<p>' . nl2br( esc_html( trim( $p ) ), false ) . '</p>';
		}
		return $out;
	}
	$s = preg_replace( '/<!--[\s\S]*?-->/', '', $s );
	$s = preg_replace( '~<(script|style|iframe|object|embed|template|svg|math|form|noscript)\b[\s\S]*?</\1\s*>~i', '', $s );
	$s = preg_replace( array( '~<h1\b[^>]*>~i', '~</h1>~i', '~<h[56]\b[^>]*>~i', '~</h[56]>~i' ), array( '<h2>', '</h2>', '<h4>', '</h4>' ), $s );
	$allowed = array(
		'p' => array(), 'br' => array(), 'strong' => array(), 'b' => array(), 'em' => array(), 'i' => array(), 'u' => array(),
		'ul' => array(), 'ol' => array(), 'li' => array(), 'h2' => array(), 'h3' => array(), 'h4' => array(), 'blockquote' => array(),
		'a' => array( 'href' => true ), 'img' => array( 'src' => true, 'alt' => true ), 'figure' => array(), 'figcaption' => array(),
		'table' => array(), 'thead' => array(), 'tbody' => array(), 'tr' => array(), 'th' => array(), 'td' => array(),
	);
	$s = preg_replace( '~(<a\b[^>]*\shref\s*=\s*["\']?)\s*(?!https?:|mailto:|/)[^"\'\s>]*~i', '$1', $s );   // javascript:, data: and the like
	$s = wp_kses( $s, $allowed, array( 'http', 'https', 'mailto' ) );
	$s = preg_replace_callback(
		'~<a href="([^"]*)">~i',
		function ( $m ) {
			$url = pl_hs_on_site( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $url || ! preg_match( '~^(https?://|mailto:|/(?!/))~i', $url ) ) {
				return '<a>';   // no usable address: the words stay, the link goes
			}
			$own = 0 === strpos( $url, '/' ) || 0 === strpos( $url, home_url() );
			return '<a href="' . esc_url( $url ) . '"' . ( $own ? '' : ' rel="noopener"' ) . '>';
		},
		$s
	);
	$s = preg_replace( '~<a>([\s\S]*?)</a>~', '$1', $s );   // a link that was removed keeps its text
	$s = preg_replace( '~<img (?![^>]*src="https://)[^>]*>~i', '', $s );
	$s = preg_replace( '~<img [^>]*src="https?://(?:[^/"]*\.)?prolifics\.ai[/"][^>]*>~i', '', $s );
	$s = preg_replace( '~<img ~i', '<img loading="lazy" ', $s );
	return trim( preg_replace( array( '~<p>\s*</p>~', "/\n{3,}/" ), array( '', "\n\n" ), $s ) );
}

/**
 * Links in HubSpot text that point at the old corporate site (prolifics.ai) stay on this site: a library article
 * opens here when it is in the library, a known page goes to its page here, anything else loses the link but keeps
 * its text. Other addresses are returned unchanged.
 */
function pl_hs_on_site( $url ) {
	if ( ! preg_match( '~^https?://(?:www\.)?prolifics\.ai(?:/([^?#]*))?(?:[?#].*)?$~i', $url, $m ) ) {
		return $url;
	}
	$pages = array(
		'' => '/', 'contact' => '/contact', 'about-us' => '/about', 'leadership' => '/about/leadership', 'locations' => '/about/locations', 'careers' => '/about/careers',
		'partnerships' => '/partnerships', 'resource-center' => '/resources', 'events' => '/events', 'ai-services' => '/services/ai-services', 'data-ai' => '/services/data-ai',
		'data-ai-governance' => '/services/data-governance', 'ai-maturity-readiness' => '/services/ai-maturity', 'data-engineering' => '/services/data-engineering',
		'testing-for-ai' => '/services/testing-for-ai', 'mlops' => '/services/mlops', 'data-assessment' => '/services/data-assessment',
		'ai-powered-expertise/generative-ai' => '/services/generative-ai', 'ai-as-a-service-aiaas' => '/services/aiaas', 'salesforce' => '/services/salesforce',
		'sap' => '/services/sap', 'privacy-policy' => '/privacy-policy', 'cookie-policy' => '/cookie-policy', 'legal-notice' => '/legal-notice',
	);
	$path = strtolower( rtrim( isset( $m[1] ) ? $m[1] : '', '/' ) );
	if ( preg_match( '~^resource-center/[a-z0-9-]+/([a-z0-9_-]+)$~', $path, $lib ) ) {
		return isset( $GLOBALS['pl_hs_known_slugs'][ $lib[1] ] ) ? '/resources/article/' . $lib[1] : '';
	}
	if ( isset( $pages[ $path ] ) ) {
		return $pages[ $path ];
	}
	return 0 === strpos( $path, 'partnerships/' ) ? '/partnerships' : '';
}

/**
 * Remembers how a table writes its dropdown columns (the exact option objects), so values written back use the
 * same options. $GLOBALS['pl_hs_learn'][ $table ][ $column ][ normalized name ] = the value as HubSpot sent it.
 */
function pl_hs_learn_options( $table, $values, $columns ) {
	foreach ( $columns as $col ) {
		if ( isset( $values[ $col ] ) && '' !== pl_hs_opt( $values[ $col ] ) ) {
			$GLOBALS['pl_hs_learn'][ $table ][ $col ][ pl_hs_opt( $values[ $col ] ) ] = $values[ $col ];
		}
	}
}

/* ------------------------------------------------------------------ what HubSpot has */

/** Published blog posts carrying one of the four type tags. */
function pl_hs_fetch_posts() {
	$blog = trim( (string) pl_opt( 'hs_blog_id' ) );
	if ( '' === $blog ) {
		return new WP_Error( 'pl_skip', 'No blog ID is set, so HubSpot blog posts are not read.' );
	}
	$tags = pl_hs_pages( '/cms/v3/blogs/tags?limit=100', 10 );
	if ( is_wp_error( $tags ) ) {
		return $tags;
	}
	$by_tag = array();
	foreach ( $tags as $t ) {
		foreach ( pl_resource_types() as $type ) {
			if ( 'post' === $type['kind'] && strtolower( pl_hs_text( isset( $t['name'] ) ? $t['name'] : '' ) ) === $type['tag'] ) {
				$by_tag[ (string) $t['id'] ] = $type['slug'];
			}
		}
	}
	$list = pl_hs_pages( '/cms/v3/blogs/posts?contentGroupId=' . rawurlencode( $blog ) . '&state=PUBLISHED&sort=-publishDate&limit=100', 50 );
	if ( is_wp_error( $list ) ) {
		return $list;
	}
	$out   = array();
	$now   = time() * 1000;
	$learn = array( 'tags' => array_flip( $by_tag ), 'author' => '', 'prefix' => array() );
	foreach ( $list as $p ) {
		$type = '';
		foreach ( (array) ( isset( $p['tagIds'] ) ? $p['tagIds'] : array() ) as $id ) {
			if ( isset( $by_tag[ (string) $id ] ) ) {
				$type = $by_tag[ (string) $id ];
				break;
			}
		}
		$when  = pl_hs_stamp( isset( $p['publishDate'] ) ? $p['publishDate'] : null );
		$parts = explode( '/', rtrim( strtolower( pl_hs_text( isset( $p['slug'] ) ? $p['slug'] : '' ) ), '/' ) );   // HubSpot gives "resources/<folders>/<slug>"
		$slug  = end( $parts );
		$title = pl_hs_text( isset( $p['name'] ) ? $p['name'] : '' );
		// What a new post needs to look like in this blog: its author and the folder part of its address.
		$dir = implode( '/', array_slice( $parts, 0, -1 ) );
		if ( ! $learn['author'] && ! empty( $p['blogAuthorId'] ) ) {
			$learn['author'] = (string) $p['blogAuthorId'];
		}
		if ( ! isset( $learn['prefix']['*'] ) ) {
			$learn['prefix']['*'] = $dir;
		}
		if ( $type && ! isset( $learn['prefix'][ $type ] ) ) {
			$learn['prefix'][ $type ] = $dir;
		}
		if ( ! $type || '' === $title || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,199}$/', $slug ) || ( isset( $p['state'] ) && 'PUBLISHED' !== $p['state'] ) || ( null !== $when && $when > $now ) ) {
			continue;   // drafts, scheduled posts and posts without a type tag stay out
		}
		$body = isset( $p['postBody'] ) && is_string( $p['postBody'] ) ? $p['postBody'] : null;
		if ( null === $body ) {
			$one  = pl_hs_get( '/cms/v3/blogs/posts/' . rawurlencode( (string) $p['id'] ) );
			$body = is_wp_error( $one ) ? '' : pl_hs_text( isset( $one['postBody'] ) ? $one['postBody'] : '' );
		}
		$out[] = array(
			'hs_id'     => 'post:' . $p['id'],
			'post_type' => 'post',
			'slug'      => $slug,
			'title'     => $title,
			'type'      => $type,
			'summary'   => pl_hs_text( isset( $p['metaDescription'] ) ? $p['metaDescription'] : '' ),
			'at'        => $when,
			'body'      => $body,
			'image'     => pl_hs_https( isset( $p['featuredImage'] ) ? $p['featuredImage'] : '' ),
			'image_alt' => pl_hs_text( isset( $p['featuredImageAltText'] ) ? $p['featuredImageAltText'] : '' ),
			'meta'      => array(),
			'x'         => array(
				'updated'   => pl_hs_stamp( isset( $p['updatedAt'] ) ? $p['updatedAt'] : ( isset( $p['updated'] ) ? $p['updated'] : null ) ),
				'tags'      => array_values( array_map( 'strval', (array) ( isset( $p['tagIds'] ) ? $p['tagIds'] : array() ) ) ),
				'slug_full' => rtrim( pl_hs_text( isset( $p['slug'] ) ? $p['slug'] : '' ), '/' ),
			),
		);
	}
	$GLOBALS['pl_hs_learn']['posts'] = $learn;
	// Bodies are cleaned once every slug is known, so links between library articles resolve.
	$GLOBALS['pl_hs_known_slugs'] = array_fill_keys( wp_list_pluck( $out, 'slug' ), 1 );
	foreach ( $out as $i => $rec ) {
		$out[ $i ]['body'] = pl_hs_clean_body( $rec['body'] );
	}
	return $out;
}

/** Published rows of the resource table: one pagers (a file) and videos (a YouTube address). */
function pl_hs_fetch_items() {
	$table = trim( (string) pl_opt( 'hs_items_table' ) );
	if ( '' === $table ) {
		return new WP_Error( 'pl_skip', 'No resource table is set, so one pagers and videos are not read from HubSpot.' );
	}
	$list = pl_hs_pages( '/cms/v3/hubdb/tables/' . rawurlencode( $table ) . '/rows?limit=200', 25 );
	if ( is_wp_error( $list ) ) {
		return $list;
	}
	$out = array();
	foreach ( $list as $row ) {
		$v    = isset( $row['values'] ) && is_array( $row['values'] ) ? $row['values'] : array();
		$g    = function ( $k ) use ( $v ) {
			return isset( $v[ $k ] ) ? $v[ $k ] : null;
		};
		pl_hs_learn_options( 'items', $v, array( 'type', 'status' ) );
		$opt  = pl_hs_opt( $g( 'type' ) );
		$type = 'video' === $opt ? 'video' : ( 'one_pager' === $opt ? 'one-pager' : '' );
		$slug = strtolower( pl_hs_text( $g( 'slug' ) ) );
		if ( ! $type || '' === pl_hs_text( $g( 'name' ) ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,199}$/', $slug ) || 'published' !== pl_hs_opt( $g( 'status' ) ) ) {
			continue;
		}
		$img   = is_array( $g( 'image' ) ) ? $g( 'image' ) : array();
		$out[] = array(
			'hs_id'     => 'row:' . $row['id'],
			'post_type' => 'pl_item',
			'slug'      => $slug,
			'title'     => pl_hs_text( $g( 'name' ) ),
			'type'      => $type,
			'summary'   => pl_hs_text( $g( 'summary' ) ),
			'at'        => pl_hs_stamp( $g( 'publish_date' ) ),
			'body'      => pl_hs_clean_body( pl_hs_text( $g( 'body' ) ) ),
			'image'     => pl_hs_https( isset( $img['url'] ) ? $img['url'] : '' ),
			'image_alt' => pl_hs_text( isset( $img['altText'] ) ? $img['altText'] : '' ),
			'meta'      => array(
				'_pl_item_type' => $type,
				'_pl_link'      => pl_hs_https( $g( 'link' ) ),
				'_pl_featured'  => ( 1 === $g( 'featured' ) || true === $g( 'featured' ) ) ? '1' : '',
			),
			'x'         => array( 'updated' => pl_hs_stamp( isset( $row['updatedAt'] ) ? $row['updatedAt'] : null ) ),
		);
	}
	return $out;
}

/** Rows of the events table. A row needs a name and a slug; status Hidden keeps it off the site. */
function pl_hs_fetch_events() {
	$table = trim( (string) pl_opt( 'hs_events_table' ) );
	if ( '' === $table ) {
		return new WP_Error( 'pl_skip', 'No events table is set, so events are not read from HubSpot.' );
	}
	$list = pl_hs_pages( '/cms/v3/hubdb/tables/' . rawurlencode( $table ) . '/rows?limit=200', 10 );
	if ( is_wp_error( $list ) ) {
		return $list;
	}
	$out = array();
	foreach ( $list as $row ) {
		$v    = isset( $row['values'] ) && is_array( $row['values'] ) ? $row['values'] : array();
		$g    = function ( $k ) use ( $v ) {
			return isset( $v[ $k ] ) ? $v[ $k ] : null;
		};
		$slug = strtolower( pl_hs_text( $g( 'slug' ) ) );
		pl_hs_learn_options( 'events', $v, array( 'type', 'status' ) );
		if ( '' === pl_hs_text( $g( 'name' ) ) || ! preg_match( '/^[a-z0-9][a-z0-9-]*$/', $slug ) ) {
			continue;
		}
		$img   = is_array( $g( 'image' ) ) ? $g( 'image' ) : array();
		$start = pl_hs_stamp( $g( 'start_date' ) );
		$end   = pl_hs_stamp( $g( 'end_date' ) );
		$out[] = array(
			'hs_id'     => 'event:' . $row['id'],
			'post_type' => 'pl_event',
			'slug'      => $slug,
			'title'     => pl_hs_text( $g( 'name' ) ),
			'type'      => '',
			'summary'   => pl_hs_text( $g( 'summary' ) ),
			'at'        => null,
			'body'      => pl_hs_clean_body( pl_hs_text( $g( 'body' ) ) ),
			'image'     => pl_hs_https( isset( $img['url'] ) ? $img['url'] : '' ),
			'image_alt' => pl_hs_text( isset( $img['altText'] ) ? $img['altText'] : '' ),
			'meta'      => array(
				'_pl_ev_type'     => pl_hs_label( $g( 'type' ) ),
				'_pl_ev_location' => pl_hs_text( $g( 'location' ) ),
				'_pl_ev_status'   => pl_hs_label( $g( 'status' ) ),
				'_pl_ev_start'    => null === $start ? '' : gmdate( 'Y-m-d\TH:i', (int) ( $start / 1000 ) ),
				'_pl_ev_end'      => null === $end ? '' : gmdate( 'Y-m-d\TH:i', (int) ( $end / 1000 ) ),
				'_pl_ev_button'   => pl_hs_text( $g( 'button_text' ) ),
				'_pl_ev_form_id'  => pl_hs_text( $g( 'form_id' ) ),
				'_pl_featured'    => ( 1 === $g( 'featured' ) || true === $g( 'featured' ) ) ? '1' : '',
			),
			'x'         => array( 'updated' => pl_hs_stamp( isset( $row['updatedAt'] ) ? $row['updatedAt'] : null ) ),
		);
	}
	return $out;
}

/* ------------------------------------------------------------------ schedule */

add_filter(
	'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval
	function ( $s ) {
		$m              = max( 1, (int) pl_opt( 'sync_minutes' ) );
		$s['pl_sync']   = array( 'interval' => $m * MINUTE_IN_SECONDS, 'display' => 'Prolifics HubSpot sync' );
		return $s;
	}
);
add_action( 'pl_sync_event', 'pl_hs_sync' );

function pl_hs_schedule() {
	$on   = pl_opt( 'sync_enabled' ) && pl_opt( 'hs_token' );
	$next = wp_next_scheduled( 'pl_sync_event' );
	if ( $on && ! $next ) {
		wp_schedule_event( time() + 60, 'pl_sync', 'pl_sync_event' );
	} elseif ( ! $on && $next ) {
		wp_clear_scheduled_hook( 'pl_sync_event' );
	}
}
add_action( 'init', 'pl_hs_schedule', 20 );
add_action(
	'switch_theme',
	function () {
		wp_clear_scheduled_hook( 'pl_sync_event' );
	}
);

/* ------------------------------------------------------------------ connection test */

function pl_hs_test() {
	$out = array();
	if ( ! pl_opt( 'hs_token' ) ) {
		return array( array( false, 'Access token', 'Paste a private app access token and save first.' ) );
	}
	$r     = pl_hs_get( '/cms/v3/blogs/tags?limit=1' );
	$out[] = array( ! is_wp_error( $r ), 'Read blog posts (scope: content)', is_wp_error( $r ) ? $r->get_error_message() : 'Working.' );
	if ( pl_opt( 'hs_blog_id' ) ) {
		$r     = pl_hs_get( '/cms/v3/blogs/posts?contentGroupId=' . rawurlencode( pl_opt( 'hs_blog_id' ) ) . '&state=PUBLISHED&limit=1' );
		$n     = is_wp_error( $r ) ? 0 : ( isset( $r['total'] ) ? (int) $r['total'] : count( (array) $r['results'] ) );
		$out[] = array( ! is_wp_error( $r ), 'Blog ' . pl_opt( 'hs_blog_id' ), is_wp_error( $r ) ? $r->get_error_message() : ( $n ? $n . ' published post(s) found.' : 'Reachable, but it has no published posts yet.' ) );
	} else {
		$out[] = array( null, 'Blog', 'No blog ID entered: articles will come from WordPress only.' );
	}
	foreach ( array( 'hs_items_table' => 'One pagers and videos table', 'hs_events_table' => 'Events table' ) as $key => $label ) {
		if ( ! pl_opt( $key ) ) {
			$out[] = array( null, $label, 'No table entered: these will come from WordPress only.' );
			continue;
		}
		$r     = pl_hs_get( '/cms/v3/hubdb/tables/' . rawurlencode( pl_opt( $key ) ) . '/rows?limit=1' );
		$out[] = array( ! is_wp_error( $r ), $label . ' "' . pl_opt( $key ) . '" (scope: hubdb)', is_wp_error( $r ) ? $r->get_error_message() : 'Working.' );
	}
	$form  = pl_opt( 'hs_portal_id' ) && pl_is_guid( pl_opt( 'hs_form_id' ) );
	$out[] = array( $form ? null : false, 'Lead form', $form ? 'Portal and form IDs are filled in. Send a test enquiry from the Contact page to confirm it arrives in HubSpot (scope: forms).' : 'Enter the Hub ID and the form ID (a GUID) so enquiries can be sent to HubSpot.' );
	return $out;
}

/* ------------------------------------------------------------------ settings screen */

add_action(
	'admin_menu',
	function () {
		add_options_page( 'HubSpot connection', 'HubSpot', 'manage_options', 'prolifics-hubspot', 'pl_hs_settings_page' );
	}
);

add_action(
	'admin_post_pl_hs_save',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to change these settings.' );
		}
		check_admin_referer( 'pl_hs_save' );
		$in  = isset( $_POST['pl'] ) && is_array( $_POST['pl'] ) ? wp_unslash( $_POST['pl'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$old = wp_parse_args( (array) get_option( 'pl_settings', array() ), pl_defaults() );
		$new = $old;
		foreach ( array( 'hs_portal_id', 'hs_form_id', 'hs_blog_id', 'hs_items_table', 'hs_events_table', 'hs_subscription', 'hs_interest', 'gtm_id' ) as $k ) {
			$new[ $k ] = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
		}
		$token = isset( $in['hs_token'] ) ? trim( sanitize_text_field( $in['hs_token'] ) ) : '';
		if ( '' !== $token ) {
			$new['hs_token'] = $token;   // an empty box keeps the saved token
		}
		if ( ! empty( $in['hs_token_clear'] ) ) {
			$new['hs_token'] = '';
		}
		$new['hs_journey']   = empty( $in['hs_journey'] ) ? 0 : 1;
		$new['lead_guard']   = empty( $in['lead_guard'] ) ? 0 : 1;
		$new['avif']         = empty( $in['avif'] ) ? 0 : 1;
		$new['csp_mode']     = isset( $in['csp_mode'] ) && in_array( $in['csp_mode'], array( 'enforce', 'report', 'off' ), true ) ? $in['csp_mode'] : 'enforce';
		$new['csp_policy']   = isset( $in['csp_policy'] ) ? trim( preg_replace( '/[\r\n"<>]+/', ' ', sanitize_textarea_field( $in['csp_policy'] ) ) ) : '';
		$new['hs_tracking']  = empty( $in['hs_tracking'] ) ? 0 : 1;
		$new['hs_track_load'] = empty( $in['hs_track_load'] ) ? 0 : 1;
		$host                = isset( $in['hs_track_host'] ) ? strtolower( trim( sanitize_text_field( $in['hs_track_host'] ) ) ) : '';
		$new['hs_track_host'] = preg_match( '/^js(-[a-z0-9]+)?\.hs-scripts\.com$/', $host ) ? $host : 'js.hs-scripts.com';
		$new['sync_enabled'] = empty( $in['sync_enabled'] ) ? 0 : 1;
		$new['push_enabled'] = empty( $in['push_enabled'] ) ? 0 : 1;
		$new['sync_minutes'] = isset( $in['sync_minutes'] ) ? min( 1440, max( 1, (int) $in['sync_minutes'] ) ) : 15;
		update_option( 'pl_settings', $new, false );
		pl_opt( 'reset' );
		pl_htaccess_sync( true );
		pl_avif_sync( true );
		wp_clear_scheduled_hook( 'pl_sync_event' );   // picked up again, with the new interval, on the next page load
		$do = isset( $_POST['pl_do'] ) ? sanitize_key( $_POST['pl_do'] ) : 'save';
		if ( 'test' === $do ) {
			set_transient( 'pl_hs_test_' . get_current_user_id(), pl_hs_test(), 120 );
		}
		if ( 'sync' === $do ) {
			pl_hs_sync();
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=prolifics-hubspot&done=' . $do ) );
		exit;
	}
);

function pl_hs_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$done   = isset( $_GET['done'] ) ? sanitize_key( $_GET['done'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$test   = get_transient( 'pl_hs_test_' . get_current_user_id() );
	$report = get_option( 'pl_sync_report' );
	$const  = defined( 'PROLIFICS_HUBSPOT_TOKEN' ) && PROLIFICS_HUBSPOT_TOKEN;
	$has    = (bool) pl_opt( 'hs_token' );
	$next   = wp_next_scheduled( 'pl_sync_event' );
	$f      = function ( $key, $label, $help = '', $placeholder = '' ) {
		printf(
			'<tr><th scope="row"><label for="pl_%1$s">%2$s</label></th><td><input class="regular-text" type="text" id="pl_%1$s" name="pl[%1$s]" value="%3$s" placeholder="%5$s">%4$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( pl_opt( $key ) ),
			$help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : '',
			esc_attr( $placeholder )
		);
	};
	?>
	<div class="wrap">
	<h1>HubSpot connection</h1>
	<p style="max-width:860px">Content can be published in two places and both appear on the site. Anything written here in WordPress (Articles, One Pagers &amp; Videos, Events) is live as soon as it is published. Anything published in HubSpot is copied over automatically once this connection is set up. Enquiry forms on the site are sent to HubSpot.</p>
	<?php if ( 'save' === $done ) : ?>
		<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
	<?php endif; ?>
	<?php if ( 'test' === $done && is_array( $test ) ) : ?>
		<div class="notice notice-info"><p><strong>Connection test</strong></p><ul style="margin-left:1.2em;list-style:disc">
		<?php foreach ( $test as $row ) : ?>
			<li><?php echo true === $row[0] ? '&#9989;' : ( false === $row[0] ? '&#10060;' : '&#9898;' ); ?> <strong><?php echo esc_html( $row[1] ); ?>:</strong> <?php echo esc_html( $row[2] ); ?></li>
		<?php endforeach; ?>
		</ul></div>
	<?php endif; ?>
	<?php if ( 'sync' === $done && is_array( $report ) ) : ?>
		<div class="notice <?php echo empty( $report['errors'] ) ? 'notice-success' : 'notice-warning'; ?>"><p><strong>Sync finished.</strong> See the result below.</p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="pl_hs_save">
	<?php wp_nonce_field( 'pl_hs_save' ); ?>

	<h2>1. Connect</h2>
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="pl_hs_token">Private app access token</label></th><td>
		<?php if ( $const ) : ?>
			<p><em>Set in wp-config.php (PROLIFICS_HUBSPOT_TOKEN).</em></p>
		<?php else : ?>
			<input class="regular-text" type="password" id="pl_hs_token" name="pl[hs_token]" value="" autocomplete="new-password" placeholder="<?php echo $has ? 'Saved. Leave empty to keep it.' : 'pat-...'; ?>">
			<?php if ( $has ) : ?>
				<label style="margin-left:12px"><input type="checkbox" name="pl[hs_token_clear]" value="1"> Remove the saved token</label>
			<?php endif; ?>
		<?php endif; ?>
		<p class="description">In HubSpot: Settings &rarr; Integrations &rarr; Private Apps (or Service Keys). Give it the scopes <code>content</code>, <code>hubdb</code> and <code>forms</code>. The token is used only on this server and is never shown to visitors.</p>
	</td></tr>
	<?php $f( 'hs_portal_id', 'Hub ID (portal ID)', 'The number shown in your HubSpot account menu.', '12345678' ); ?>
	</table>

	<h2>2. Read content from HubSpot</h2>
	<table class="form-table" role="presentation">
	<?php
	$f( 'hs_blog_id', 'Blog ID', 'Published posts of this HubSpot blog appear as articles. Each post needs one of these tags, which decides its type: <strong>Blog</strong>, <strong>News</strong>, <strong>Case Study</strong>, <strong>Planning Guide</strong>. Leave empty to publish articles from WordPress only.', '228825805709' );
	$f( 'hs_items_table', 'One pagers and videos table (HubDB)', 'Columns: name, slug, type (One Pager or Video), status (published), link, summary, body, image, publish_date, featured.' );
	$f( 'hs_events_table', 'Events table (HubDB)', 'Columns: name, slug, type, status, location, start_date, end_date, summary, body, image, featured, button_text, form_id.' );
	?>
	<tr><th scope="row">Automatic sync</th><td>
		<label><input type="checkbox" name="pl[sync_enabled]" value="1" <?php checked( pl_opt( 'sync_enabled' ) ); ?>> Copy new and changed HubSpot content to the site automatically</label>
		<p style="margin-top:8px">every <input type="number" min="1" max="1440" step="1" name="pl[sync_minutes]" value="<?php echo esc_attr( pl_opt( 'sync_minutes' ) ); ?>" style="width:80px"> minutes
		<?php if ( $next ) : ?>
			<span class="description">&nbsp;Next run: <?php echo esc_html( human_time_diff( time(), $next ) ); ?> from now.</span>
		<?php endif; ?></p>
		<p class="description">Content unpublished in HubSpot leaves the site at the next sync.</p>
	</td></tr>
	<tr><th scope="row">Two-way sync</th><td>
		<label><input type="checkbox" name="pl[push_enabled]" value="1" <?php checked( pl_opt( 'push_enabled' ) ); ?>> Also save WordPress content to HubSpot</label>
		<p class="description">With this on, HubSpot and WordPress hold the same content. Articles, one pagers, videos and events <strong>created</strong> in WordPress are created in HubSpot; <strong>edits</strong> made in WordPress are saved to HubSpot; items moved to the Trash here are unpublished in HubSpot. If the same item is changed in both places before a sync, the newest change is kept. The key needs permission to write: scopes <code>content</code> and <code>hubdb</code> (for service keys also <code>hubdb.rows.write</code> and <code>hubdb.tables.write</code>). Publishing a HubDB change also publishes any other unpublished edits waiting in that table.</p>
		<p class="description">With this off, HubSpot content is read only here: a copy changed in WordPress is put back to match HubSpot at the next sync.</p>
	</td></tr>
	</table>

	<h2>3. Send enquiries to HubSpot</h2>
	<table class="form-table" role="presentation">
	<?php
	$f( 'hs_form_id', 'Form ID for &ldquo;Talk to Our Experts&rdquo;', 'The GUID of the HubSpot form that receives enquiries. Turn reCAPTCHA off on that form: HubSpot rejects server submissions otherwise. Event registrations use the form ID saved on each event.', 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx' );
	$f( 'hs_interest', '&ldquo;Area of interest&rdquo; property', 'Optional. Internal name of the contact property that should receive the chosen area, for example <code>area_of_interest</code>. When empty, the area is written as the first line of the message.' );
	$f( 'hs_subscription', 'Marketing subscription type ID', 'Optional. When set and a visitor ticks the marketing box, the opt in is recorded against this subscription type.' );
	?>
	<tr><th scope="row">Pages viewed before the form</th><td>
		<label><input type="checkbox" name="pl[hs_journey]" value="1" <?php checked( pl_opt( 'hs_journey' ) ); ?>> Send the visitor&rsquo;s page journey with each enquiry (only for visitors who accepted analytics cookies)</label>
		<p class="description">Needs these contact properties in HubSpot: pre_submission_journey, pages_viewed_before_form, first_page_seen, last_resource_viewed, first_referrer, first_utm_source, first_utm_medium, first_utm_campaign. If HubSpot refuses them, the enquiry is still sent without them.</p>
	</td></tr>
	</table>

	<h2>Analytics</h2>
	<table class="form-table" role="presentation">
	<?php $f( 'gtm_id', 'Google Tag Manager container', 'Loaded only after a visitor accepts analytics cookies.', 'GTM-XXXXXXX' ); ?>
	<tr><th scope="row">HubSpot tracking</th><td>
		<label><input type="checkbox" name="pl[hs_tracking]" value="1" <?php checked( pl_opt( 'hs_tracking' ) ); ?>> HubSpot tracking runs on this site (for visitors who accepted analytics cookies)</label>
		<p class="description">Tick this when the HubSpot tracking script runs here, either from your Tag Manager container or from the box below. The cookie banner then names HubSpot, HubSpot&rsquo;s cookies are deleted when a visitor withdraws consent, and every visitor is asked for their choice again once. List HubSpot&rsquo;s cookies (hubspotutk, __hstc, __hssc, __hssrc) in your cookie policy.</p>
		<p><label><input type="checkbox" name="pl[hs_track_load]" value="1" <?php checked( pl_opt( 'hs_track_load' ) ); ?>> Load the script from this theme</label></p>
		<p class="description">Leave unticked when your Tag Manager container already has a HubSpot tag, or the script would load twice. Uses the Hub ID above. In HubSpot, keep &ldquo;Non-HubSpot forms&rdquo; collection off so enquiries are not recorded twice.</p>
	</td></tr>
	<?php $f( 'hs_track_host', 'HubSpot script host', 'Leave as js.hs-scripts.com unless your HubSpot tracking code shows another host (EU accounts: js-eu1.hs-scripts.com).', 'js.hs-scripts.com' ); ?>
	</table>

	<h2>Security</h2>
	<table class="form-table" role="presentation">
	<tr><th scope="row">Enquiry form guard</th><td>
		<label><input type="checkbox" name="pl[lead_guard]" value="1" <?php checked( pl_opt( 'lead_guard' ) ); ?>> Refuse form submissions that do not carry a valid one-time token</label>
		<p class="description">Stops scripted spam without a CAPTCHA box or a third-party service: the visitor&rsquo;s browser fetches a token and does a short calculation before sending. Also in place: a hidden trap field, 5 enquiries per address in 10 minutes, and length limits on every field.</p>
	</td></tr>
	<tr><th scope="row">Smaller pictures (AVIF)</th><td>
		<label><input type="checkbox" name="pl[avif]" value="1" <?php checked( pl_opt( 'avif' ) ); ?>> Send the AVIF copy of a theme picture to browsers that accept it</label>
		<p class="description">About a quarter smaller than WebP. Untick this if theme pictures stop loading after an update: it removes the server rule at once.</p>
	</td></tr>
	<tr><th scope="row"><label for="pl-csp-mode">Content-Security-Policy</label></th><td>
		<select id="pl-csp-mode" name="pl[csp_mode]">
			<option value="enforce" <?php selected( pl_opt( 'csp_mode' ), 'enforce' ); ?>>On</option>
			<option value="report" <?php selected( pl_opt( 'csp_mode' ), 'report' ); ?>>Report only (nothing is blocked)</option>
			<option value="off" <?php selected( pl_opt( 'csp_mode' ), 'off' ); ?>>Off</option>
		</select>
		<p class="description">Tells browsers which hosts public pages may load scripts from: this site, Google Tag Manager, Analytics and Ads, HubSpot and LinkedIn. If you add a tag from another company in Tag Manager, add its host below or it will be blocked.</p>
		<p><textarea name="pl[csp_policy]" rows="3" class="large-text code" placeholder="<?php echo esc_attr( 'Leave empty for the standard policy' ); ?>"><?php echo esc_textarea( (string) pl_opt( 'csp_policy' ) ); ?></textarea></p>
		<p class="description">Standard policy: <code><?php $pl_keep = pl_opt( 'csp_policy' ); echo esc_html( '' === trim( (string) $pl_keep ) ? pl_csp() : '(custom policy in use)' ); ?></code></p>
		<p class="description">.htaccess block: <?php echo pl_htaccess_active() ? 'in place (headers are sent for every response, cached pages included).' : 'not in place; the theme sends the headers itself.'; ?></p>
	</td></tr>
	</table>

	<p class="submit">
		<button class="button button-primary" name="pl_do" value="save">Save settings</button>
		<button class="button" name="pl_do" value="test">Save and test the connection</button>
		<button class="button" name="pl_do" value="sync">Save and sync now</button>
	</p>
	</form>

	<h2>Last sync</h2>
	<?php if ( is_array( $report ) && empty( $report['busy'] ) ) : ?>
		<p><?php echo esc_html( human_time_diff( (int) $report['at'], time() ) ); ?> ago:
			<strong><?php echo (int) $report['added']; ?></strong> added, <strong><?php echo (int) $report['updated']; ?></strong> updated,
			<strong><?php echo (int) $report['unchanged']; ?></strong> unchanged, <strong><?php echo (int) $report['removed']; ?></strong> removed.
			<?php if ( ! empty( $report['pushed'] ) || ! empty( $report['created'] ) || ! empty( $report['unpublished'] ) ) : ?>
				Sent to HubSpot: <strong><?php echo (int) $report['created']; ?></strong> created, <strong><?php echo (int) $report['pushed']; ?></strong> updated, <strong><?php echo (int) $report['unpublished']; ?></strong> unpublished.
			<?php endif; ?>
			<?php if ( ! empty( $report['restored'] ) ) : ?>
				<strong><?php echo (int) $report['restored']; ?></strong> put back to match HubSpot after being changed here.
			<?php endif; ?>
			</p>
		<?php if ( ! empty( $report['sources'] ) ) : ?>
			<p class="description">Found in HubSpot:
			<?php
			$bits = array();
			foreach ( $report['sources'] as $label => $n ) {
				$bits[] = esc_html( $label ) . ' ' . (int) $n;
			}
			echo implode( ', ', $bits ); // phpcs:ignore WordPress.Security.EscapeOutput
			?>
			</p>
		<?php endif; ?>
		<?php foreach ( array( 'errors' => 'notice-error', 'skipped' => 'notice-warning', 'notes' => 'notice-info' ) as $key => $class ) : ?>
			<?php if ( ! empty( $report[ $key ] ) ) : ?>
				<div class="notice inline <?php echo esc_attr( $class ); ?>"><ul style="margin-left:1.2em;list-style:disc">
				<?php foreach ( $report[ $key ] as $line ) : ?>
					<li><?php echo esc_html( $line ); ?></li>
				<?php endforeach; ?>
				</ul></div>
			<?php endif; ?>
		<?php endforeach; ?>
	<?php else : ?>
		<p>No sync has run yet.</p>
	<?php endif; ?>
	</div>
	<?php
}
