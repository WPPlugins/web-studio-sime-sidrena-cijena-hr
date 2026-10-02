<?php
/**
 * Template for the public Sidrena cijena HR digital price-list page.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( wp_is_block_theme() ) {
	// Render before wp_head() so template-part blocks can enqueue their assets.
	$schr_header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
	$schr_footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
	?>
	<!DOCTYPE html>
	<html <?php language_attributes(); ?>>
	<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>" />
		<meta name="viewport" content="width=device-width, initial-scale=1" />
		<?php wp_head(); ?>
	</head>
	<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
	<div class="wp-site-blocks">
		<?php echo $schr_header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress-rendered template-part markup. ?>
		<main id="primary" class="schr-public-page-main">
			<?php echo SCHR_Public_Catalog::content_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Catalogue escapes its own output. ?>
		</main>
		<?php echo $schr_footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress-rendered template-part markup. ?>
	</div>
	<?php wp_footer(); ?>
	</body>
	</html>
	<?php
	return;
}

get_header();
?>
<main id="primary" class="schr-public-page-main">
	<?php echo SCHR_Public_Catalog::content_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</main>
<?php
get_footer();
