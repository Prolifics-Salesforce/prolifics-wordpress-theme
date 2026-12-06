<?php
/**
 * Final pass over each public page before it is sent: accessibility repairs and image hints.
 * Works on the finished HTML so that pages already stored in WordPress benefit without being re-imported.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Sizes of the theme's own images (written by dev/optimize_images.py): path => [ width, height, has 1x copy ]. */
function pl_image_map() {
	static $map = null;
	if ( null === $map ) {
		$file = PROLIFICS_DIR . '/assets/images.json';
		$map  = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$map  = is_array( $map ) ? $map : array();
	}
	return $map;
}

/**
 * HubSpot serves a resized copy of a file when it is asked through /hub/<id>/hubfs/<path>?width=N.
 * Returns that address, or '' when the URL is not a HubSpot file (or is already sized).
 */
function pl_hs_img( $url, $width ) {
	$url = (string) $url;
	if ( ! preg_match( '~^https://([a-z0-9.\-]*hubspotusercontent[a-z0-9.\-]*)/hubfs/(\d+)/([^?#]+\.(?:jpe?g|png|webp))$~i', $url, $m ) ) {
		return '';
	}
	return 'https://' . $m[1] . '/hub/' . $m[2] . '/hubfs/' . $m[3] . '?width=' . (int) $width;
}

/** An image array ( url, thumb, alt ) with HubSpot files asked for at sensible sizes instead of the original upload. */
function pl_img_fit( $image ) {
	if ( is_array( $image ) && ! empty( $image['url'] ) ) {
		$big   = pl_hs_img( $image['url'], 1600 );
		$small = pl_hs_img( ! empty( $image['thumb'] ) ? $image['thumb'] : $image['url'], 800 );
		if ( $big ) {
			$image['url'] = $big;
		}
		if ( $small ) {
			$image['thumb'] = $small;
		}
	}
	return $image;
}

/** Width and height of a remote image, learned once from a tiny copy and remembered. [0,0] when unknown. */
function pl_remote_dims( $url ) {
	static $map = null, $fetched = 0, $dirty = false;
	if ( null === $map ) {
		$map = get_option( 'pl_img_dims', array() );
		$map = is_array( $map ) ? $map : array();
	}
	$key = md5( $url );
	if ( isset( $map[ $key ] ) ) {
		return $map[ $key ];
	}
	$tiny = pl_hs_img( $url, 96 );
	if ( ! $tiny || $fetched >= 3 ) {
		return array( 0, 0 );
	}
	++$fetched;
	$dims = array( 0, 0 );
	$r    = wp_remote_get( $tiny, array( 'timeout' => 4, 'redirection' => 2 ) );
	if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
		$size = @getimagesizefromstring( (string) wp_remote_retrieve_body( $r ) ); // phpcs:ignore
		if ( $size && $size[0] > 0 && $size[1] > 0 ) {
			$dims = array( 1600, (int) round( 1600 * $size[1] / $size[0] ) );
		}
	}
	$map[ $key ] = $dims;
	if ( count( $map ) > 3000 ) {
		$map = array_slice( $map, -2000, null, true );
	}
	if ( ! $dirty ) {
		$dirty = true;
		add_action(
			'shutdown',
			function () use ( &$map ) {
				update_option( 'pl_img_dims', $map, false );
			}
		);
	}
	return $dims;
}

function pl_polish_remote_img( $tag, $url ) {
	$add = '';
	if ( false === strpos( $tag, ' srcset=' ) ) {
		$tag  = preg_replace( '/\ssrc="[^"]+"/', ' src="' . esc_url( pl_hs_img( $url, 1600 ) ) . '"', $tag, 1 );
		$add .= ' srcset="' . esc_url( pl_hs_img( $url, 800 ) ) . ' 800w, ' . esc_url( pl_hs_img( $url, 1600 ) ) . ' 1600w" sizes="(max-width: 860px) 100vw, 1200px"';
	}
	if ( ! preg_match( '/\s(?:width|height)="/', $tag ) ) {
		$d = pl_remote_dims( $url );
		if ( $d[0] ) {
			$add .= ' width="' . (int) $d[0] . '" height="' . (int) $d[1] . '" data-wh';
		}
	}
	if ( false === strpos( $tag, ' decoding=' ) ) {
		$add .= ' decoding="async"';
	}
	return $add ? preg_replace( '/\s*\/?>$/', $add . '>', $tag, 1 ) : $tag;
}

function pl_polish_img( $m ) {
	$tag = $m[0];
	if ( ! preg_match( '/\ssrc="([^"]+)"/', $tag, $s ) ) {
		return $tag;
	}
	if ( pl_hs_img( $s[1], 1 ) ) {
		return pl_polish_remote_img( $tag, html_entity_decode( $s[1], ENT_QUOTES ) );
	}
	$base = pl_assets_uri() . '/';
	if ( 0 !== strpos( $s[1], $base ) ) {
		return $tag;
	}
	$rel = strtok( substr( $s[1], strlen( $base ) ), '?#' );
	$map = pl_image_map();
	if ( empty( $map[ $rel ] ) ) {
		return $tag;
	}
	$d   = $map[ $rel ];
	$add = '';
	if ( ! preg_match( '/\s(?:width|height)="/', $tag ) ) {
		// data-wh: the numbers only reserve the right shape while loading; assets/theme/a11y.css keeps the size itself automatic.
		$add .= ' width="' . (int) $d[0] . '" height="' . (int) $d[1] . '" data-wh';
	}
	if ( ! empty( $d[2] ) && false === strpos( $tag, ' srcset=' ) ) {
		$one  = preg_replace( '/(\.\w+)$/', '.1x$1', $rel );
		$add .= ' srcset="' . esc_url( $base . $one ) . ' 1x, ' . esc_url( $s[1] ) . ' 2x"';
	}
	// A half-width copy for small slots: the browser picks by the picture's real size on screen (lazy pictures only).
	if ( ! empty( $d[3] ) && false === strpos( $tag . $add, ' srcset=' ) && false !== strpos( $tag, 'loading="lazy"' ) ) {
		$half = preg_replace( '/(\.\w+)$/', '.half$1', $rel );
		$add .= ' srcset="' . esc_url( $base . $half ) . ' ' . (int) $d[3] . 'w, ' . esc_url( $s[1] ) . ' ' . (int) $d[0] . 'w" sizes="auto"';
	}
	return $add ? preg_replace( '/\s*\/?>$/', $add . '>', $tag, 1 ) : $tag;
}

/**
 * Loading order (1.0.9): the first pictures of the page are fetched first, everything further down waits until the
 * visitor scrolls near it, and an article's lead picture from HubSpot starts downloading as early as possible.
 */
function pl_polish_priority( $html ) {
	if ( ! apply_filters( 'prolifics_image_priority', true ) ) {
		return $html;
	}
	$at = stripos( $html, '<main' );
	if ( false === $at ) {
		return $html;
	}
	$end  = stripos( $html, '</main>', $at );
	$end  = false === $end ? strlen( $html ) : $end;
	$main = substr( $html, $at, $end - $at );
	$n    = 0;
	$lead = '';
	$main = preg_replace_callback(
		'/<img\b[^>]*>/i',
		function ( $m ) use ( &$n, &$lead ) {
			$tag = $m[0];
			++$n;
			if ( false !== stripos( $tag, ' loading=' ) || false !== stripos( $tag, 'fetchpriority=' ) ) {
				return $tag;
			}
			if ( $n <= 2 ) {
				if ( 1 === $n && preg_match( '/\ssrc="(https:\/\/[^"]*hubspotusercontent[^"]*)"/i', $tag, $s ) ) {
					$lead = $tag;
				}
				return preg_replace( '/\s*\/?>$/', ' fetchpriority="high">', $tag, 1 );
			}
			return preg_replace( '/\s*\/?>$/', ' loading="lazy">', $tag, 1 );
		},
		$main
	);
	$tail = substr( $html, $end );
	// Pictures in the footer are never on the first screen.
	$tail = preg_replace_callback(
		'/<img\b(?![^>]*\sloading=)[^>]*>/i',
		function ( $m ) {
			return preg_replace( '/\s*\/?>$/', ' loading="lazy">', $m[0], 1 );
		},
		$tail
	);
	$html = substr( $html, 0, $at ) . $main . $tail;
	if ( $lead && preg_match( '/\ssrc="([^"]+)"/', $lead, $s ) ) {
		$host = wp_parse_url( html_entity_decode( $s[1] ), PHP_URL_HOST );
		$link = '<link rel="preconnect" href="https://' . esc_attr( $host ) . '" crossorigin>' . "\n";
		$set  = preg_match( '/\ssrcset="([^"]+)"/', $lead, $ss ) ? ' imagesrcset="' . $ss[1] . '"' : '';
		$size = preg_match( '/\ssizes="([^"]+)"/', $lead, $sz ) ? ' imagesizes="' . $sz[1] . '"' : '';
		$link .= '<link rel="preload" as="image" fetchpriority="high" href="' . $s[1] . '"' . $set . $size . '>' . "\n";
		$html = preg_replace( '~<meta name="viewport"[^>]*>~i', '$0' . "\n" . $link, $html, 1 );
	}
	return $html;
}

function pl_polish( $html ) {
	if ( ! is_string( $html ) || strlen( $html ) < 200 || false === stripos( $html, '</html>' ) ) {
		return $html;
	}
	$parts = preg_split( '/(<script\b.*?<\/script>|<style\b.*?<\/style>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
	$level = 0;
	foreach ( $parts as $i => $part ) {
		if ( $i % 2 ) {
			continue; // script and style blocks are left exactly as they are
		}
		// A list keeps its list meaning: the tab buttons above it still name the list they show.
		$part = preg_replace( '/(<[uo]l\b[^>]*?)\s+role="tabpanel"/i', '$1', $part );
		// Wide tables scroll sideways on phones: let keyboard users reach and scroll them.
		$part = preg_replace( '/<div class="tbl">/', '<div class="tbl" tabindex="0">', $part );
		// The small links bar above the header is navigation: say so, so no content sits outside a landmark.
		$part = preg_replace( '/<div class="util">/', '<div class="util" role="navigation" aria-label="Quick links">', $part, 1 );
		// Headings must not skip a level for screen readers; the look (h4 styling and so on) stays.
		$part = preg_replace_callback(
			'/<h([1-6])\b([^>]*)>/i',
			function ( $m ) use ( &$level ) {
				$n = (int) $m[1];
				if ( preg_match( '/\baria-level="(\d)"/', $m[2], $a ) ) {
					$level = (int) $a[1];
					return $m[0];
				}
				if ( preg_match( '/\brole="(?:none|presentation)"/', $m[2] ) ) {
					return $m[0];
				}
				if ( $level && $n > $level + 1 ) {
					++$level;
					return '<h' . $n . $m[2] . ' aria-level="' . $level . '">';
				}
				$level = $n;
				return $m[0];
			},
			$part
		);
		$part        = preg_replace_callback( '/<img\b[^>]*>/i', 'pl_polish_img', $part );
		// The empty picture the page script fills on hover: give it its fixed size.
		$part = str_replace( '<img alt="">', '<img alt="" width="300" height="210" data-wh>', $part );
		// Field length limits in the browser (the server applies the same ones).
		$part = preg_replace_callback(
			'/<(input|textarea)\b[^>]*\sname="(firstname|lastname|email|phone|company|jobtitle|message)"[^>]*>/i',
			function ( $m ) {
				if ( false !== stripos( $m[0], 'maxlength=' ) ) {
					return $m[0];
				}
				$max = array( 'message' => 5000, 'email' => 254, 'phone' => 40 );
				$n   = isset( $max[ $m[2] ] ) ? $max[ $m[2] ] : 200;
				return preg_replace( '/\s*\/?>$/', ' maxlength="' . $n . '">', $m[0], 1 );
			},
			$part
		);
		$parts[ $i ] = $part;
	}
	$html = implode( '', $parts );
	$html = pl_polish_priority( $html );
	// Pages with an enquiry form get the form guard.
	if ( pl_opt( 'lead_guard' ) && false !== strpos( $html, 'api/lead' ) && false === strpos( $html, 'theme/guard.js' ) ) {
		$tag  = '<script defer src="' . esc_url( pl_assets_uri() . '/theme/guard.js?v=' . PROLIFICS_VERSION ) . '"></script>';
		$html = preg_replace( '~</body>~i', $tag . "\n</body>", $html, 1 );
	}
	return $html;
}

add_action(
	'template_redirect',
	function () {
		if ( is_admin() || is_feed() || is_robots() || is_trackback() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		if ( apply_filters( 'prolifics_polish', true ) ) {
			ob_start( 'pl_polish' );
		}
	},
	999
);
