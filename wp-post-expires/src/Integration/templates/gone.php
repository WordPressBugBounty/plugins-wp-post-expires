<?php
/**
 * Page shown with the "410 Gone" status.
 *
 * Copy a file named `410.php` into the theme to replace it.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Filters the sentence shown on the "410 Gone" page.
 *
 * @param string $message Message.
 */
$wppe_message = (string) apply_filters( 'wppe_gone_message', __( 'Sorry, this content is no longer available.', 'wp-post-expires' ) );

$wppe_blocks = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();

if ( $wppe_blocks ) {
	// Rendered before wp_head() so that their styles are enqueued.
	$wppe_header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
	$wppe_footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
	?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'wppe-gone-page' ); ?>>
	<?php wp_body_open(); ?>
<div class="wp-site-blocks">
	<?php
	echo $wppe_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks of the theme.
} else {
	get_header();
}
?>
<main class="wppe-gone" style="max-width:40rem;margin:4rem auto;padding:0 1.5rem;text-align:center;">
	<h1><?php esc_html_e( 'Content no longer available', 'wp-post-expires' ); ?></h1>
	<p><?php echo esc_html( $wppe_message ); ?></p>
	<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Back to the home page', 'wp-post-expires' ); ?></a></p>
</main>
<?php
if ( $wppe_blocks ) {
	echo $wppe_footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks of the theme.
	?>
</div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
} else {
	get_footer();
}
