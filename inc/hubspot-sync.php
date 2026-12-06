<?php
/**
 * Sync between HubSpot and WordPress.
 *
 * Every synced item keeps two fingerprints from the last sync: what HubSpot held (_pl_hs_hash) and what WordPress
 * held (_pl_wp_hash). Comparing them with the present tells which side changed since then:
 *
 *   only HubSpot changed     -> the WordPress copy is updated (pull)
 *   only WordPress changed   -> HubSpot is updated (push), when two-way sync is on
 *   both changed             -> the newest change is kept and copied to the other side
 *   neither changed          -> nothing happens
 *
 * With two-way sync off, a WordPress change to a HubSpot item is put back to match HubSpot.
 * With two-way sync on, items created in WordPress are also created in HubSpot, and items moved to the Trash (or
 * back to draft) in WordPress are unpublished in HubSpot. Nothing is ever permanently deleted in HubSpot.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ------------------------------------------------------------------ small helpers */

/** POST, PATCH or DELETE on the HubSpot API. Returns the decoded answer or a WP_Error (never containing the token). */
function pl_hs_request( $method, $path, $body = null ) {
	$token = pl_opt( 'hs_token' );
	if ( ! $token ) {
		return new WP_Error( 'pl_no_token', 'No HubSpot access token is saved yet.' );
	}
	$args = array( 'method' => $method, 'timeout' => 20, 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json' ) );
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	$r = wp_remote_request( pl_hs_base() . $path, $args );
	if ( is_wp_error( $r ) ) {
		return new WP_Error( 'pl_unreachable', 'HubSpot could not be reached (' . $r->get_error_message() . ').' );
	}
	$code = (int) wp_remote_retrieve_response_code( $r );
	$j    = json_decode( (string) wp_remote_retrieve_body( $r ), true );
	if ( $code >= 200 && $code < 300 ) {
		return is_array( $j ) ? $j : array();
	}
	$why = is_array( $j ) && ! empty( $j['message'] ) ? ' HubSpot said: ' . wp_strip_all_tags( substr( (string) $j['message'], 0, 240 ) ) : '';
	if ( 401 === $code ) {
		return new WP_Error( 'pl_401', 'HubSpot did not accept the access token (status 401).' );
	}
	if ( 403 === $code ) {
		return new WP_Error( 'pl_403', 'The HubSpot key is not allowed to write here (status 403). Add the write permissions listed under Two-way sync.' . $why );
	}
	return new WP_Error( 'pl_' . $code, 'HubSpot answered with status ' . $code . '.' . $why, array( 'status' => $code ) );
}

function pl_hs_find( $hs_id ) {
	$found = get_posts(
		array(
			'post_type'        => array( 'post', 'pl_item', 'pl_event' ),
			'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'trash', 'future' ),
			'meta_key'         => '_pl_hs_id', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'       => $hs_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			'numberposts'      => 1,
			'suppress_filters' => true,
		)
	);
	return $found ? $found[0] : null;
}

function pl_ensure_categories() {
	foreach ( pl_resource_types() as $t ) {
		if ( 'post' === $t['kind'] && ! get_term_by( 'slug', $t['slug'], 'category' ) ) {
			wp_insert_term( $t['one'], 'category', array( 'slug' => $t['slug'] ) );
		}
	}
}

/** Fingerprint of a HubSpot record (the extra "x" data, such as its last-updated time, is left out). */
function pl_hs_rec_hash( $rec ) {
	unset( $rec['x'] );
	return md5( pl_json( $rec ) );
}

/** Fingerprint of the WordPress copy: title, text, summary, address, status, picture and the detail fields. */
function pl_hs_copy_hash( $post_id ) {
	$p = get_post( $post_id );
	if ( ! $p ) {
		return '';
	}
	$bits = array( $p->post_title, $p->post_content, $p->post_excerpt, preg_replace( '/__trashed$/', '', $p->post_name ), $p->post_status, $p->post_date_gmt );
	foreach ( array( '_thumbnail_id', '_pl_item_type', '_pl_link', '_pl_featured', '_pl_ev_type', '_pl_ev_location', '_pl_ev_status', '_pl_ev_start', '_pl_ev_end', '_pl_ev_button', '_pl_ev_form_id', '_pl_image_url' ) as $k ) {
		$bits[] = (string) get_post_meta( $post_id, $k, true );
	}
	if ( 'post' === $p->post_type ) {
		$bits[] = pl_post_type_of( $p )['slug'];
	}
	return md5( implode( "\x1f", $bits ) );
}

function pl_hs_mark_synced( $post_id, $rec ) {
	clean_post_cache( $post_id );
	if ( $rec ) {
		update_post_meta( $post_id, '_pl_hs_hash', pl_hs_rec_hash( $rec ) );
		update_post_meta( $post_id, '_pl_hs_seen', '1' );
	}
	update_post_meta( $post_id, '_pl_wp_hash', pl_hs_copy_hash( $post_id ) );
}

/** After WordPress's version was sent to HubSpot: note it, and wait for HubSpot's new fingerprint at the next read. */
function pl_hs_mark_pushed( $post_id ) {
	if ( ! $post_id ) {
		return;
	}
	clean_post_cache( $post_id );
	update_post_meta( $post_id, '_pl_wp_hash', pl_hs_copy_hash( $post_id ) );
	update_post_meta( $post_id, '_pl_hs_hash', 'pushed' );
}

function pl_hs_wp_modified_ms( $post ) {
	$t = strtotime( $post->post_modified_gmt . ' UTC' );
	return $t ? $t * 1000 : 0;
}

/** The post's own picture when HubSpot could load it (a public https address), with its size. */
function pl_hs_wp_image( $post ) {
	if ( ! has_post_thumbnail( $post ) ) {
		return null;
	}
	$src = wp_get_attachment_image_src( get_post_thumbnail_id( $post ), 'full' );
	if ( ! $src || ! preg_match( '~^https://~i', $src[0] ) ) {
		return null;
	}
	return array( 'url' => $src[0], 'width' => (int) $src[1], 'height' => (int) $src[2], 'alt' => (string) get_post_meta( get_post_thumbnail_id( $post ), '_wp_attachment_image_alt', true ) );
}

/** The text as HTML, the way the site shows it. */
function pl_hs_wp_html( $post ) {
	return trim( (string) apply_filters( 'the_content', $post->post_content ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
}

function pl_hs_wp_slug( $post ) {
	return preg_replace( '/__trashed$/', '', $post->post_name );
}

/* ------------------------------------------------------------------ pull: HubSpot -> WordPress */

/** Writes a HubSpot record into WordPress (new, or over the linked copy). Returns the post ID or 0. */
function pl_hs_pull( $rec, $existing, &$report ) {
	$data = array(
		'post_type'    => $rec['post_type'],
		'post_status'  => 'publish',
		'post_title'   => $rec['title'],
		'post_name'    => $rec['slug'],
		'post_content' => $rec['body'],
		'post_excerpt' => $rec['summary'],
	);
	if ( null !== $rec['at'] ) {
		$data['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', (int) ( $rec['at'] / 1000 ) );
		$data['post_date']     = get_date_from_gmt( $data['post_date_gmt'] );
	}
	if ( $existing ) {
		if ( 'trash' === $existing->post_status ) {
			wp_untrash_post( $existing->ID );
		}
		$data['ID'] = $existing->ID;
		$id         = wp_update_post( wp_slash( $data ), true );
		$report['updated']++;
	} else {
		$id = wp_insert_post( wp_slash( $data ), true );
		$report['added']++;
	}
	if ( is_wp_error( $id ) || ! $id ) {
		$report['errors'][] = '"' . $rec['title'] . '" could not be saved' . ( is_wp_error( $id ) ? ': ' . $id->get_error_message() : '.' );
		return 0;
	}
	if ( 'post' === $rec['post_type'] ) {
		$term = get_term_by( 'slug', $rec['type'], 'category' );
		if ( ! $term ) {
			pl_ensure_categories();
			$term = get_term_by( 'slug', $rec['type'], 'category' );
		}
		if ( $term ) {
			wp_set_post_categories( $id, array( (int) $term->term_id ) );
		}
	}
	$meta = array_merge( $rec['meta'], array( '_pl_hs_id' => $rec['hs_id'], '_pl_image_url' => $rec['image'], '_pl_image_alt' => $rec['image_alt'] ) );
	if ( ! $existing ) {
		$meta['_pl_source'] = 'hubspot';
	}
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, wp_slash( $v ) );
	}
	if ( $existing && $rec['image'] && has_post_thumbnail( $id ) ) {
		delete_post_thumbnail( $id );   // HubSpot's picture is the current one
	}
	pl_hs_mark_synced( $id, $rec );
	return $id;
}

/* ------------------------------------------------------------------ push: WordPress -> HubSpot */

/** The value to write into a HubDB dropdown or text column so that it matches what the table already uses. */
function pl_hs_option_value( $table, $column, $wanted, $label ) {
	$known = isset( $GLOBALS['pl_hs_learn'][ $table ][ $column ] ) ? $GLOBALS['pl_hs_learn'][ $table ][ $column ] : array();
	$key   = preg_replace( '/[\s-]+/', '_', strtolower( trim( $wanted ) ) );
	if ( isset( $known[ $key ] ) ) {
		$v = $known[ $key ];
		return is_array( $v ) ? array_intersect_key( $v, array( 'id' => 1, 'name' => 1, 'type' => 1 ) ) + array( 'type' => 'option' ) : $v;
	}
	foreach ( $known as $v ) {
		if ( ! is_array( $v ) ) {
			return $label;   // the column is plain text in this table
		}
	}
	return array( 'name' => $key, 'type' => 'option' );
}

function pl_hs_publish_table( $table ) {
	$r = pl_hs_request( 'POST', '/cms/v3/hubdb/tables/' . rawurlencode( $table ) . '/draft/publish' );
	if ( is_wp_error( $r ) && 'pl_404' === $r->get_error_code() ) {
		$r = pl_hs_request( 'POST', '/cms/v3/hubdb/tables/' . rawurlencode( $table ) . '/draft/push-live' );
	}
	return $r;
}

/**
 * Sends one article to the HubSpot blog. $hs_id is "post:<id>" for a linked post, '' for a new one.
 * Returns the HubSpot ID string ("post:123") or a WP_Error.
 */
function pl_hs_push_post( $post, $hs_id, $rec ) {
	$learn = isset( $GLOBALS['pl_hs_learn']['posts'] ) ? $GLOBALS['pl_hs_learn']['posts'] : array( 'tags' => array(), 'author' => '', 'prefix' => array() );
	$live  = 'publish' === $post->post_status;
	$id    = $hs_id ? substr( $hs_id, 5 ) : '';
	if ( ! $live ) {
		if ( ! $id ) {
			return '';
		}
		$r = pl_hs_request( 'PATCH', '/cms/v3/blogs/posts/' . rawurlencode( $id ), array( 'state' => 'DRAFT' ) );
		return is_wp_error( $r ) ? $r : $hs_id;
	}
	$type  = pl_post_type_of( $post )['slug'];
	$html  = pl_hs_wp_html( $post );
	$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
	$desc  = trim( (string) $post->post_excerpt );
	$desc  = '' !== $desc ? $desc : pl_short( $html, 155 );
	$body  = array(
		'name'            => $title,
		'htmlTitle'       => $title,
		'postBody'        => $html,
		'metaDescription' => '' !== $desc ? $desc : $title,
		'state'           => 'PUBLISHED',
		'publishDate'     => gmdate( 'Y-m-d\TH:i:s\Z', (int) get_post_time( 'U', true, $post ) ),
	);
	$img = pl_hs_wp_image( $post );
	if ( $img ) {
		$body['featuredImage']        = $img['url'];
		$body['featuredImageAltText'] = $img['alt'];
		$body['useFeaturedImage']     = true;
	} elseif ( ! $id ) {
		$body['useFeaturedImage'] = false;
	}
	// The type tag: keep any other tags the post has in HubSpot, swap only the type.
	$type_tag = isset( $learn['tags'][ $type ] ) ? (string) $learn['tags'][ $type ] : '';
	if ( ! $type_tag ) {
		return new WP_Error( 'pl_no_tag', 'HubSpot has no blog tag named "' . str_replace( '-', ' ', $type ) . '". Create that tag in HubSpot first.' );
	}
	$tags = array( $type_tag );
	foreach ( (array) ( $rec && isset( $rec['x']['tags'] ) ? $rec['x']['tags'] : array() ) as $t ) {
		if ( ! in_array( (string) $t, array_map( 'strval', $learn['tags'] ), true ) ) {
			$tags[] = (string) $t;
		}
	}
	$body['tagIds'] = array_values( array_unique( $tags ) );
	$slug           = pl_hs_wp_slug( $post );

	if ( $id ) {
		if ( $rec && $rec['slug'] !== $slug && ! empty( $rec['x']['slug_full'] ) ) {
			$dir          = implode( '/', array_slice( explode( '/', $rec['x']['slug_full'] ), 0, -1 ) );
			$body['slug'] = ( '' !== $dir ? $dir . '/' : '' ) . $slug;
		}
		$r = pl_hs_request( 'PATCH', '/cms/v3/blogs/posts/' . rawurlencode( $id ), $body );
		if ( ! is_wp_error( $r ) || 'pl_404' !== $r->get_error_code() ) {
			return is_wp_error( $r ) ? $r : $hs_id;
		}
		// Gone from HubSpot altogether: fall through and create it again.
	}
	$author = $learn['author'];
	if ( ! $author ) {
		$a      = pl_hs_get( '/cms/v3/blogs/authors?limit=1' );
		$author = ! is_wp_error( $a ) && ! empty( $a['results'][0]['id'] ) ? (string) $a['results'][0]['id'] : '';
	}
	if ( ! $author ) {
		return new WP_Error( 'pl_no_author', 'HubSpot needs a blog author before a post can be published. Add one in HubSpot (Blog > Authors).' );
	}
	$dir                   = isset( $learn['prefix'][ $type ] ) ? $learn['prefix'][ $type ] : ( isset( $learn['prefix']['*'] ) ? $learn['prefix']['*'] : '' );
	$body['slug']          = ( '' !== $dir ? $dir . '/' : '' ) . $slug;
	$body['contentGroupId'] = (string) pl_opt( 'hs_blog_id' );
	$body['blogAuthorId']  = $author;
	$r                     = pl_hs_request( 'POST', '/cms/v3/blogs/posts', $body );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	if ( empty( $r['id'] ) ) {
		return new WP_Error( 'pl_no_id', 'HubSpot did not return the new post.' );
	}
	if ( isset( $r['state'] ) && 'PUBLISHED' !== $r['state'] ) {
		pl_hs_request( 'PATCH', '/cms/v3/blogs/posts/' . rawurlencode( (string) $r['id'] ), array( 'state' => 'PUBLISHED' ) );
	}
	return 'post:' . $r['id'];
}

/** Sends a row to a HubDB table (draft). The caller publishes the table once after all rows. */
function pl_hs_push_row( $table, $prefix, $hs_id, $values ) {
	$id   = $hs_id ? substr( $hs_id, strlen( $prefix ) ) : '';
	$base = '/cms/v3/hubdb/tables/' . rawurlencode( $table ) . '/rows';
	if ( $id ) {
		$r = pl_hs_request( 'PATCH', $base . '/' . rawurlencode( $id ) . '/draft', array( 'values' => $values ) );
		if ( ! is_wp_error( $r ) || 'pl_404' !== $r->get_error_code() ) {
			return is_wp_error( $r ) ? $r : $hs_id;
		}
	}
	$r = pl_hs_request( 'POST', $base, array( 'values' => $values ) );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return empty( $r['id'] ) ? new WP_Error( 'pl_no_id', 'HubSpot did not return the new row.' ) : $prefix . $r['id'];
}

function pl_hs_push_item( $post, $hs_id, $rec ) {
	$table = (string) pl_opt( 'hs_items_table' );
	$live  = 'publish' === $post->post_status;
	if ( ! $live ) {
		if ( ! $hs_id ) {
			return '';
		}
		// Off the site means any status other than "published": use one the table already knows when there is one.
		$known = isset( $GLOBALS['pl_hs_learn']['items']['status'] ) ? array_keys( $GLOBALS['pl_hs_learn']['items']['status'] ) : array();
		$other = array_values( array_diff( $known, array( 'published' ) ) );
		return pl_hs_push_row( $table, 'row:', $hs_id, array( 'status' => pl_hs_option_value( 'items', 'status', $other ? $other[0] : 'draft', 'draft' ) ) );
	}
	$video  = 'video' === get_post_meta( $post->ID, '_pl_item_type', true );
	$values = array(
		'name'         => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
		'slug'         => pl_hs_wp_slug( $post ),
		'type'         => pl_hs_option_value( 'items', 'type', $video ? 'video' : 'one_pager', $video ? 'Video' : 'One Pager' ),
		'status'       => pl_hs_option_value( 'items', 'status', 'published', 'published' ),
		'link'         => (string) get_post_meta( $post->ID, '_pl_link', true ),
		'summary'      => trim( (string) $post->post_excerpt ),
		'body'         => pl_hs_wp_html( $post ),
		'publish_date' => (int) get_post_time( 'U', true, $post ) * 1000,
		'featured'     => '1' === (string) get_post_meta( $post->ID, '_pl_featured', true ) ? 1 : 0,
	);
	$img = pl_hs_wp_image( $post );
	if ( $img ) {
		$values['image'] = array( 'url' => $img['url'], 'width' => $img['width'], 'height' => $img['height'], 'altText' => $img['alt'], 'type' => 'image' );
	}
	return pl_hs_push_row( $table, 'row:', $hs_id, $values );
}

function pl_hs_push_event( $post, $hs_id, $rec ) {
	$table  = (string) pl_opt( 'hs_events_table' );
	$live   = 'publish' === $post->post_status;
	$m      = function ( $k ) use ( $post ) {
		return trim( (string) get_post_meta( $post->ID, $k, true ) );
	};
	$status = strtolower( $m( '_pl_ev_status' ) );
	$labels = array( '' => 'Upcoming', 'upcoming' => 'Upcoming', 'live' => 'Live', 'past' => 'Past', 'hidden' => 'Hidden' );
	if ( ! $live ) {
		return $hs_id ? pl_hs_push_row( $table, 'event:', $hs_id, array( 'status' => pl_hs_option_value( 'events', 'status', 'hidden', 'Hidden' ) ) ) : '';
	}
	$values = array(
		'name'        => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
		'slug'        => pl_hs_wp_slug( $post ),
		'status'      => pl_hs_option_value( 'events', 'status', '' === $status ? 'upcoming' : $status, isset( $labels[ $status ] ) ? $labels[ $status ] : $m( '_pl_ev_status' ) ),
		'location'    => $m( '_pl_ev_location' ),
		'summary'     => trim( (string) $post->post_excerpt ),
		'body'        => pl_hs_wp_html( $post ),
		'featured'    => '1' === $m( '_pl_featured' ) ? 1 : 0,
		'button_text' => $m( '_pl_ev_button' ),
		'form_id'     => $m( '_pl_ev_form_id' ),
	);
	if ( '' !== $m( '_pl_ev_type' ) ) {
		$values['type'] = pl_hs_option_value( 'events', 'type', $m( '_pl_ev_type' ), $m( '_pl_ev_type' ) );
	}
	foreach ( array( 'start_date' => '_pl_ev_start', 'end_date' => '_pl_ev_end' ) as $col => $key ) {
		$ms = pl_date_ms( $m( $key ) );
		if ( null !== $ms ) {
			$values[ $col ] = $ms;
		}
	}
	$img = pl_hs_wp_image( $post );
	if ( $img ) {
		$values['image'] = array( 'url' => $img['url'], 'width' => $img['width'], 'height' => $img['height'], 'altText' => $img['alt'], 'type' => 'image' );
	}
	return pl_hs_push_row( $table, 'event:', $hs_id, $values );
}

/* ------------------------------------------------------------------ the sync */

function pl_hs_sources() {
	return array(
		'posts'  => array( 'label' => 'Blog posts', 'prefix' => 'post:', 'type' => 'post', 'fetch' => 'pl_hs_fetch_posts', 'push' => 'pl_hs_push_post', 'table' => '' ),
		'items'  => array( 'label' => 'One pagers and videos', 'prefix' => 'row:', 'type' => 'pl_item', 'fetch' => 'pl_hs_fetch_items', 'push' => 'pl_hs_push_item', 'table' => (string) pl_opt( 'hs_items_table' ) ),
		'events' => array( 'label' => 'Events', 'prefix' => 'event:', 'type' => 'pl_event', 'fetch' => 'pl_hs_fetch_events', 'push' => 'pl_hs_push_event', 'table' => (string) pl_opt( 'hs_events_table' ) ),
	);
}

/** Is this record on the HubSpot side "on the site"? (Events stay in the list when hidden.) */
function pl_hs_rec_live( $rec ) {
	return ! ( 'pl_event' === $rec['post_type'] && 'hidden' === strtolower( (string) $rec['meta']['_pl_ev_status'] ) );
}

function pl_hs_sync_source( $key, $src, $push, &$report ) {
	$list = call_user_func( $src['fetch'] );
	if ( is_wp_error( $list ) ) {
		if ( 'pl_skip' === $list->get_error_code() ) {
			$report['notes'][] = $list->get_error_message();
		} else {
			$report['errors'][] = $src['label'] . ': ' . $list->get_error_message() . ' What is already on the site was kept.';
		}
		return;
	}
	$report['sources'][ $src['label'] ] = count( $list );
	$index = array();
	foreach ( $list as $rec ) {
		$index[ $rec['hs_id'] ] = $rec;
	}
	$statuses = array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' );
	$linked   = get_posts( array( 'post_type' => $src['type'], 'post_status' => $statuses, 'meta_key' => '_pl_hs_id', 'meta_compare' => 'EXISTS', 'numberposts' => 5000, 'suppress_filters' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	$by_hs    = array();
	foreach ( $linked as $p ) {
		$by_hs[ (string) get_post_meta( $p->ID, '_pl_hs_id', true ) ] = $p;
	}

	// ---- WordPress -> HubSpot
	$pushed = array();   // post ID => true, for items sent in this run
	if ( $push ) {
		// Items made in WordPress that HubSpot does not have yet. One with the same address as a HubSpot item is
		// the same item: the two are joined instead of creating a second copy.
		$fresh = get_posts( array( 'post_type' => $src['type'], 'post_status' => 'publish', 'meta_key' => '_pl_hs_id', 'meta_compare' => 'NOT EXISTS', 'numberposts' => 500, 'has_password' => false, 'suppress_filters' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $fresh as $p ) {
			foreach ( $index as $hs_id => $rec ) {
				if ( $rec['slug'] === $p->post_name && ! isset( $by_hs[ $hs_id ] ) ) {
					update_post_meta( $p->ID, '_pl_hs_id', $hs_id );
					update_post_meta( $p->ID, '_pl_hs_seen', '1' );
					$by_hs[ $hs_id ] = $p;
					continue 2;   // decided below like any other linked item: the newest side wins
				}
			}
			$new_id = call_user_func( $src['push'], $p, '', null );
			if ( is_wp_error( $new_id ) ) {
				$report['errors'][] = '"' . $p->post_title . '" could not be created in HubSpot: ' . $new_id->get_error_message();
				continue;
			}
			if ( $new_id ) {
				update_post_meta( $p->ID, '_pl_hs_id', $new_id );
				pl_hs_mark_pushed( $p->ID );
				$by_hs[ $new_id ]  = $p;
				$pushed[ $p->ID ]  = true;
				$report['created']++;
			}
		}
		foreach ( $by_hs as $hs_id => $p ) {
			if ( isset( $pushed[ $p->ID ] ) ) {
				continue;
			}
			$rec        = isset( $index[ $hs_id ] ) ? $index[ $hs_id ] : null;
			$wp_last    = (string) get_post_meta( $p->ID, '_pl_wp_hash', true );
			$wp_changed = '' === $wp_last ? ! pl_is_from_hubspot( $p->ID ) : pl_hs_copy_hash( $p->ID ) !== $wp_last;
			if ( ! $wp_changed ) {
				continue;
			}
			$wp_live = 'publish' === $p->post_status;
			if ( $rec ) {
				$hs_last    = (string) get_post_meta( $p->ID, '_pl_hs_hash', true );
				$hs_changed = 'pushed' !== $hs_last && pl_hs_rec_hash( $rec ) !== $hs_last;
				if ( $hs_changed && (int) $rec['x']['updated'] >= pl_hs_wp_modified_ms( $p ) ) {
					continue;   // HubSpot's change is newer: it is pulled below
				}
			} elseif ( ! $wp_live ) {
				pl_hs_mark_synced( $p->ID, null );   // off the site on both sides: nothing to send
				continue;
			}
			$r = call_user_func( $src['push'], $p, $hs_id, $rec );
			if ( is_wp_error( $r ) ) {
				$report['errors'][] = '"' . $p->post_title . '" could not be saved to HubSpot: ' . $r->get_error_message() . ' The WordPress version was kept and will be tried again.';
				$pushed[ $p->ID ]   = 'failed';
				continue;
			}
			if ( $r && $r !== $hs_id ) {   // it had to be created again in HubSpot
				update_post_meta( $p->ID, '_pl_hs_id', $r );
				unset( $by_hs[ $hs_id ] );
				$by_hs[ $r ] = $p;
			}
			pl_hs_mark_pushed( $p->ID );
			$pushed[ $p->ID ] = true;
			$report[ $wp_live ? 'pushed' : 'unpublished' ]++;
		}
		// Items deleted for good in WordPress since the last sync: taken off the site in HubSpot too.
		$gone = (array) get_option( 'pl_hs_deleted', array() );
		$left = array();
		foreach ( $gone as $hs_id ) {
			if ( 0 !== strpos( (string) $hs_id, $src['prefix'] ) ) {
				$left[] = $hs_id;
				continue;
			}
			if ( isset( $index[ $hs_id ] ) && pl_hs_rec_live( $index[ $hs_id ] ) && ! isset( $by_hs[ $hs_id ] ) ) {
				$ghost = (object) array( 'ID' => 0, 'post_status' => 'trash', 'post_title' => $index[ $hs_id ]['title'], 'post_type' => $src['type'] );
				$r     = call_user_func( $src['push'], $ghost, $hs_id, $index[ $hs_id ] );
				if ( is_wp_error( $r ) ) {
					$report['errors'][] = '"' . $index[ $hs_id ]['title'] . '" was deleted in WordPress but could not be unpublished in HubSpot: ' . $r->get_error_message();
					$left[]             = $hs_id;
					continue;
				}
				$pushed[0] = true;
				$report['unpublished']++;
			}
		}
		update_option( 'pl_hs_deleted', $left, false );

		if ( array_filter( $pushed, function ( $v ) { return true === $v; } ) ) {
			if ( $src['table'] ) {
				$r = pl_hs_publish_table( $src['table'] );
				if ( is_wp_error( $r ) ) {
					$report['errors'][] = $src['label'] . ': the changes were saved in HubSpot but the table could not be published: ' . $r->get_error_message();
				}
			}
			// Read HubSpot again, so each item's fingerprint is what HubSpot now holds.
			$again = call_user_func( $src['fetch'] );
			if ( ! is_wp_error( $again ) ) {
				$index = array();
				foreach ( $again as $rec ) {
					$index[ $rec['hs_id'] ] = $rec;
				}
			}
		}
	}

	// ---- HubSpot -> WordPress
	$keep = array();
	foreach ( $index as $hs_id => $rec ) {
		$keep[ $hs_id ] = 1;
		$p              = isset( $by_hs[ $hs_id ] ) ? $by_hs[ $hs_id ] : null;
		if ( $p && ( isset( $pushed[ $p->ID ] ) || 'pushed' === (string) get_post_meta( $p->ID, '_pl_hs_hash', true ) ) ) {
			// Put in the WordPress Trash earlier (which unpublished it in HubSpot) and published again in HubSpot since:
			// HubSpot's publish is the newer decision, so the item comes back out of the Trash with HubSpot's content.
			if ( ! isset( $pushed[ $p->ID ] ) && 'trash' === $p->post_status && (int) $rec['x']['updated'] > pl_hs_wp_modified_ms( $p ) ) {
				pl_hs_pull( $rec, $p, $report );
				continue;
			}
			if ( ! isset( $pushed[ $p->ID ] ) || true === $pushed[ $p->ID ] ) {
				// WordPress was the newer side and HubSpot now holds its version: remember HubSpot's fingerprint
				// without copying anything back, so the WordPress text keeps its own formatting.
				$same = pl_hs_copy_hash( $p->ID ) === (string) get_post_meta( $p->ID, '_pl_wp_hash', true );
				update_post_meta( $p->ID, '_pl_hs_hash', pl_hs_rec_hash( $rec ) );
				update_post_meta( $p->ID, '_pl_hs_seen', '1' );
				if ( $same ) {
					$report['unchanged'] += isset( $pushed[ $p->ID ] ) ? 0 : 1;
				}
			}
			continue;
		}
		if ( ! $p ) {
			$clash = get_posts( array( 'name' => $rec['slug'], 'post_type' => 'pl_event' === $rec['post_type'] ? array( 'pl_event' ) : array( 'post', 'pl_item' ), 'post_status' => array( 'publish', 'future', 'private' ), 'numberposts' => 1, 'suppress_filters' => true ) );
			if ( $clash && $clash[0]->post_name === $rec['slug'] ) {
				$report['skipped'][] = '"' . $rec['title'] . '" was left out: WordPress already has an entry at the address "' . $rec['slug'] . '".';
				continue;
			}
			pl_hs_pull( $rec, null, $report );
			continue;
		}
		$hs_changed = pl_hs_rec_hash( $rec ) !== (string) get_post_meta( $p->ID, '_pl_hs_hash', true );
		$wp_last    = (string) get_post_meta( $p->ID, '_pl_wp_hash', true );
		$wp_changed = '' !== $wp_last && pl_hs_copy_hash( $p->ID ) !== $wp_last;
		if ( ! $hs_changed && ! $wp_changed ) {
			if ( '' === $wp_last ) {
				pl_hs_mark_synced( $p->ID, $rec );
			}
			$report['unchanged']++;
			continue;
		}
		if ( ! $hs_changed && $wp_changed && $push ) {
			continue;   // a push that failed above: keep the WordPress version for the next try
		}
		if ( ! $hs_changed && $wp_changed ) {
			$report['restored']++;
		}
		pl_hs_pull( $rec, $p, $report );
	}

	// Linked items that HubSpot no longer shows: unpublished or deleted there, so they leave the site.
	foreach ( $by_hs as $hs_id => $p ) {
		if ( isset( $keep[ $hs_id ] ) || isset( $pushed[ $p->ID ] ) || 'trash' === $p->post_status ) {
			continue;
		}
		if ( 'publish' !== $p->post_status ) {
			continue;
		}
		if ( '1' !== (string) get_post_meta( $p->ID, '_pl_hs_seen', true ) && ! pl_is_from_hubspot( $p->ID ) ) {
			continue;   // sent to HubSpot but never seen published there: not HubSpot's decision to remove
		}
		wp_trash_post( $p->ID );
		pl_hs_mark_synced( $p->ID, null );
		$report['removed']++;
	}
}

/** Runs the sync. Returns a report that the settings screen shows. */
function pl_hs_sync() {
	if ( get_transient( 'pl_sync_lock' ) ) {
		return array( 'at' => time(), 'busy' => true );
	}
	set_transient( 'pl_sync_lock', 1, 5 * MINUTE_IN_SECONDS );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 280 ); // phpcs:ignore
	}
	$GLOBALS['pl_hs_syncing'] = true;
	$GLOBALS['pl_hs_learn']   = array();
	wp_defer_term_counting( true );
	$report = array( 'at' => time(), 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'restored' => 0, 'created' => 0, 'pushed' => 0, 'unpublished' => 0, 'skipped' => array(), 'errors' => array(), 'notes' => array(), 'sources' => array() );
	$push   = (bool) pl_opt( 'push_enabled' );
	foreach ( pl_hs_sources() as $key => $src ) {
		pl_hs_sync_source( $key, $src, $push, $report );
	}
	wp_defer_term_counting( false );
	$GLOBALS['pl_hs_syncing'] = false;
	pl_library_flush();
	delete_transient( 'pl_sync_lock' );
	update_option( 'pl_sync_report', $report, false );
	do_action( 'prolifics_synced', $report );
	return $report;
}

/* ------------------------------------------------------------------ keeping HubSpot current between scheduled runs */

// A change saved in WordPress is sent on within about a minute, without waiting for the next scheduled sync.
function pl_hs_sync_soon( $post_id = 0 ) {
	if ( ! empty( $GLOBALS['pl_hs_syncing'] ) || ! pl_opt( 'push_enabled' ) || ! pl_opt( 'hs_token' ) ) {
		return;
	}
	if ( $post_id && ( wp_is_post_revision( $post_id ) || ! in_array( get_post_type( $post_id ), array( 'post', 'pl_item', 'pl_event' ), true ) ) ) {
		return;
	}
	if ( ! wp_next_scheduled( 'pl_sync_soon_event' ) ) {
		wp_schedule_single_event( time() + 20, 'pl_sync_soon_event' );
	}
}
add_action( 'save_post', 'pl_hs_sync_soon', 50 );
add_action( 'trashed_post', 'pl_hs_sync_soon', 50 );
add_action( 'untrashed_post', 'pl_hs_sync_soon', 50 );
add_action( 'pl_sync_soon_event', 'pl_hs_sync' );

// An item deleted for good in WordPress is remembered, so the next sync takes it off the site in HubSpot too
// (instead of bringing it back from HubSpot).
add_action(
	'before_delete_post',
	function ( $post_id ) {
		$hs_id = (string) get_post_meta( $post_id, '_pl_hs_id', true );
		if ( '' === $hs_id || ! empty( $GLOBALS['pl_hs_syncing'] ) || ! pl_opt( 'push_enabled' ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$gone   = (array) get_option( 'pl_hs_deleted', array() );
		$gone[] = $hs_id;
		update_option( 'pl_hs_deleted', array_values( array_unique( $gone ) ), false );
		pl_hs_sync_soon();
	}
);
