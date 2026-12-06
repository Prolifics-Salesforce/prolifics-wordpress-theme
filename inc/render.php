<?php
/**
 * Rendering. A structured page is stored as a template with numbered slots ({{pl:12}}) plus the values that fill
 * them; this file fills the slots, works out what the current address shows (the "context") and prints the head,
 * the shared header and footer, and the page's styles and scripts.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ------------------------------------------------------------------ fragments: template + fields */

/**
 * Fills a template. $types maps slot id to text|html|url|image, $values maps slot id to the stored value.
 * Text is escaped here; "html" values were cleaned when they were saved.
 */
function pl_fill( $template, $types, $values ) {
	$out = preg_replace_callback(
		'/\{\{pl:(\d+)\}\}/',
		function ( $m ) use ( $types, $values ) {
			$id   = $m[1];
			$v    = isset( $values[ $id ] ) ? (string) $values[ $id ] : '';
			$type = isset( $types[ $id ] ) ? $types[ $id ] : 'text';
			if ( 'html' === $type ) {
				return $v;
			}
			return 'text' === $type ? esc_html( $v ) : esc_attr( $v );
		},
		(string) $template
	);
	return str_replace( array( '{{A}}', 'action="/api/lead"' ), array( pl_assets_uri(), 'action="/pl-api/lead"' ), $out );
}

/** Splits a field list from the theme data into [ types, values ]. */
function pl_split_fields( $fields ) {
	$types  = array();
	$values = array();
	foreach ( (array) $fields as $f ) {
		$types[ (string) $f['id'] ]  = $f['type'];
		$values[ (string) $f['id'] ] = $f['value'];
	}
	return array( $types, $values );
}

/** A stored page: template, schema (id, type, label, group per field) and values. Null when the page is not structured. */
function pl_page_fragment( $post_id ) {
	$template = get_post_meta( $post_id, '_pl_template', true );
	if ( ! is_string( $template ) || '' === $template ) {
		return null;
	}
	$schema = pl_get_meta_json( $post_id, '_pl_schema' );
	$values = pl_get_meta_json( $post_id, '_pl_values' );
	$types  = array();
	foreach ( (array) $schema as $row ) {
		$types[ (string) $row[0] ] = $row[1];
	}
	return array( 'template' => $template, 'schema' => (array) $schema, 'types' => $types, 'values' => (array) $values );
}

/* ------------------------------------------------------------------ shared parts: top bar, header, mobile menu, footer */

function pl_chrome_parts() {
	return array( 'util' => 'Top bar', 'header' => 'Header and menus', 'drawer' => 'Mobile menu', 'footer' => 'Footer' );
}

/** One shared part: the edited copy from the database when there is one, the theme's original otherwise. */
function pl_chrome_fragment( $part ) {
	$data = pl_json_file( 'chrome' );
	if ( empty( $data[ $part ] ) ) {
		return null;
	}
	list( $types, $values ) = pl_split_fields( $data[ $part ]['fields'] );
	$saved = get_option( 'pl_chrome_' . $part );
	$saved = is_string( $saved ) ? json_decode( $saved, true ) : null;
	if ( is_array( $saved ) ) {
		foreach ( $saved as $id => $v ) {
			if ( isset( $values[ (string) $id ] ) ) {
				$values[ (string) $id ] = (string) $v;
			}
		}
	}
	$schema = array();
	foreach ( $data[ $part ]['fields'] as $f ) {
		$schema[] = array( $f['id'], $f['type'], $f['label'], $f['group'] );
	}
	return array( 'template' => $data[ $part ]['template'], 'schema' => $schema, 'types' => $types, 'values' => $values );
}

function pl_chrome( $part ) {
	$f = pl_chrome_fragment( $part );
	if ( ! $f ) {
		return '';
	}
	$html = pl_fill( $f['template'], $f['types'], $f['values'] );
	if ( 'header' === $part ) {
		$data = pl_json_file( 'chrome' );
		$thm  = pl_context( 'theme_toggle' ) && ! empty( $data['thm'] ) ? str_replace( '{{A}}', pl_assets_uri(), $data['thm'] ) : '';
		$html = str_replace( '{{thm}}', $thm, $html );
	}
	return $html;
}

function pl_chrome_top() {
	$data = pl_json_file( 'chrome' );
	return ( isset( $data['skip'] ) ? $data['skip'] : '' ) . pl_chrome( 'util' ) . pl_chrome( 'header' ) . pl_chrome( 'drawer' );
}

/* ------------------------------------------------------------------ context: what the current address shows */

/** Defaults for an inner page: the look of the article pages. */
function pl_context_defaults() {
	$shells = pl_json_file( 'shells' );
	$shell  = isset( $shells['article'] ) ? $shells['article'] : array( 'styles' => array(), 'scripts' => array() );
	return array(
		'kind'         => 'generic',
		'main'         => '',
		'title'        => '',
		'description'  => '',
		'canonical'    => '',
		'og_type'      => 'website',
		'og_image'     => pl_assets_uri() . '/og.jpg',
		'og_image_own' => false,
		'noindex'      => false,
		'body_class'   => 'inner',
		'theme_color'  => '#FFFFFF',
		'styles'       => $shell['styles'],
		'scripts'      => $shell['scripts'],
		'inline_style' => '',
		'theme_init'   => false,
		'theme_toggle' => false,
		'ldjson'       => array(),
		'preload'      => array(),
		'wp_styles'    => true,
	);
}

function pl_crumbs( $trail ) {
	// $trail: list of [ label, url|null ]; the last one is the current page.
	$out = '<nav aria-label="Breadcrumb" class="crumbs"><div class="wrap"><ol>';
	$n   = count( $trail );
	foreach ( $trail as $i => $t ) {
		$out .= $i === $n - 1 ? '<li aria-current="page">' . esc_html( $t[0] ) . '</li>' : '<li><a href="' . esc_url( $t[1] ) . '">' . esc_html( $t[0] ) . '</a></li>';
	}
	return $out . '</ol></div></nav>';
}

/** A plain page in the site's article layout: used for pages written in the WordPress editor and for "not found". */
function pl_prose_main( $trail, $kicker, $title, $body_html ) {
	return pl_crumbs( $trail ) . '<main id="main"><section class="rs-top"><div class="wrap"><article class="rs-art">'
		. ( $kicker ? '<p class="kick">' . esc_html( $kicker ) . '</p>' : '' )
		. '<h1>' . esc_html( $title ) . '</h1><div class="rs-body">' . $body_html . '</div></article></div></section></main>';
}

function pl_build_context() {
	$c = pl_context_defaults();

	if ( is_404() || ! is_singular() ) {
		$c['kind']    = '404';
		$c['title']   = 'Page not found | Prolifics';
		$c['noindex'] = true;
		$c['main']    = pl_prose_main(
			array( array( 'Home', home_url( '/' ) ), array( 'Page not found', null ) ),
			'',
			'This page is not available',
			'<p>The page may have moved. Start from the <a href="' . esc_url( home_url( '/' ) ) . '">home page</a>, browse our <a href="' . esc_url( home_url( '/services' ) ) . '">services</a> or <a href="' . esc_url( home_url( '/contact' ) ) . '">contact us</a>.</p>'
		);
		return $c;
	}

	$post           = get_queried_object();
	$c['canonical'] = get_permalink( $post );
	$seo_title      = (string) get_post_meta( $post->ID, '_pl_seo_title', true );
	$seo_desc       = (string) get_post_meta( $post->ID, '_pl_seo_desc', true );
	$c['noindex']   = '1' === (string) get_post_meta( $post->ID, '_pl_noindex', true );
	$c['title']     = $seo_title ? $seo_title : get_the_title( $post ) . ' | Prolifics';
	$c['description'] = $seo_desc;

	if ( in_array( $post->post_type, array( 'post', 'pl_item', 'pl_event' ), true ) ) {
		return pl_single_context( $c, $post );
	}

	$frag = pl_page_fragment( $post->ID );
	if ( $frag ) {
		$page = pl_get_meta_json( $post->ID, '_pl_page' );
		$page = is_array( $page ) ? $page : array();
		foreach ( array( 'body_class', 'theme_color', 'styles', 'scripts', 'inline_style', 'theme_init', 'theme_toggle', 'preload', 'og_type' ) as $k ) {
			if ( isset( $page[ $k ] ) && null !== $page[ $k ] ) {
				$c[ $k ] = $page[ $k ];
			}
		}
		if ( ! empty( $page['ldjson'] ) ) {
			$c['ldjson'][] = $page['ldjson'];
		}
		$c['kind']      = 'structured';
		$c['wp_styles'] = false;
		$c['main']      = pl_fill( $frag['template'], $frag['types'], $frag['values'] );
		return $c;
	}

	// A page written in the WordPress editor.
	$trail = array( array( 'Home', home_url( '/' ) ) );
	foreach ( array_reverse( get_post_ancestors( $post ) ) as $aid ) {
		$trail[] = array( get_the_title( $aid ), get_permalink( $aid ) );
	}
	$trail[] = array( get_the_title( $post ), null );
	if ( ! $c['description'] ) {
		$c['description'] = has_excerpt( $post ) ? wp_strip_all_tags( get_the_excerpt( $post ) ) : '';
	}
	if ( has_post_thumbnail( $post ) ) {
		$c['og_image']     = (string) get_the_post_thumbnail_url( $post, 'large' );
		$c['og_image_own'] = true;
	}
	$c['main'] = pl_prose_main( $trail, '', get_the_title( $post ), pl_post_body( $post ) );
	return $c;
}

/** The post's content with WordPress formatting applied (blocks, embeds, paragraphs). */
function pl_post_body( $post ) {
	if ( post_password_required( $post ) ) {
		return get_the_password_form( $post );
	}
	return apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
}

function pl_context( $key = null ) {
	static $ctx = null;
	if ( null === $ctx ) {
		if ( ! did_action( 'wp' ) ) {
			// Too early to know the page (admin, cron, early hooks): answer with the defaults and do not remember them.
			$early = pl_context_defaults();
			return null === $key ? $early : ( isset( $early[ $key ] ) ? $early[ $key ] : null );
		}
		$ctx = pl_build_context();
		$ctx = pl_seo_fit( $ctx );
	}
	return null === $key ? $ctx : ( isset( $ctx[ $key ] ) ? $ctx[ $key ] : null );
}

/** Search-result lengths: titles to 60 characters, descriptions between 70 and 160. Whole words only. */
function pl_seo_cut( $text, $max ) {
	$len = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
	$sub = function_exists( 'mb_substr' ) ? 'mb_substr' : 'substr';
	$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
	if ( $len( $text ) <= $max ) {
		return $text;
	}
	$cut = $sub( $text, 0, $max - 1 );
	$cut = preg_replace( '/\s+\S*$/u', '', $cut );
	return rtrim( $cut, " ,;:-|\u{2013}\u{2014}" ) . "\u{2026}";
}

function pl_seo_fit( $c ) {
	if ( ! apply_filters( 'prolifics_seo_fit', true ) ) {
		return $c;
	}
	$len = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
	$t   = trim( (string) $c['title'] );
	if ( $len( $t ) > 60 ) {
		$bare = trim( preg_replace( '/\s*[|\-\x{2013}\x{2014}]\s*Prolifics\s*$/u', '', $t ) );
		$t    = $len( $bare . ' | Prolifics' ) <= 60 ? $bare . ' | Prolifics' : pl_seo_cut( $bare, 60 );
	}
	$c['title'] = $t;
	$d          = trim( preg_replace( '/\s+/', ' ', (string) $c['description'] ) );
	if ( '' !== $d && $len( $d ) < 70 ) {
		$more = ' Read more from Prolifics on AI, data and enterprise engineering.';
		$d    = rtrim( $d, '. ' ) . '.' . $more;
	}
	$c['description'] = pl_seo_cut( $d, 160 );
	return $c;
}

/* ------------------------------------------------------------------ head */

add_filter(
	'pre_get_document_title',
	function ( $title ) {
		if ( is_admin() || pl_seo_plugin_active() ) {
			return $title;
		}
		$t = pl_context( 'title' );
		return $t ? $t : $title;
	},
	20
);

add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( pl_context( 'noindex' ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}
);

remove_action( 'wp_head', 'rel_canonical' );

function pl_head() {
	$c = pl_context();
	$a = pl_assets_uri();
	if ( ! pl_seo_plugin_active() ) {
		$title = $c['title'];
		if ( $c['description'] ) {
			echo '<meta name="description" content="' . esc_attr( $c['description'] ) . '">' . "\n";
		}
		if ( $c['canonical'] && ! $c['noindex'] ) {
			echo '<link rel="canonical" href="' . esc_url( $c['canonical'] ) . '">' . "\n";
			echo '<meta property="og:url" content="' . esc_url( $c['canonical'] ) . '">' . "\n";
		}
		echo '<meta property="og:type" content="' . esc_attr( $c['og_type'] ) . '">' . "\n";
		echo '<meta property="og:site_name" content="Prolifics">' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . "\n";
		if ( $c['description'] ) {
			echo '<meta property="og:description" content="' . esc_attr( $c['description'] ) . '">' . "\n";
		}
		echo '<meta property="og:image" content="' . esc_url( $c['og_image'] ) . '">' . "\n";
		if ( ! $c['og_image_own'] ) {
			echo '<meta property="og:image:width" content="1200">' . "\n" . '<meta property="og:image:height" content="630">' . "\n";
		}
		echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
		echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '">' . "\n";
		if ( $c['description'] ) {
			echo '<meta name="twitter:description" content="' . esc_attr( $c['description'] ) . '">' . "\n";
		}
		echo '<meta name="twitter:image" content="' . esc_url( $c['og_image'] ) . '">' . "\n";
	}
	echo '<script>document.documentElement.className+=" js";window.PL_CFG=' . wp_json_encode( pl_page_cfg() ) . '</script>' . "\n";
	$boot = apply_filters( 'prolifics_boot_data', true ) ? pl_boot_data() : array();
	if ( $boot ) {
		echo '<script>window.PL_BOOT=' . wp_json_encode( $boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	echo '<meta name="theme-color" content="' . esc_attr( $c['theme_color'] ) . '">' . "\n";
	if ( ! has_site_icon() ) {
		echo '<link rel="icon" href="' . esc_url( $a . '/favicon.png' ) . '">' . "\n";
	}
	foreach ( (array) $c['preload'] as $p ) {
		echo '<link rel="preload" as="image" fetchpriority="high" href="' . esc_url( str_replace( '{{A}}', $a, $p['href'] ) ) . '"' . ( ! empty( $p['media'] ) ? ' media="' . esc_attr( $p['media'] ) . '"' : '' ) . '>' . "\n";
	}
	foreach ( array( 'inter-latin.woff2', 'inter-tight-latin.woff2' ) as $font ) {
		echo '<link rel="preload" as="font" type="font/woff2" crossorigin href="' . esc_url( $a . '/fonts/' . $font ) . '">' . "\n";
	}
	// Styles are printed inside the page (as the original site did): nothing blocks the first paint.
	$inline = apply_filters( 'prolifics_inline_css', true );
	$styles = (array) $c['styles'];
	$first  = array_shift( $styles );
	if ( $first ) {
		pl_print_style( 'css/' . $first, $inline );
	}
	if ( $c['inline_style'] ) {
		// The light look of the 48 hero: the page script switches this element off for the dark version.
		echo '<style id="lh">' . $c['inline_style'] . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- theme CSS
	}
	foreach ( $styles as $s ) {
		pl_print_style( 'css/' . $s, $inline );
	}
	if ( $c['wp_styles'] ) {
		pl_print_style( 'theme/wp-content.css', $inline );
	}
	pl_print_style( 'theme/a11y.css', $inline );
	if ( $c['theme_init'] ) {
		echo '<script>(function(){var t=null,m=/[?&]theme=(dark|light)(&|$)/.exec(location.search);try{t=localStorage.getItem("pl-theme");if(m){t=m[1];localStorage.setItem("pl-theme",t)}}catch(e){if(m)t=m[1]}if(t==="dark"){document.getElementById("lh").media="not all";document.documentElement.className+=" dk"}})()</script>' . "\n";
	}
	foreach ( (array) $c['ldjson'] as $ld ) {
		$ld = is_string( $ld ) ? json_decode( $ld, true ) : $ld;
		if ( $ld ) {
			$json = (string) wp_json_encode( $ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
			// One domain everywhere: the schema names this site's own address, like the canonical and og:url tags.
			$here = untrailingslashit( home_url() );
			if ( 'https://prolifics.ai' !== $here && apply_filters( 'prolifics_schema_this_domain', true ) ) {
				$json = preg_replace( '~https://(?:www\.)?prolifics\.ai(?=[/"])~', $here, $json );
			}
			echo '<script type="application/ld+json">' . $json . '</script>' . "\n";
		}
	}
}

/** Settings the page scripts read (window.PL_CFG). */
function pl_page_cfg() {
	$cfg = array( 'gtm' => (string) pl_opt( 'gtm_id' ) );
	$hub = preg_replace( '/\D/', '', (string) pl_opt( 'hs_portal_id' ) );
	if ( pl_opt( 'hs_tracking' ) && '' !== $hub ) {
		$cfg['hs'] = array( 'id' => $hub, 'host' => (string) pl_opt( 'hs_track_host' ), 'load' => (bool) pl_opt( 'hs_track_load' ) );
	}
	return $cfg;
}

/** Prints one theme stylesheet, inline (default) or as a link. */
function pl_print_style( $rel, $inline = true ) {
	$file = PROLIFICS_DIR . '/assets/' . $rel;
	$css  = $inline && is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( '' === $css ) {
		echo '<link rel="stylesheet" href="' . esc_url( pl_assets_uri() . '/' . $rel . '?v=' . PROLIFICS_VERSION ) . '">' . "\n";
		return;
	}
	$css = preg_replace( '~/\*.*?\*/~s', '', $css );
	$css = preg_replace( '~\s*\n\s*~', ' ', $css );
	$css = str_replace( array( 'url(../', '</' ), array( 'url(' . pl_assets_uri() . '/', '<\/' ), $css );
	// Stand-in fonts shaped like Inter (assets/theme/a11y.css): text keeps its place when the real fonts arrive.
	$css = str_replace(
		array( '"Inter Tight",Inter,Arial', 'font-family:Inter,' ),
		array( '"Inter Tight","Inter Tight Fallback",Inter,"Inter Fallback",Arial', 'font-family:Inter,"Inter Fallback",' ),
		$css
	);
	echo '<style>' . trim( $css ) . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- theme CSS from the theme folder
}

function pl_footer_scripts() {
	foreach ( (array) pl_context( 'scripts' ) as $s ) {
		// Small page scripts are printed inside the page: no extra request waits behind the HTML (1.0.10).
		$file = PROLIFICS_DIR . '/assets/js/' . $s;
		$max  = (int) apply_filters( 'prolifics_inline_js_bytes', 24000 );
		if ( $max && is_readable( $file ) && filesize( $file ) <= $max ) {
			echo '<script>' . str_ireplace( '</script', '<\\/script', (string) file_get_contents( $file ) ) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions
			continue;
		}
		echo '<script src="' . esc_url( pl_assets_uri() . '/js/' . $s . '?v=' . PROLIFICS_VERSION ) . '"></script>' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources
	}
}

// Structured pages carry their own complete styles: WordPress block styles would only add weight and risk.
add_action(
	'wp',
	function () {
		if ( is_admin() || pl_context( 'wp_styles' ) ) {
			return;
		}
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_global_styles' );
		remove_action( 'wp_footer', 'wp_enqueue_global_styles', 1 );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_classic_theme_styles' );
		add_filter( 'wp_img_tag_add_auto_sizes', '__return_false' );
		add_action(
			'wp_enqueue_scripts',
			function () {
				foreach ( array( 'wp-block-library', 'wp-block-library-theme', 'global-styles', 'classic-theme-styles', 'core-block-supports', 'wp-img-auto-sizes-contain' ) as $h ) {
					wp_dequeue_style( $h );
					wp_deregister_style( $h );
				}
			},
			100
		);
	},
	20
);
add_filter( 'should_load_separate_core_block_assets', '__return_true' );
remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
remove_action( 'template_redirect', 'rest_output_link_header', 11 );
remove_action( 'wp_head', 'wp_resource_hints', 2 );
