<?php
/** Load the real Core HTML API without booting a site or database. */
$ssi_wp_root  = require __DIR__ . '/wordpress-core-root.php';
$ssi_html_api = rtrim( (string) $ssi_wp_root, '/\\' ) . '/wp-includes/html-api/';
if ( ! is_readable( $ssi_html_api . 'class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "FAIL: Core HTML API unavailable; supply STATIC_SITE_IMPORTER_WP_ROOT, HOMEBOY_WORDPRESS_CORE_ROOT, or vendored WordPress core.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone dependency bootstrap reports to CLI stderr.
	exit( 1 );
}
require_once dirname( $ssi_html_api ) . '/class-wp-token-map.php';
foreach ( array( 'html5-named-character-references.php', 'class-wp-html-attribute-token.php', 'class-wp-html-span.php', 'class-wp-html-text-replacement.php', 'class-wp-html-decoder.php', 'class-wp-html-doctype-info.php', 'class-wp-html-tag-processor.php' ) as $ssi_core_file ) {
	require_once $ssi_html_api . $ssi_core_file;
}
foreach ( array( 'class-wp-html-active-formatting-elements.php', 'class-wp-html-open-elements.php', 'class-wp-html-token.php', 'class-wp-html-stack-event.php', 'class-wp-html-processor-state.php', 'class-wp-html-unsupported-exception.php', 'class-wp-html-processor.php' ) as $ssi_core_file ) {
	require_once $ssi_html_api . $ssi_core_file;
}
if ( ! method_exists( 'WP_HTML_Tag_Processor', 'get_full_comment_text' ) ) {
	fwrite( STDERR, "FAIL: Core HTML API requires WordPress 6.7 or newer.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone dependency bootstrap reports to CLI stderr.
	exit( 1 );
}
unset( $ssi_wp_root, $ssi_html_api, $ssi_core_candidate, $ssi_core_file );
