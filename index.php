<?php
/**
 * Every address is rendered here: inc/render.php works out what the page is (pl_context) before any output.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
get_header();
echo pl_context( 'main' ); // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped in inc/render.php and inc/single.php
get_footer();
