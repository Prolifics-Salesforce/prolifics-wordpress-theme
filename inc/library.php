<?php
/**
 * Resources and events as the pages see them. One list is built from WordPress content, whether it was written in
 * WordPress or brought in from HubSpot by inc/hubspot.php, and served as JSON to the page scripts at the same
 * addresses the site has always used: /api/resources and /api/happenings.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pl_short( $s, $n = 190 ) {
	$t = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $s ) ) );
	if ( function_exists( 'mb_strlen' ) ? mb_strlen( $t ) <= $n : strlen( $t ) <= $n ) {
		return $t;
	}
	$cut = function_exists( 'mb_substr' ) ? mb_substr( $t, 0, $n ) : substr( $t, 0, $n );
	return preg_replace( '/\s+\S*$/u', '', $cut ) . '...';
}

function pl_youtube_id( $url ) {
	return preg_match( '~(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/|v/))([A-Za-z0-9_-]{11})~i', (string) $url, $m ) ? $m[1] : '';
}

function pl_is_youtube( $url ) {
	return (bool) preg_match( '~^https://([^/]*\.)?(youtube\.com|youtube-nocookie\.com|youtu\.be)(/|$)~i', (string) $url );
}

/** The picture of a post: the one set in WordPress, or the address HubSpot gave for content that came from there. */
function pl_post_image( $post ) {
	if ( has_post_thumbnail( $post ) ) {
		$id  = get_post_thumbnail_id( $post );
		$url = wp_get_attachment_image_url( $id, 'large' );
		if ( $url ) {
			$thumb = wp_get_attachment_image_url( $id, 'medium_large' );
			return array( 'url' => $url, 'thumb' => $thumb ? $thumb : $url, 'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		}
	}
	$url = (string) get_post_meta( $post->ID, '_pl_image_url', true );
	if ( preg_match( '~^https://~i', $url ) ) {
		return array( 'url' => $url, 'thumb' => $url, 'alt' => (string) get_post_meta( $post->ID, '_pl_image_alt', true ) );
	}
	return null;
}

function pl_post_type_of( $post ) {
	$types = pl_resource_types();
	if ( 'pl_item' === $post->post_type ) {
		$want = 'video' === get_post_meta( $post->ID, '_pl_item_type', true ) ? 'video' : 'one-pager';
	} else {
		$want  = 'blog';
		$slugs = wp_list_pluck( (array) get_the_category( $post->ID ), 'slug' );
		foreach ( $types as $t ) {
			if ( 'post' === $t['kind'] && in_array( $t['slug'], $slugs, true ) ) {
				$want = $t['slug'];
				break;
			}
		}
	}
	foreach ( $types as $t ) {
		if ( $t['slug'] === $want ) {
			return array( 'slug' => $t['slug'], 'label' => $t['label'] );
		}
	}
	return array( 'slug' => 'blog', 'label' => 'Blogs' );
}

/** One library entry from a post (an article) or a resource item. */
function pl_library_item( $post ) {
	$row     = 'pl_item' === $post->post_type;
	$summary = trim( (string) $post->post_excerpt );
	if ( '' === $summary && ! $row ) {
		$summary = wp_trim_words( wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $post->post_content ) ) ), 32, '...' );
	}
	$at    = (int) get_post_time( 'U', true, $post );
	$image = pl_post_image( $post );
	$item  = array(
		'kind'     => $row ? 'row' : 'post',
		'id'       => $post->ID,
		'slug'     => $post->post_name,
		'title'    => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
		'type'     => pl_post_type_of( $post ),
		'summary'  => $summary,
		'text'     => strtolower( substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) ) ), 0, 12000 ) ),
		'date'     => gmdate( 'Y-m-d', $at ),
		'at'       => $at,
		'featured' => '1' === (string) get_post_meta( $post->ID, '_pl_featured', true ) || ( ! $row && is_sticky( $post->ID ) ),
		'image'    => $image,
		'file'     => '',
		'video'    => '',
	);
	if ( $row ) {
		$link          = (string) get_post_meta( $post->ID, '_pl_link', true );
		$item['video'] = pl_youtube_id( $link );
		$item['file']  = $link && ! $item['video'] && ! pl_is_youtube( $link ) && preg_match( '~^https?://~i', $link ) ? $link : '';
		if ( ! $image && $item['video'] ) {
			$thumb         = 'https://i.ytimg.com/vi/' . $item['video'] . '/hqdefault.jpg';
			$item['image'] = array( 'url' => $thumb, 'thumb' => $thumb, 'alt' => '' );
		}
	}
	return $item;
}

/** Every published article and item, featured first, then newest first. */
function pl_library_items() {
	static $items = null;
	if ( null !== $items ) {
		return $items;
	}
	$cached = get_transient( 'pl_library' );
	if ( is_array( $cached ) ) {
		$items = $cached;
		return $items;
	}
	$posts = get_posts(
		array(
			'post_type'        => array( 'post', 'pl_item' ),
			'post_status'      => 'publish',
			'numberposts'      => 2000,
			'has_password'     => false,
			'suppress_filters' => true,
			'orderby'          => 'date',
			'order'            => 'DESC',
		)
	);
	$items = array();
	$seen  = array();
	foreach ( $posts as $p ) {
		if ( '' === $p->post_name || isset( $seen[ $p->post_name ] ) ) {
			continue;
		}
		$seen[ $p->post_name ] = 1;
		$items[]               = pl_library_item( $p );
	}
	usort(
		$items,
		function ( $x, $y ) {
			if ( $x['featured'] !== $y['featured'] ) {
				return $x['featured'] ? -1 : 1;
			}
			return $y['at'] <=> $x['at'];
		}
	);
	set_transient( 'pl_library', $items, 5 * MINUTE_IN_SECONDS );
	return $items;
}

function pl_library_flush() {
	delete_transient( 'pl_library' );
	delete_transient( 'pl_events' );
}
add_action( 'clean_post_cache', 'pl_library_flush' );
add_action( 'set_object_terms', 'pl_library_flush' );
add_action( 'updated_post_meta', 'pl_library_flush' );
add_action( 'added_post_meta', 'pl_library_flush' );
add_action( 'deleted_post_meta', 'pl_library_flush' );
add_action( 'update_option_sticky_posts', 'pl_library_flush' );

/** What the browser gets for one entry. "path" is where a card leads: always a page on this site. */
function pl_library_view( $x, $full = false ) {
	$o = array(
		'slug'     => $x['slug'],
		'title'    => $x['title'],
		'date'     => $x['date'],
		'type'     => $x['type'],
		'excerpt'  => pl_short( $x['summary'] ),
		'image'    => pl_img_fit( $x['image'] ),
		'featured' => $x['featured'],
		'path'     => ( 'post' === $x['kind'] ? '/resources/article/' : '/resources/item/' ) . $x['slug'],
		'video'    => $x['video'] ? $x['video'] : null,
	);
	if ( $full && 'row' === $x['kind'] ) {
		$o['summary'] = $x['summary'];
		$o['file']    = $x['file'] ? $x['file'] : null;
	}
	return $o;
}

/** Carries an endpoint's answer back to pl_boot_data(). */
class PL_Capture extends Exception {
	public $data;
	public $status;
	public function __construct( $data, $status ) {
		parent::__construct( 'captured' );
		$this->data   = $data;
		$this->status = $status;
	}
}

/**
 * The first answer a page script will ask for, worked out while the page is built, so that a cached page
 * needs no PHP at all when a visitor opens it. Keys are the exact addresses the scripts request.
 */
function pl_boot_data() {
	$want = array();
	$path = pl_request_path();
	$kind = pl_context( 'kind' );
	if ( 'resources' === $path ) {
		$want['/pl-api/resources?page=1'] = array( 'pl_api_resources', array( 'page' => '1' ) );
	} elseif ( 'events' === $path ) {
		$want['/pl-api/happenings'] = array( 'pl_api_happenings', array() );
	} elseif ( in_array( $kind, array( 'article', 'item' ), true ) ) {
		$post = get_queried_object();
		if ( $post instanceof WP_Post ) {
			$type = pl_post_type_of( $post );
			if ( ! empty( $type['slug'] ) ) {
				$want[ '/pl-api/resources?type=' . rawurlencode( $type['slug'] ) ] = array( 'pl_api_resources', array( 'type' => $type['slug'] ) );
			}
		}
	}
	$boot = array();
	foreach ( $want as $key => $call ) {
		$get                   = $_GET; // phpcs:ignore WordPress.Security.NonceVerification
		$_GET                  = $call[1];
		$GLOBALS['pl_capture'] = true;
		try {
			call_user_func( $call[0] );
		} catch ( PL_Capture $e ) {
			if ( 200 === $e->status ) {
				$boot[ $key ] = $e->data;
			}
		}
		$GLOBALS['pl_capture'] = false;
		$_GET                  = $get;
	}
	return $boot;
}

function pl_send_json( $code, $data, $cache_seconds = 0 ) {
	if ( ! empty( $GLOBALS['pl_capture'] ) ) {   // pl_boot_data(): hand the answer back instead of sending it
		$args = func_get_args();
		throw new PL_Capture( $args[1], (int) $args[0] );
	}
	status_header( $code );
	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	if ( $cache_seconds ) {
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		header( 'Cache-Control: public, max-age=' . (int) $cache_seconds );
	} else {
		header( 'Cache-Control: no-store' );
	}
	echo wp_json_encode( $data );
	exit;
}

/**
 * GET /api/resources                          { items, total, pages, page, type, types }   12 per page
 * GET /api/resources?type=blog&q=ai&page=2    filter by type, search titles and summaries, page through
 * GET /api/resources?slug=<slug>              { item }   one entry with its body, or 404
 */
function pl_api_resources() {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		header( 'Allow: GET' );
		pl_send_json( 405, array( 'error' => 'Method not allowed' ) );
	}
	// phpcs:disable WordPress.Security.NonceVerification -- public, read-only
	$all   = pl_library_items();
	$alias = array( 'case-studies' => 'case-study', 'one-pagers' => 'one-pager', 'blogs' => 'blog', 'videos' => 'video', 'planning-guides' => 'planning-guide' );
	if ( isset( $_GET['slug'] ) ) {
		$slug = sanitize_title( wp_unslash( $_GET['slug'] ) );
		foreach ( $all as $x ) {
			if ( $x['slug'] === $slug ) {
				$item         = pl_library_view( $x, true );
				$item['body'] = pl_post_body( get_post( $x['id'] ) );
				pl_send_json( 200, array( 'item' => $item ), 30 );
			}
		}
		pl_send_json( 404, array( 'error' => 'Not found' ) );
	}
	$want   = isset( $_GET['type'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['type'] ) ) ) : '';
	$type   = isset( $alias[ $want ] ) ? $alias[ $want ] : $want;
	$search = isset( $_GET['q'] ) ? strtolower( substr( trim( sanitize_text_field( wp_unslash( $_GET['q'] ) ) ), 0, 80 ) ) : '';
	$page   = isset( $_GET['page'] ) ? min( max( (int) $_GET['page'], 1 ), 500 ) : 1;
	// phpcs:enable
	$list = $all;
	if ( $type ) {
		$list = array_values( array_filter( $list, function ( $x ) use ( $type ) { return $x['type']['slug'] === $type; } ) );
	}
	if ( '' !== $search ) {
		$words = preg_split( '/\s+/', $search );
		$list  = array_values(
			array_filter(
				$list,
				function ( $x ) use ( $words ) {
					$hay = strtolower( $x['title'] . ' ' . $x['summary'] . ' ' . $x['type']['label'] ) . ' ' . ( isset( $x['text'] ) ? $x['text'] : '' );
					foreach ( $words as $w ) {
						if ( '' !== $w && false === strpos( $hay, $w ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}
	$types = array();
	foreach ( pl_resource_types() as $t ) {
		foreach ( $all as $x ) {
			if ( $x['type']['slug'] === $t['slug'] ) {
				$types[] = array( 'slug' => $t['slug'], 'label' => $t['label'] );
				break;
			}
		}
	}
	$per = 12;
	pl_send_json(
		200,
		array(
			'items' => array_map( 'pl_library_view', array_slice( $list, ( $page - 1 ) * $per, $per ) ),
			'total' => count( $list ),
			'pages' => max( 1, (int) ceil( count( $list ) / $per ) ),
			'page'  => $page,
			'type'  => $type,
			'types' => $types,
		),
		30
	);
}

/* ------------------------------------------------------------------ events */

/** "2026-12-10" or "2026-12-10T14:30" (kept as UTC) to milliseconds, or null. */
function pl_date_ms( $v ) {
	$v = trim( (string) $v );
	if ( '' === $v ) {
		return null;
	}
	if ( ctype_digit( $v ) && strlen( $v ) >= 12 ) {
		return (int) $v;
	}
	$t = strtotime( $v . ( preg_match( '/(Z|[+-]\d\d:?\d\d)$/', $v ) ? '' : ' UTC' ) );
	return false === $t ? null : $t * 1000;
}

function pl_is_guid( $s ) {
	return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $s );
}

function pl_event_item( $post ) {
	$m = function ( $k ) use ( $post ) {
		return trim( (string) get_post_meta( $post->ID, $k, true ) );
	};
	$image = pl_post_image( $post );
	if ( $image ) {
		unset( $image['thumb'] );
	}
	return array(
		'id'         => $post->ID,
		'slug'       => $post->post_name,
		'name'       => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
		'type'       => $m( '_pl_ev_type' ),
		'location'   => $m( '_pl_ev_location' ),
		'summary'    => trim( (string) $post->post_excerpt ),
		'status'     => $m( '_pl_ev_status' ),
		'startDate'  => pl_date_ms( $m( '_pl_ev_start' ) ),
		'endDate'    => pl_date_ms( $m( '_pl_ev_end' ) ),
		'featured'   => '1' === $m( '_pl_featured' ),
		'image'      => $image,
		'formId'     => $m( '_pl_ev_form_id' ),
		'buttonText' => $m( '_pl_ev_button' ),
	);
}

/** Visible events: featured first; then live, upcoming and the rest by start date, soonest first; past ones last, newest first. */
function pl_events() {
	static $items = null;
	if ( null !== $items ) {
		return $items;
	}
	$cached = get_transient( 'pl_events' );
	if ( is_array( $cached ) ) {
		$items = $cached;
		return $items;
	}
	$items = array();
	foreach ( get_posts( array( 'post_type' => 'pl_event', 'post_status' => 'publish', 'numberposts' => 1000, 'suppress_filters' => true ) ) as $p ) {
		$x = pl_event_item( $p );
		if ( '' !== $x['slug'] && 'hidden' !== strtolower( $x['status'] ) ) {
			$items[] = $x;
		}
	}
	usort(
		$items,
		function ( $a, $b ) {
			if ( $a['featured'] !== $b['featured'] ) {
				return $a['featured'] ? -1 : 1;
			}
			$pa = 'past' === strtolower( $a['status'] );
			$pb = 'past' === strtolower( $b['status'] );
			if ( $pa !== $pb ) {
				return $pa ? 1 : -1;
			}
			$da = null === $a['startDate'] ? PHP_INT_MAX : $a['startDate'];
			$db = null === $b['startDate'] ? PHP_INT_MAX : $b['startDate'];
			return $pa ? $db <=> $da : $da <=> $db;
		}
	);
	set_transient( 'pl_events', $items, 5 * MINUTE_IN_SECONDS );
	return $items;
}

function pl_event_find( $slug ) {
	foreach ( pl_events() as $x ) {
		if ( $x['slug'] === $slug ) {
			return $x;
		}
	}
	return null;
}

/** What the browser gets. The HubSpot form ID stays on the server: the page only learns whether registration is open. */
function pl_event_view( $x, $full = false ) {
	$o = array(
		'slug'        => $x['slug'],
		'name'        => $x['name'],
		'type'        => $x['type'],
		'location'    => $x['location'],
		'summary'     => $x['summary'],
		'status'      => $x['status'],
		'startDate'   => $x['startDate'],
		'endDate'     => $x['endDate'],
		'featured'    => $x['featured'],
		'image'       => pl_img_fit( $x['image'] ),
		'canRegister' => pl_is_guid( $x['formId'] ),
	);
	if ( $full ) {
		$o['body']       = pl_post_body( get_post( $x['id'] ) );
		$o['buttonText'] = $x['buttonText'] ? $x['buttonText'] : 'Register';
	}
	return $o;
}

/**
 * GET /api/happenings              { items }   every visible event, in display order
 * GET /api/happenings?slug=<slug>  { item }    one event with its body, or 404
 */
function pl_api_happenings() {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		header( 'Allow: GET' );
		pl_send_json( 405, array( 'error' => 'Method not allowed' ) );
	}
	if ( ! empty( $_GET['slug'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		$x = pl_event_find( sanitize_title( wp_unslash( $_GET['slug'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $x ) {
			pl_send_json( 200, array( 'item' => pl_event_view( $x, true ) ), 60 );
		}
		pl_send_json( 404, array( 'error' => 'Not found' ) );
	}
	pl_send_json( 200, array( 'items' => array_map( 'pl_event_view', pl_events() ) ), 60 );
}
