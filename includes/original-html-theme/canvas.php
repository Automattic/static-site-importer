<?php
/**
 * One page of the design.
 *
 * @package ImportedDesign
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'IMPORTED_DESIGN_CANVAS', true );
the_post();
$imported_design_frame = imported_design_frame();
$imported_design_body  = strtr( imported_design_body( get_post() ), array_flip( IMPORTED_DESIGN_BRACKETS ) );
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- The design's own HTML, from this theme's files and the page's blocks.
?>
<!doctype html>
<html<?php echo imported_design_attributes( $imported_design_frame['html'] ); ?>>
<head><meta charset="<?php bloginfo( 'charset' ); ?>"><meta name="viewport" content="<?php echo esc_attr( $imported_design_frame['viewport'] ); ?>"><?php wp_head(); ?></head>
<body<?php echo imported_design_attributes( $imported_design_frame['body'] ); ?>><?php wp_body_open(); ?><?php echo $imported_design_body; ?><?php wp_footer(); ?></body>
</html>
