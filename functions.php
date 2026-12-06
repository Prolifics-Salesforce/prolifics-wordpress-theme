<?php
/**
 * Prolifics theme.
 *
 * inc/core.php      settings, small helpers, post types, addresses, redirects
 * inc/render.php    turns stored page templates and fields into HTML; head and chrome output
 * inc/library.php   resources and events: one list from WordPress and HubSpot content, JSON for the page scripts
 * inc/single.php    article, item and event pages
 * inc/hubspot.php   HubSpot connection: settings screen, reading (sync) and the connection test
 * inc/hubspot-sync.php  two-way sync: pulls HubSpot content in, pushes WordPress changes out
 * inc/lead.php      lead form endpoint: writes submissions to HubSpot
 * inc/editor.php    the page content editor in WordPress admin, header and footer text
 * inc/admin.php     item and event details, source column, notices
 * inc/import.php    setup screen: imports the site's pages
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
define( 'PROLIFICS_VERSION', '1.0.15' );
define( 'PROLIFICS_DIR', get_template_directory() );

foreach ( array( 'core', 'render', 'library', 'single', 'hubspot', 'hubspot-sync', 'lead', 'editor', 'admin', 'import', 'polish', 'harden' ) as $pl_file ) {
	require PROLIFICS_DIR . '/inc/' . $pl_file . '.php';
}
