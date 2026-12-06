<?php
/**
 * Editing without code. A structured page (and the shared header, mobile menu and footer) is a fixed layout with
 * numbered slots; this file shows those slots in WordPress admin as plain text boxes, link boxes and image pickers,
 * grouped by page section, and saves what was changed.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pl_is_structured( $post_id ) {
	return $post_id && '' !== (string) get_post_meta( $post_id, '_pl_template', true );
}

/** Formatting allowed inside a "text with formatting" field. */
function pl_inline_tags() {
	return array(
		'a'      => array( 'href' => true, 'target' => true, 'rel' => true, 'title' => true ),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'u'      => array(),
		'br'     => array(),
		'sup'    => array(),
		'sub'    => array(),
	);
}

function pl_editor_sanitize( $type, $v ) {
	$v = wp_check_invalid_utf8( (string) $v );
	if ( 'html' === $type ) {
		return trim( wp_kses( $v, pl_inline_tags(), array( 'http', 'https', 'mailto', 'tel' ) ) );
	}
	if ( 'text' === $type ) {
		return trim( preg_replace( '/\s+/u', ' ', $v ) );   // shown as text: tags typed here appear as typed, never run
	}
	// url, image
	$v = trim( $v );
	if ( '' === $v || preg_match( '~^\{\{A\}\}/[A-Za-z0-9_./ -]+$~', $v ) ) {
		return $v;
	}
	$uri = pl_assets_uri();
	if ( 0 === strpos( $v, $uri . '/' ) ) {
		return '{{A}}' . substr( $v, strlen( $uri ) );   // a theme image stays portable
	}
	if ( ! preg_match( '~^(https?:|mailto:|tel:|/|#|\?)~i', $v ) ) {
		// "example.com/page" is another site; "contact" or "services/sap" is a page on this one
		$v = preg_match( '~^[a-z0-9-]+(\.[a-z0-9-]+)+(/|$|\?|#)~i', $v ) ? 'https://' . $v : '/' . $v;
	}
	return esc_url_raw( $v, array( 'http', 'https', 'mailto', 'tel' ) );
}

/** Reads the changed fields sent by the editor script: { id: value }, cleaned by field type. */
function pl_editor_changes( $types ) {
	// phpcs:disable WordPress.Security.NonceVerification -- the callers verify the nonce
	if ( empty( $_POST['pl_fields_json'] ) ) {
		return array();
	}
	$in = json_decode( (string) wp_unslash( $_POST['pl_fields_json'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	// phpcs:enable
	$out = array();
	foreach ( is_array( $in ) ? $in : array() as $id => $v ) {
		$id = (string) $id;
		if ( isset( $types[ $id ] ) && is_scalar( $v ) ) {
			$out[ $id ] = pl_editor_sanitize( $types[ $id ], $v );
		}
	}
	return $out;
}

/** The page's words as plain text, for WordPress search and SEO tools (the page itself is rendered from the template). */
function pl_plain_text( $frag ) {
	$out = array();
	foreach ( $frag['schema'] as $row ) {
		$id = (string) $row[0];
		if ( in_array( $row[1], array( 'text', 'html' ), true ) && isset( $frag['values'][ $id ] ) && 'Image description (for screen readers)' !== $row[2] ) {
			$t = trim( wp_strip_all_tags( $frag['values'][ $id ] ) );
			if ( strlen( $t ) > 20 ) {
				$out[] = $t;
			}
		}
	}
	return implode( "\n\n", array_unique( $out ) );
}

function pl_editor_assets() {
	wp_enqueue_media();
	wp_enqueue_style( 'pl-editor', pl_assets_uri() . '/admin/editor.css', array(), PROLIFICS_VERSION );
	wp_enqueue_script( 'pl-editor', pl_assets_uri() . '/admin/editor.js', array(), PROLIFICS_VERSION, true );
}

function pl_editor_markup( $frag ) {
	$data = array( 'schema' => $frag['schema'], 'values' => (object) $frag['values'], 'assets' => pl_assets_uri() );
	?>
	<div class="pl-editor" id="pl-editor">
		<div class="pl-ed-bar">
			<input type="search" id="pl-ed-search" placeholder="Find the words you want to change" aria-label="Find text">
			<button type="button" class="button" id="pl-ed-all">Open all sections</button>
			<span class="pl-ed-count" id="pl-ed-count" aria-live="polite"></span>
		</div>
		<p class="description">Change the words, links and pictures below, then press <strong>Update</strong>. The layout and design stay as they are. Sections are listed in the order they appear on the page.</p>
		<div id="pl-ed-groups"></div>
		<input type="hidden" name="pl_fields_json" id="pl-fields-json" value="">
		<script type="application/json" id="pl-ed-data"><?php echo wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
	</div>
	<?php
}

/* ------------------------------------------------------------------ pages */

add_filter(
	'use_block_editor_for_post',
	function ( $use, $post ) {
		return $post && pl_is_structured( $post->ID ) ? false : $use;
	},
	20,
	2
);

add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			$post = get_post();
			if ( $post && pl_is_structured( $post->ID ) ) {
				pl_editor_assets();
			}
		}
	}
);

add_action(
	'edit_form_after_title',
	function ( $post ) {
		if ( ! pl_is_structured( $post->ID ) ) {
			return;
		}
		$frag = pl_page_fragment( $post->ID );
		wp_nonce_field( 'pl_fields_' . $post->ID, 'pl_fields_nonce' );
		echo '<style>#postdivrich,#wp-content-editor-tools,#post-status-info{display:none}</style>';
		echo '<h2 class="pl-ed-title">Page content</h2>';
		pl_editor_markup( $frag );
	}
);

/** Works out the page's merged values once per save; used for both the searchable text and the stored values. */
function pl_editor_page_merge( $post_id ) {
	static $done = array();
	if ( array_key_exists( $post_id, $done ) ) {
		return $done[ $post_id ];
	}
	$done[ $post_id ] = null;
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( ! $post_id || empty( $_POST['pl_fields_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['pl_fields_nonce'] ) ), 'pl_fields_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return null;
	}
	$frag = pl_page_fragment( $post_id );
	if ( ! $frag ) {
		return null;
	}
	$changes = pl_editor_changes( $frag['types'] );
	foreach ( $changes as $id => $v ) {
		$frag['values'][ $id ] = $v;
	}
	$frag['changed']  = count( $changes );
	$done[ $post_id ] = $frag;
	return $frag;
}

add_filter(
	'wp_insert_post_data',
	function ( $data, $postarr ) {
		$id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( 'page' !== $data['post_type'] || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return $data;
		}
		$frag = pl_editor_page_merge( $id );
		if ( $frag ) {
			$data['post_content'] = wp_slash( pl_plain_text( $frag ) );
		}
		return $data;
	},
	20,
	2
);

add_action(
	'save_post_page',
	function ( $post_id ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$frag = pl_editor_page_merge( $post_id );
		if ( $frag && $frag['changed'] ) {
			pl_set_meta_json( $post_id, '_pl_values', (object) $frag['values'] );
		}
	}
);

add_filter(
	'display_post_states',
	function ( $states, $post ) {
		if ( 'page' === $post->post_type && pl_is_structured( $post->ID ) ) {
			$states['pl'] = 'Designed page';
		}
		return $states;
	},
	10,
	2
);

/* ------------------------------------------------------------------ duplicate a page (to start a new one from an existing layout) */

add_filter(
	'page_row_actions',
	function ( $actions, $post ) {
		if ( current_user_can( 'edit_pages' ) && pl_is_structured( $post->ID ) ) {
			$url                     = wp_nonce_url( admin_url( 'admin-post.php?action=pl_duplicate&post=' . $post->ID ), 'pl_duplicate_' . $post->ID );
			$actions['pl_duplicate'] = '<a href="' . esc_url( $url ) . '" title="Make a new draft page with this layout">Duplicate</a>';
		}
		return $actions;
	},
	10,
	2
);

add_action(
	'admin_post_pl_duplicate',
	function () {
		$id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		check_admin_referer( 'pl_duplicate_' . $id );
		$src = get_post( $id );
		if ( ! $src || 'page' !== $src->post_type || ! current_user_can( 'edit_pages' ) ) {
			wp_die( 'This page cannot be duplicated.' );
		}
		$new = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $src->post_title . ' (copy)',
					'post_parent'  => $src->post_parent,
					'post_content' => $src->post_content,
					'post_excerpt' => $src->post_excerpt,
				)
			)
		);
		if ( $new && ! is_wp_error( $new ) ) {
			foreach ( array( '_pl_template', '_pl_schema', '_pl_values', '_pl_page', '_pl_seo_desc' ) as $k ) {
				$v = get_post_meta( $id, $k, true );
				if ( '' !== $v ) {
					update_post_meta( $new, $k, wp_slash( $v ) );
				}
			}
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $new ) );
			exit;
		}
		wp_die( 'The copy could not be created.' );
	}
);

/* ------------------------------------------------------------------ search engine box (only when no SEO plugin handles it) */

add_action(
	'add_meta_boxes',
	function () {
		if ( pl_seo_plugin_active() ) {
			return;
		}
		add_meta_box(
			'pl-seo',
			'Search engines and sharing',
			function ( $post ) {
				wp_nonce_field( 'pl_seo_' . $post->ID, 'pl_seo_nonce' );
				$t = (string) get_post_meta( $post->ID, '_pl_seo_title', true );
				$d = (string) get_post_meta( $post->ID, '_pl_seo_desc', true );
				$n = '1' === (string) get_post_meta( $post->ID, '_pl_noindex', true );
				echo '<p><label for="pl_seo_title"><strong>Title in search results and browser tab</strong></label><br><input type="text" class="widefat" id="pl_seo_title" name="pl_seo_title" value="' . esc_attr( $t ) . '" placeholder="' . esc_attr( get_the_title( $post ) . ' | Prolifics' ) . '"></p>';
				echo '<p><label for="pl_seo_desc"><strong>Description</strong> (about 150 characters)</label><br><textarea class="widefat" rows="3" id="pl_seo_desc" name="pl_seo_desc">' . esc_textarea( $d ) . '</textarea></p>';
				echo '<p><label><input type="checkbox" name="pl_noindex" value="1" ' . checked( $n, true, false ) . '> Hide this page from search engines</label></p>';
			},
			array( 'page', 'post', 'pl_item', 'pl_event' ),
			'normal',
			'low'
		);
	}
);

add_action(
	'save_post',
	function ( $post_id ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( empty( $_POST['pl_seo_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['pl_seo_nonce'] ) ), 'pl_seo_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, '_pl_seo_title', wp_slash( isset( $_POST['pl_seo_title'] ) ? sanitize_text_field( wp_unslash( $_POST['pl_seo_title'] ) ) : '' ) );
		update_post_meta( $post_id, '_pl_seo_desc', wp_slash( isset( $_POST['pl_seo_desc'] ) ? sanitize_textarea_field( wp_unslash( $_POST['pl_seo_desc'] ) ) : '' ) );
		update_post_meta( $post_id, '_pl_noindex', empty( $_POST['pl_noindex'] ) ? '' : '1' );
	}
);

/* ------------------------------------------------------------------ header, menus and footer text */

add_action(
	'admin_menu',
	function () {
		$hook = add_theme_page( 'Header and footer', 'Header & Footer', 'edit_theme_options', 'prolifics-chrome', 'pl_chrome_page' );
		add_action( 'load-' . $hook, 'pl_editor_assets' );
	}
);

add_action(
	'admin_post_pl_chrome_save',
	function () {
		$part = isset( $_POST['pl_part'] ) ? sanitize_key( $_POST['pl_part'] ) : '';
		if ( ! current_user_can( 'edit_theme_options' ) || ! isset( pl_chrome_parts()[ $part ] ) ) {
			wp_die( 'You do not have permission to change this.' );
		}
		check_admin_referer( 'pl_chrome_' . $part );
		if ( ! empty( $_POST['pl_restore'] ) ) {
			delete_option( 'pl_chrome_' . $part );
		} else {
			$frag    = pl_chrome_fragment( $part );
			$saved   = json_decode( (string) get_option( 'pl_chrome_' . $part, '{}' ), true );
			$saved   = is_array( $saved ) ? $saved : array();
			$changes = pl_editor_changes( $frag['types'] );
			update_option( 'pl_chrome_' . $part, pl_json( (object) array_replace( $saved, $changes ) ), true );
		}
		wp_safe_redirect( admin_url( 'themes.php?page=prolifics-chrome&part=' . $part . '&saved=1' ) );
		exit;
	}
);

function pl_chrome_page() {
	$parts = pl_chrome_parts();
	$part  = isset( $_GET['part'] ) && isset( $parts[ sanitize_key( $_GET['part'] ) ] ) ? sanitize_key( $_GET['part'] ) : 'header'; // phpcs:ignore WordPress.Security.NonceVerification
	$frag  = pl_chrome_fragment( $part );
	?>
	<div class="wrap">
	<h1>Header and footer</h1>
	<p style="max-width:820px">These parts appear on every page. The desktop menus and the mobile menu are separate lists: when you rename or re-link a menu item, change it in both.</p>
	<?php if ( ! empty( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
		<div class="notice notice-success is-dismissible"><p>Saved.</p></div>
	<?php endif; ?>
	<h2 class="nav-tab-wrapper">
	<?php foreach ( $parts as $key => $label ) : ?>
		<a class="nav-tab <?php echo $key === $part ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'themes.php?page=prolifics-chrome&part=' . $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
	<?php endforeach; ?>
	</h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:980px;margin-top:16px">
		<input type="hidden" name="action" value="pl_chrome_save">
		<input type="hidden" name="pl_part" value="<?php echo esc_attr( $part ); ?>">
		<?php
		wp_nonce_field( 'pl_chrome_' . $part );
		if ( $frag ) {
			pl_editor_markup( $frag );
		}
		?>
		<p class="submit">
			<button class="button button-primary">Save <?php echo esc_html( strtolower( $parts[ $part ] ) ); ?></button>
			<button class="button" name="pl_restore" value="1" onclick="return confirm('Put back the original text, links and images for this part?');">Restore the original</button>
		</p>
	</form>
	</div>
	<?php
}
