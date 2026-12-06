<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
pl_head();
wp_head();
?>
</head>
<body class="<?php echo esc_attr( pl_context( 'body_class' ) ); ?>">
<?php
wp_body_open();
echo pl_chrome_top(); // phpcs:ignore WordPress.Security.EscapeOutput
