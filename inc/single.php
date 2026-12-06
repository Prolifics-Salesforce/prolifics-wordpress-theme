<?php
/**
 * Article, item and event pages, written on the server so search engines, AI crawlers and link previews get the
 * full text. The page scripts see data-ssr and leave the content alone (they still add the related list).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pl_long_day( $ymd ) {
	$t = strtotime( $ymd . ' UTC' );
	return $t ? gmdate( 'F j, Y', $t ) : '';
}

function pl_long_ms( $ms ) {
	return gmdate( 'F j, Y', (int) floor( $ms / 1000 ) );
}

function pl_event_when( $x ) {
	if ( null === $x['startDate'] ) {
		return '';
	}
	return ( null === $x['endDate'] || $x['endDate'] <= $x['startDate'] ) ? pl_long_ms( $x['startDate'] ) : pl_long_ms( $x['startDate'] ) . ' to ' . pl_long_ms( $x['endDate'] );
}

function pl_single_context( $c, $post ) {
	$shells = pl_json_file( 'shells' );
	$a      = pl_assets_uri();

	if ( 'pl_event' === $post->post_type ) {
		$shell = $shells['event'];
		$x     = pl_event_item( $post );
		if ( 'hidden' === strtolower( $x['status'] ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return pl_build_context();
		}
		$body = pl_post_body( $post );
		$s    = strtolower( $x['status'] );
		$past = 'past' === $s;
		$open = pl_is_guid( $x['formId'] ) && ! $past;
		$desc = pl_short( $x['summary'] ? $x['summary'] : $body );
		$url  = get_permalink( $post );
		$online = (bool) preg_match( '/webinar|online|virtual/i', $x['type'] . ' ' . $x['location'] );
		$ld   = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'Event',
			'name'                => $x['name'],
			'description'         => $desc ? $desc : 'An event from Prolifics.',
			'url'                 => $url,
			'eventAttendanceMode' => 'https://schema.org/' . ( $online ? 'OnlineEventAttendanceMode' : 'OfflineEventAttendanceMode' ),
			'organizer'           => array( '@type' => 'Organization', 'name' => 'Prolifics' ),
		);
		if ( null !== $x['startDate'] ) {
			$ld['startDate'] = gmdate( 'c', (int) ( $x['startDate'] / 1000 ) );
		}
		if ( null !== $x['endDate'] ) {
			$ld['endDate'] = gmdate( 'c', (int) ( $x['endDate'] / 1000 ) );
		}
		if ( $online ) {
			$ld['location'] = array( '@type' => 'VirtualLocation', 'url' => $url );
		} elseif ( $x['location'] ) {
			$ld['location'] = array( '@type' => 'Place', 'name' => $x['location'], 'address' => $x['location'] );
		}
		if ( $x['image'] ) {
			$ld['image'] = $x['image']['url'];
		}
		$meta = '';
		foreach ( array( array( 'When', pl_event_when( $x ) ), array( 'Where', $x['location'] ), array( 'Status', 'live' === $s ? 'Live now' : ( $past ? 'Past' : '' ) ) ) as $p ) {
			if ( $p[1] ) {
				$meta .= '<div><dt>' . $p[0] . '</dt><dd>' . esc_html( $p[1] ) . '</dd></div>';
			}
		}
		$label = $x['buttonText'] ? $x['buttonText'] : 'Register';
		$main  = '<main id="main"><section class="hp-top hp-one" id="hp-one"><div class="wrap"><p class="hp-note" id="hp-wait" hidden>Loading</p>'
			. '<div class="hp-dg' . ( $open ? '' : ' solo' ) . '" id="hp-detail" data-ssr="1"><article class="hp-art">'
			. '<p class="kick" id="hp-type">' . esc_html( $x['type'] ? $x['type'] : 'Event' ) . '</p>'
			. '<h1 id="hp-name">' . esc_html( $x['name'] ) . '</h1>'
			. '<dl class="hp-meta" id="hp-meta"' . ( $meta ? '' : ' hidden' ) . '>' . $meta . '</dl>'
			. ( $x['image'] ? '<figure class="hp-fig" id="hp-fig"><img src="' . esc_url( $x['image']['url'] ) . '" alt="' . esc_attr( $x['image']['alt'] ) . '"></figure>' : '<figure class="hp-fig" hidden id="hp-fig"></figure>' )
			. ( $x['summary'] ? '<p class="ph-lead" id="hp-sum">' . esc_html( $x['summary'] ) . '</p>' : '<p class="ph-lead" id="hp-sum" hidden></p>' )
			. '<div class="hp-body" id="hp-body">' . $body . '</div>'
			. '<a class="lnk" href="' . esc_url( home_url( '/events' ) ) . '">All events <svg aria-hidden="true" class="ar" viewBox="0 0 16 16"><path d="M3 8h9M8.5 4.5L12 8l-3.5 3.5" fill="none" stroke="currentColor" stroke-width="1.6"></path></svg></a></article>'
			. ( $open ? str_replace( array( '{{label}}', '{{slug}}', '{{A}}', 'action="/api/lead"' ), array( esc_html( $label ), esc_attr( $x['slug'] ), $a, 'action="/pl-api/lead"' ), $shell['reg'] ) : '' )
			. '</div></div></section></main>';

		$c['kind']        = 'event';
		$c['styles']      = $shell['styles'];
		$c['scripts']     = $shell['scripts'];
		$c['description'] = $c['description'] ? $c['description'] : ( $desc ? $desc : 'An event from Prolifics.' );
		$c['ldjson'][]    = $ld;
		$c['noindex']     = $c['noindex'] || 'hidden' === $s;
		if ( $x['image'] ) {
			$c['og_image']     = $x['image']['url'];
			$c['og_image_own'] = true;
		}
		$c['main'] = str_replace( array( '{{crumb}}', '{{A}}' ), array( esc_html( $x['name'] ), $a ), $shell['crumbs'] ) . $main;
		return $c;
	}

	// An article (post) or a resource item (one pager, video).
	$item  = 'pl_item' === $post->post_type;
	$shell = $shells[ $item ? 'item' : 'article' ];
	$x     = pl_library_item( $post );
	$body  = pl_post_body( $post );
	$desc  = pl_short( $x['summary'] ? $x['summary'] : $body );
	$desc  = $desc ? $desc : 'From the Prolifics resource center.';
	$url   = get_permalink( $post );
	if ( $x['video'] ) {
		$ld = array(
			'@context'     => 'https://schema.org',
			'@type'        => 'VideoObject',
			'name'         => $x['title'],
			'description'  => $desc,
			'embedUrl'     => 'https://www.youtube-nocookie.com/embed/' . $x['video'],
			'thumbnailUrl' => $x['image'] ? $x['image']['thumb'] : 'https://i.ytimg.com/vi/' . $x['video'] . '/hqdefault.jpg',
			'uploadDate'   => $x['date'],
		);
	} else {
		$ld = array(
			'@context'         => 'https://schema.org',
			'@type'            => 'Article',
			'headline'         => $x['title'],
			'description'      => $desc,
			'datePublished'    => $x['date'],
			'dateModified'     => get_post_modified_time( 'Y-m-d', true, $post ),
			'mainEntityOfPage' => $url,
			'author'           => array( '@type' => 'Organization', 'name' => 'Prolifics' ),
			'publisher'        => array( '@type' => 'Organization', 'name' => 'Prolifics' ),
		);
		if ( $x['image'] ) {
			$ld['image'] = $x['image']['url'];
		}
	}
	$fig = '<figure class="rs-fig" hidden id="rs-fig"></figure>';
	if ( $x['video'] ) {
		$fig = '<figure class="rs-fig vid" id="rs-fig"><iframe src="https://www.youtube-nocookie.com/embed/' . rawurlencode( $x['video'] ) . '" title="' . esc_attr( $x['title'] )
			. '" loading="lazy" allow="accelerometer; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></figure>';
	} elseif ( $x['image'] ) {
		$fig = '<figure class="rs-fig" id="rs-fig"><img src="' . esc_url( $x['image']['url'] ) . '" alt="' . esc_attr( $x['image']['alt'] ) . '"></figure>';
	}
	$file = $x['file'] ? '<a class="btn btn-p rs-open" href="' . esc_url( $x['file'] ) . '" download rel="noopener">Download</a>' : '';
	$day  = pl_long_day( $x['date'] );
	$lead = $item && $x['summary'] ? '<p class="ph-lead rs-sum" id="rs-sum">' . esc_html( $x['summary'] ) . '</p>' : '<p class="ph-lead rs-sum" hidden id="rs-sum"></p>';
	$main = '<main id="main"><section class="rs-top"><div class="wrap"><p class="rs-note" id="rs-wait" hidden>Loading</p>'
		. '<article class="rs-art" id="rs-article" data-ssr="1" data-type="' . esc_attr( $x['type']['slug'] ) . '">'
		. '<p class="kick" id="rs-type">' . esc_html( $x['type']['label'] ) . '</p>'
		. '<h1 id="rs-title">' . esc_html( $x['title'] ) . '</h1>'
		. ( $day ? '<p class="rs-date" id="rs-date">' . esc_html( $day ) . '</p>' : '<p class="rs-date" id="rs-date" hidden></p>' )
		. $lead . $fig
		. '<div class="rs-body" id="rs-body">' . $body . '</div>' . $file
		. '<a class="lnk" href="' . esc_url( home_url( '/resources#library' ) ) . '">All resources <svg aria-hidden="true" class="ar" viewBox="0 0 16 16"><path d="M3 8h9M8.5 4.5L12 8l-3.5 3.5" fill="none" stroke="currentColor" stroke-width="1.6"></path></svg></a>'
		. '</article></div></section>' . str_replace( array( '{{A}}', 'action="/api/lead"' ), array( $a, 'action="/pl-api/lead"' ), $shell['tail'] ) . '</main>';

	$c['kind']        = $item ? 'item' : 'article';
	$c['styles']      = $shell['styles'];
	$c['scripts']     = $shell['scripts'];
	$c['og_type']     = 'article';
	$c['description'] = $c['description'] ? $c['description'] : $desc;
	$c['ldjson'][]    = $ld;
	if ( $x['image'] ) {
		$c['og_image']     = $x['image']['url'];
		$c['og_image_own'] = true;
	}
	$c['main'] = str_replace( array( '{{crumb}}', '{{A}}' ), array( esc_html( $x['title'] ), $a ), $shell['crumbs'] ) . $main;
	return $c;
}
