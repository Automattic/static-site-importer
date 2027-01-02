<?php
/**
 * Import the walled browser fixture through the public PHP ability.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! getenv( 'SSI_WALLED_TEST_POLICY' ) ) {
	exit( 1 );
}

wp_set_current_user( 1 );
$controls = <<<'HTML'
<main>
<h1>Walled Design</h1>
<button id="filter">Filter fruit</button><p id="pear">Pear card</p><p id="apple" class="fruit-card" data-season="summer">Apple card</p>
<button id="open-popup">Open popup</button>
<section id="popup"><h2 id="caption">Popup placeholder</h2><template id="popup-template"><button id="close-popup">Close</button></template><button id="back">Back</button></section>
<button id="next-slide">Next slide</button><p id="slide">Slide one</p>
</main>
<script type="application/json" id="popup-data">{"caption":"Hello from __ROUTE__"}</script>
<script src="controls.js"></script>
<script>document.body.dataset.beforeThrow = 'yes'; throw new Error('fixture startup failure');</script>
<script>document.body.dataset.wallReady = 'yes';</script>
HTML;
$script   = <<<'JS'
const find = (sel) => document.querySelector(sel);
const popup = find('#popup');
document.getElementById('menu-toggle').addEventListener('click', () => { document.body.dataset.wallMenuPress = 'unexpected'; });
const close = () => { popup.hidden = true; };
const detachedClose = popup.querySelector('button#close-popup') || find('#popup-template').content.querySelector('button#close-popup');
detachedClose.addEventListener('click', close);
(find('#missing-in-source') || find('#back')).addEventListener('click', close);
close();
find('#filter').addEventListener('click', () => {
    find('#pear').hidden = true;
    document.body.dataset.season = 'summer';
});
find('#open-popup').addEventListener('click', () => {
    find('#caption').textContent = JSON.parse(find('#popup-data').textContent).caption;
    popup.hidden = false;
});
find('#next-slide').addEventListener('click', () => { find('#still-missing').textContent = 'throws'; });
find('#next-slide').addEventListener('click', () => { find('#slide').textContent = 'Slide two'; });
document.addEventListener('click', (event) => {
    document.body.dataset.wallLastPress = event.target.id || 'unknown';
});
JS;
$files = array();
foreach ( array( 'index.html' => 'Walled Home', 'other.html' => 'Walled Other' ) as $path => $title ) {
	$files[] = array(
		'path'    => $path,
		'content' => '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>.fruit-card[data-season="summer"]{display:none}body[data-season="summer"] .fruit-card[data-season="summer"]{display:block}</style></head><body><header><a href="index.html">Home</a><button id="menu-toggle" aria-controls="menu-drawer" aria-expanded="false">Menu</button></header><div id="menu-drawer" hidden><nav aria-label="Mobile"><a href="index.html">Home</a><a href="other.html">Other</a></nav></div>' . str_replace( '__ROUTE__', $title, $controls ) . '</body></html>',
	);
}
$files[] = array( 'path' => 'controls.js', 'content' => $script );
$input   = array(
	'source'               => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => $files ),
	'client_script_policy' => getenv( 'SSI_WALLED_TEST_POLICY' ),
	'slug'                 => 'walled-import-proof',
	'activate'             => true,
	'overwrite'            => true,
	'navigation'           => true,
);
$resume = json_decode( (string) getenv( 'SSI_WALLED_TEST_RESUME' ), true );
$input  = is_array( $resume ) ? array_replace( $input, $resume ) : $input;
$result = wp_get_ability( 'static-site-importer/import' )->execute( $input );
if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
	WP_CLI::error( is_wp_error( $result ) ? $result->get_error_message() : wp_json_encode( $result['error'] ?? $result ) );
}
if ( ! empty( $result['continuation'] ) ) {
	$next = array( 'source' => array( 'type' => 'files', 'import_id' => $result['import_id'] ) ) + ( $resume ?? array() );
	if ( isset( $result['result']['runtime_lifecycle_checkpoint'] ) ) {
		$next['runtime_lifecycle_checkpoint'] = $result['result']['runtime_lifecycle_checkpoint'];
		$next['runtime_lifecycle_phase']      = 'resume';
		$next['runtime_lifecycle_request_id'] = $result['result']['fresh_runtime']['request_id'];
	}
	echo wp_json_encode( array( 'resume' => $next ) );
	return;
}
$pages = array();
foreach ( get_posts( array( 'post_type' => 'page', 'numberposts' => -1 ) ) as $page ) {
	if ( ! str_starts_with( $page->post_title, 'Walled ' ) ) {
		continue;
	}
	$payload = get_post_meta( $page->ID, '_static_site_importer_walled_script', true );
	if ( ( 'walled' === $input['client_script_policy'] ) !== ( '' !== $payload ) ) {
		WP_CLI::error( 'Unexpected private script meta on page ' . $page->ID );
	}
	if ( str_contains( $page->post_content, '<script' ) ) {
		WP_CLI::error( 'Unexpected script in saved markup.' );
	}
	if ( '' !== $payload ) {
		$wall = json_decode( $payload, true );
		if ( 'blocks-engine/script-hooks/v1' !== ( $wall['map']['schema'] ?? '' ) || empty( $wall['map']['hooks'] ) ) {
			WP_CLI::error( 'No compiler hook evidence on page ' . $page->ID );
		}
	}
	$pages[] = array( 'id' => $page->ID, 'url' => get_permalink( $page ) );
}
echo wp_json_encode( $pages );
