<?php
/** Native serialized consent markup, using real WordPress formatting. */
// phpcs:ignoreFile -- Validation input must be emitted as raw serialized blocks.
$wp_root = require dirname( __DIR__ ) . '/wordpress-core-root.php';
define( 'ABSPATH', $wp_root . '/' );
define( 'WPINC', 'wp-includes' );
require ABSPATH . WPINC . '/plugin.php';
add_filter( 'pre_option_blog_charset', static fn() => 'UTF-8' );
// Route link rewriting reads the accepted date archive routes; this import has none.
add_filter( 'pre_option_static_site_importer_date_archive_routes', static fn() => array() );
require ABSPATH . WPINC . '/compat.php';
require ABSPATH . WPINC . '/utf8.php';
require ABSPATH . WPINC . '/formatting.php';
require ABSPATH . WPINC . '/functions.php';
require ABSPATH . WPINC . '/kses.php';
require_once dirname( __DIR__, 3 ) . '/includes/integrations/jetpack/module.php';
$bytes = file_get_contents( __DIR__ . ( in_array( $argv[1] ?? '', array( 'card', 'controls', 'capped' ), true ) ? '/' . $argv[1] . '.json' : ( isset( $argv[1] ) ? '/presentation.json' : '/consent-banner.json' ) ) );
$artifact = array( 'files' => array( array( 'path' => 'website/consent-banner.json', 'content_base64' => base64_encode( $bytes ) ), array( 'path' => 'website/index.html', 'content' => '<h1>Example</h1>' ) ) );
$args = array();
Static_Site_Importer_Consent_Banner::extract( $artifact, $args );
if ( count( $artifact['files'] ) !== 1 || ! isset( $args['consent_banner'] ) ) {
	fwrite( STDERR, 'Consent evidence must be extracted before compile.' );
	exit( 1 );
}
if ( 'policy-link' === ( $argv[1] ?? '' ) ) {
	require dirname( __DIR__, 3 ) . '/includes/class-static-site-importer-site-plan-persistence.php';
	require ABSPATH . WPINC . '/http.php';
	function get_permalink( $id ) {
		return 'https://local.example/imported-privacy/';
	}
	$fact = json_decode( $argv[2], true );
	$state = array(
		'args' => array( 'consent_banner' => $fact, 'artifact_provenance' => array( 'source_url' => 'https://www.jccollaborative.com/' ) ),
		'ordered_pages' => array( array( 'source_path' => 'privacy.html', 'route' => array( 'path' => '/privacy' ), 'skip_materialization' => true ) ),
		'source_ids' => array( 'privacy.html' => 149 ),
	);
	Static_Site_Importer_Site_Plan_Persistence::rewrite_materialized_route_links( $state );
	echo $state['resolved']['consent_banner_markup'];
} elseif ( 'materialize' === ( $argv[1] ?? '' ) ) {
	final class WP_Block_Type_Registry {
		public static function get_instance(): self {
			return new self();
		}
		public function is_registered( string $name ): bool {
			return 'jetpack/cookie-consent' === $name;
		}
	}
	final class Static_Site_Importer_Persistence_Journal {
		public static function journal_option( array &$state, string $name ): void {}
	}
	final class Static_Site_Importer_Site_Plan_Persistence {
		public static function write_option( string $name, $value ): bool {
			$GLOBALS['ssi_written_option'] = $value;
			return true;
		}
	}
	$fact      = json_decode( $argv[2], true );
	$theme_dir = sys_get_temp_dir() . '/ssi-consent-' . getmypid();
	mkdir( $theme_dir );
	file_put_contents( $theme_dir . '/functions.php', "<?php\n" . ( 'withheld' === ( $argv[3] ?? '' ) ? '' : Static_Site_Importer_Jetpack_Consent_Banner::bootstrap( '', $fact ) ) );
	$state = array( 'args' => array( 'consent_banner' => $fact ), 'theme_dir' => $theme_dir );
	echo json_encode( Static_Site_Importer_Jetpack_Consent_Banner::materialize( $state ) + array( 'markup' => $GLOBALS['ssi_written_option'] ) );
	unlink( $theme_dir . '/functions.php' );
	rmdir( $theme_dir );
} elseif ( 'link-color' === ( $argv[1] ?? '' ) ) {
	$fact = $args['consent_banner'];
	$fact['colors']['link'] = $argv[2];
	echo Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact );
} elseif ( 'kses' === ( $argv[1] ?? '' ) ) {
	// Jetpack renders cookie_consent_template through KSES, which filters style attributes with safecss_filter_attr().
	$fact = $args['consent_banner'];
	$fact['colors'] = array( 'background' => 'rgb(26, 31, 36)', 'text' => 'rgba(255, 252, 248, 0.78)', 'button_background' => 'rgb(196, 92, 38)', 'button_text' => 'rgb(26, 31, 36)' );
	$fact['presentation']['button']['border_color'] = 'rgb(196, 92, 38)';
	$markup = Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact );
	echo $markup . "\n---\n" . preg_replace_callback( '/ style="([^"]*)"/', static fn( $m ) => ' style="' . safecss_filter_attr( html_entity_decode( $m[1] ) ) . '"', $markup );
} elseif ( 'legacy-markup' === ( $argv[1] ?? '' ) ) {
	$fact = $args['consent_banner'];
	foreach ( array( 'border_width', 'border_style', 'border_color' ) as $key ) {
		unset( $fact['presentation']['button'][ $key ] );
	}
	foreach ( $fact['presentation']['layout'] as &$entry ) {
		unset( $entry['text_margin'] );
	}
	echo Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact );
} elseif ( 'gap' === ( $argv[1] ?? '' ) ) {
	$fact = $args['consent_banner'];
	$fact['presentation'] = array( 'gap' => json_decode( $argv[2], true ) );
	echo Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact ) . Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact );
} elseif ( 'card' === ( $argv[1] ?? '' ) ) {
	echo Static_Site_Importer_Jetpack_Consent_Banner::markup( $args['consent_banner'] ) . "\n---\n" . Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $args['consent_banner'] );
} elseif ( in_array( $argv[1] ?? '', array( 'controls', 'capped' ), true ) ) {
	$fact = $args['consent_banner'];
	echo implode( "\n---\n", array( Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact ), Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact ), "<?php\n" . Static_Site_Importer_Jetpack_Consent_Banner::bootstrap( '', $fact ) ) );
} elseif ( 'modal' === ( $argv[1] ?? '' ) ) {
	// A card resting mid-viewport: no edge offset, centered, width not recorded.
	$fact             = $args['consent_banner'];
	$fact['position'] = 'center';
	unset( $fact['presentation']['edge_offset'] );
	$fact['presentation']['layout'] = array( array( 'direction' => 'column', 'align_items' => 'center', 'border_radius' => '40px', 'span' => 'inset', 'inline' => 'center' ) );
	echo Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact );
} elseif ( 'centered-inset' === ( $argv[1] ?? '' ) ) {
	// A centred panel inset by equal side gaps (`left:20px; right:20px`, 12px at or below 900px) whose width follows the viewport, then a fixed-width centred card.
	$fact = $args['consent_banner'];
	$fact['presentation']['layout'] = array(
		array( 'max_width' => 900, 'direction' => 'column', 'span' => 'inset', 'inline' => 'center', 'inline_offset' => 12 ),
		array( 'min_width' => 901, 'max_width' => 1199, 'direction' => 'row', 'span' => 'inset', 'inline' => 'center', 'inline_offset' => 20 ),
		array( 'min_width' => 1200, 'direction' => 'row', 'span' => 'inset', 'inline' => 'center', 'width' => 1100, 'inline_offset' => 50 ),
	);
	echo Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact );
} elseif ( 'css' === ( $argv[1] ?? '' ) ) {
	echo Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $args['consent_banner'] );
} elseif ( 'top' === ( $argv[1] ?? '' ) ) {
	$fact = $args['consent_banner'];
	$fact['position'] = 'top';
	echo Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact );
} elseif ( 'legacy' === ( $argv[1] ?? '' ) ) {
	$fact = $args['consent_banner'];
	unset( $fact['presentation']['text_margin'], $fact['presentation']['layout'], $fact['presentation']['button']['line_height'] );
	echo Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact );
} elseif ( 'hostile' === ( $argv[1] ?? '' ) ) {
	$fact = $args['consent_banner'];
	foreach ( array( 'edge_offset', 'padding', 'font_family', 'font_size', 'line_height', 'text_margin', 'box_shadow' ) as $key ) {
		$fact['presentation'][ $key ] = '0px;}body{display:none';
	}
	$fact['presentation']['layout'] = array(
		array( 'direction' => 'row;}body{display:none' ),
		array( 'direction' => 'row', 'min_width' => '768' ),
		array( 'direction' => 'row', 'max_width' => -1 ),
		array( 'direction' => 'row', 'align_items' => 'center;display:none' ),
		array( 'direction' => 'column', 'button_align' => 'end;display:none' ),
		array( 'direction' => 'row', 'text_margin' => '0px;}body{display:none' ),
		array( 'direction' => 'row', 'text_margin' => '1px 2px 3px 4px 5px' ),
		array( 'direction' => 'row', 'text_margin' => 15 ),
	);
	foreach ( $fact['presentation']['button'] as &$value ) {
		$value = '0px;}body{display:none';
	}
	echo Static_Site_Importer_Jetpack_Consent_Banner::markup( $fact ) . Static_Site_Importer_Jetpack_Consent_Banner::stylesheet( $fact );
} else {
	echo Static_Site_Importer_Jetpack_Consent_Banner::markup( $args['consent_banner'] );
}
