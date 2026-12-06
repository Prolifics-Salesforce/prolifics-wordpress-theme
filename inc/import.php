<?php
/**
 * Setup: creates the site's pages from the data shipped with the theme (data/pages/*.json), the four article
 * categories, and the settings the addresses rely on. Safe to run again: pages that already exist are left alone
 * unless "replace" is ticked.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'after_switch_theme',
	function () {
		if ( ! get_option( 'pl_setup_done' ) ) {
			update_option( 'pl_setup_notice', 1, false );
		}
	}
);

add_action(
	'admin_notices',
	function () {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( get_option( 'pl_setup_done' ) || ! current_user_can( 'manage_options' ) || ( $screen && 'appearance_page_prolifics-setup' === $screen->id ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>Prolifics theme:</strong> the site&rsquo;s pages have not been created yet. <a class="button button-primary" style="margin-left:8px" href="' . esc_url( admin_url( 'themes.php?page=prolifics-setup' ) ) . '">Finish setup</a></p></div>';
	}
);

add_action(
	'admin_menu',
	function () {
		add_theme_page( 'Site setup', 'Site Setup', 'manage_options', 'prolifics-setup', 'pl_setup_page' );
	}
);

/** Creates or updates one page from its data file. Returns added|updated|kept|error. */
function pl_import_page( $entry, $replace ) {
	$data = pl_json_file( 'pages/' . $entry['key'] );
	if ( ! is_array( $data ) || empty( $data['template'] ) ) {
		return 'error';
	}
	$path     = $entry['path'];
	$slug     = '' === $path ? 'home' : basename( $path );
	$parent   = 0;
	$existing = get_page_by_path( '' === $path ? 'home' : $path, OBJECT, 'page' );
	if ( false !== strpos( $path, '/' ) ) {
		$up = get_page_by_path( dirname( $path ), OBJECT, 'page' );
		if ( ! $up ) {
			return 'error';
		}
		$parent = $up->ID;
	}
	// A published page already at this address is kept. An unpublished leftover (WordPress ships a draft
	// "Privacy Policy") is taken over.
	if ( $existing && ! $replace && ( pl_is_structured( $existing->ID ) || 'publish' === $existing->post_status ) ) {
		return 'kept';
	}
	list( $types, $values ) = pl_split_fields( $data['fields'] );
	$schema = array();
	foreach ( $data['fields'] as $f ) {
		$schema[] = array( $f['id'], $f['type'], $f['label'], $f['group'] );
	}
	$frag = array( 'schema' => $schema, 'values' => $values );
	$post = array(
		'post_type'      => 'page',
		'post_status'    => 'publish',
		'post_title'     => $data['title'],
		'post_name'      => $slug,
		'post_parent'    => $parent,
		'post_content'   => pl_plain_text( $frag ),
		'comment_status' => 'closed',
		'ping_status'    => 'closed',
	);
	if ( $existing ) {
		$post['ID'] = $existing->ID;
	}
	$id = wp_insert_post( wp_slash( $post ), true );
	if ( is_wp_error( $id ) || ! $id ) {
		return 'error';
	}
	update_post_meta( $id, '_pl_template', wp_slash( $data['template'] ) );
	pl_set_meta_json( $id, '_pl_schema', $schema );
	pl_set_meta_json( $id, '_pl_values', (object) $values );
	$page = array();
	foreach ( array( 'body_class', 'theme_color', 'styles', 'scripts', 'inline_style', 'theme_init', 'theme_toggle', 'preload', 'og_type', 'ldjson' ) as $k ) {
		$page[ $k ] = isset( $data[ $k ] ) ? $data[ $k ] : null;
	}
	pl_set_meta_json( $id, '_pl_page', $page );
	update_post_meta( $id, '_pl_key', $entry['key'] );
	update_post_meta( $id, '_pl_seo_title', wp_slash( (string) $data['seo_title'] ) );
	update_post_meta( $id, '_pl_seo_desc', wp_slash( (string) $data['description'] ) );
	update_post_meta( $id, '_pl_noindex', ( ! empty( $data['noindex'] ) || 'thank-you' === $path ) ? '1' : '' );
	return $existing ? 'updated' : 'added';
}

function pl_run_setup( $replace = false, $addresses = true ) {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore
	}
	$manifest = pl_json_file( 'manifest' );
	$report   = array( 'added' => 0, 'updated' => 0, 'kept' => 0, 'error' => array(), 'notes' => array() );
	wp_defer_term_counting( true );
	foreach ( (array) $manifest['pages'] as $entry ) {   // parents come first in the manifest
		$r = pl_import_page( $entry, $replace );
		if ( 'error' === $r ) {
			$report['error'][] = '/' . $entry['path'];
		} else {
			$report[ $r ]++;
		}
	}
	wp_defer_term_counting( false );

	$home = get_page_by_path( 'home', OBJECT, 'page' );
	if ( $home ) {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home->ID );
		update_option( 'page_for_posts', 0 );
	}
	pl_ensure_categories();
	$blog = get_term_by( 'slug', 'blog', 'category' );
	if ( $blog ) {
		update_option( 'default_category', (int) $blog->term_id );
	}
	if ( $addresses ) {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%' );
		flush_rewrite_rules();
		$report['notes'][] = 'Addresses are set to the clean form used by the previous site (for example /services/salesforce, no trailing slash).';
	} elseif ( ! get_option( 'permalink_structure' ) ) {
		$report['notes'][] = 'Permalinks are still set to "Plain": choose "Post name" under Settings > Permalinks or the pages will not open at their addresses.';
	}
	$hello = get_post( 1 );
	if ( $hello && 'post' === $hello->post_type && 'publish' === $hello->post_status && 'hello-world' === $hello->post_name ) {
		$report['notes'][] = 'The WordPress sample post "Hello world!" is still published and shows in the Resources library. Delete it under Articles.';
	}
	$sample = get_page_by_path( 'sample-page', OBJECT, 'page' );
	if ( $sample && 'publish' === $sample->post_status ) {
		$report['notes'][] = 'The WordPress "Sample Page" is still published. Delete it under Pages.';
	}
	update_option( 'pl_setup_done', time(), false );
	delete_option( 'pl_setup_notice' );
	pl_library_flush();
	return $report;
}

add_action(
	'admin_post_pl_setup',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to run setup.' );
		}
		check_admin_referer( 'pl_setup' );
		$report = pl_run_setup( ! empty( $_POST['pl_replace'] ), ! empty( $_POST['pl_addresses'] ) );
		set_transient( 'pl_setup_report_' . get_current_user_id(), $report, 300 );
		wp_safe_redirect( admin_url( 'themes.php?page=prolifics-setup&done=1' ) );
		exit;
	}
);

function pl_setup_page() {
	$manifest = pl_json_file( 'manifest' );
	$total    = isset( $manifest['pages'] ) ? count( $manifest['pages'] ) : 0;
	$report   = get_transient( 'pl_setup_report_' . get_current_user_id() );
	$done     = get_option( 'pl_setup_done' );
	?>
	<div class="wrap">
	<h1>Site setup</h1>
	<?php if ( ! empty( $_GET['done'] ) && is_array( $report ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
		<div class="notice <?php echo $report['error'] ? 'notice-warning' : 'notice-success'; ?>"><p><strong>Setup finished.</strong>
			<?php echo (int) $report['added']; ?> pages created, <?php echo (int) $report['updated']; ?> replaced, <?php echo (int) $report['kept']; ?> already there and left as they were.</p>
			<?php if ( $report['error'] ) : ?>
				<p>These pages could not be created: <?php echo esc_html( implode( ', ', $report['error'] ) ); ?></p>
			<?php endif; ?>
			<?php foreach ( $report['notes'] as $note ) : ?>
				<p><?php echo esc_html( $note ); ?></p>
			<?php endforeach; ?>
			<p><a class="button" href="<?php echo esc_url( home_url( '/' ) ); ?>">View the site</a> <a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=page' ) ); ?>">Edit pages</a> <a class="button" href="<?php echo esc_url( admin_url( 'options-general.php?page=prolifics-hubspot' ) ); ?>">Connect HubSpot</a></p>
		</div>
	<?php endif; ?>
	<p style="max-width:780px">This creates the <?php echo (int) $total; ?> pages of the Prolifics site (home, services, industries, about, legal and the rest) with their text, links and images, sets the home page, and adds the article categories Blog, News, Case Study and Planning Guide.
	<?php echo $done ? 'Setup last ran ' . esc_html( human_time_diff( (int) $done, time() ) ) . ' ago.' : ''; ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="pl_setup">
		<?php wp_nonce_field( 'pl_setup' ); ?>
		<p><label><input type="checkbox" name="pl_addresses" value="1" checked> Use the same page addresses as the previous site (sets Permalinks to &ldquo;Post name&rdquo; without a trailing slash)</label></p>
		<p><label><input type="checkbox" name="pl_replace" value="1"> Replace pages that already exist with the original version <strong>(discards edits made to those pages in WordPress)</strong></label></p>
		<p class="submit"><button class="button button-primary button-hero"><?php echo $done ? 'Run setup again' : 'Create the site pages'; ?></button></p>
	</form>
	<h2>After setup</h2>
	<ol style="max-width:780px">
		<li><strong>Pages</strong>: open any page and change its words, links and pictures in plain boxes. Use <em>Duplicate</em> in the page list to start a new page from an existing layout, or <em>Add New</em> for a simple page written in the normal editor.</li>
		<li><strong>Articles</strong>, <strong>One Pagers &amp; Videos</strong> and <strong>Events</strong>: publish here and they appear on the site straight away.</li>
		<li><strong>Appearance &rarr; Header &amp; Footer</strong>: menu labels, links and footer text.</li>
		<li><strong>Settings &rarr; HubSpot</strong>: connect HubSpot so its blog posts and events also appear on the site, and so enquiry forms reach HubSpot.</li>
	</ol>
	</div>
	<?php
}
