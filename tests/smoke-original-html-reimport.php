<?php
/** Importing a kept design again: what is the owner's stays, and a stopped import can be tried again. @package StaticSiteImporter */
wp_set_current_user( 1 );
$assert = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . "\n";
};
$fresh  = static fn( string $code ) => json_decode( WP_CLI::runcommand( 'eval ' . escapeshellarg( 'wp_set_current_user(1); ' . $code ), array( 'return' => 'stdout', 'launch' => true ) ), true );
$import = static function ( array $request ) use ( $fresh ) {
	$result = $fresh( 'do_action("wp_abilities_api_categories_init"); do_action("wp_abilities_api_init"); $r=wp_get_ability("static-site-importer/import")->execute(json_decode(' . var_export( wp_json_encode( $request ), true ) . ',true)); echo wp_json_encode(is_wp_error($r)?array("success"=>false,"error"=>array("code"=>$r->get_error_code(),"message"=>$r->get_error_message())):$r);' );
	wp_cache_flush();
	return $result;
};
$page    = static fn( string $path, string $words ) => array(
	'path'    => $path,
	'content' => '<!doctype html><html><head><title>' . $words . '</title></head><body><main><section><h1>' . $words . '</h1><p>Some words.</p></section></main></body></html>',
);
$request = array(
	'operation'             => 'apply',
	'conversion'            => 'original_html',
	'slug'                  => 'low-barn',
	'activate'              => true,
	'allow_missing_jetpack' => true,
	'source'                => array(
		'type'       => 'files',
		'entrypoint' => 'index.html',
		'files'      => array( $page( 'index.html', 'Barn' ), $page( 'about.html', 'About' ), $page( 'team.html', 'Team' ), array( 'path' => 'css/site.css', 'content' => 'h1{color:red}' ) ),
	),
);
$folder  = get_theme_root() . '/low-barn';

// A stopped import puts back the untouched sample page and the mark of a new site, so that the next one works.
global $wpdb;
$day = '2026-01-02 03:04:05';
foreach ( array( 1, 2, 3 ) as $id ) {
	wp_delete_post( $id, true );
}
$sample = ( new ReflectionClassConstant( 'Static_Site_Importer_Default_Content', 'WPCOM_SAMPLE_PAGE' ) )->getValue();
$wpdb->insert( $wpdb->posts, array( 'ID' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'about', 'post_title' => 'About', 'post_author' => 1, 'post_content' => str_replace( 'SITE_ID', '123', $sample ), 'post_date' => $day, 'post_date_gmt' => $day, 'post_modified' => $day, 'post_modified_gmt' => $day, 'guid' => home_url( '/?page_id=1' ), 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
update_option( 'fresh_site', 1 );
wp_cache_flush();
$before = get_post( 1, ARRAY_A );
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php add_filter( "wp_insert_post_data", function ( $d ) { if ( "team" === $d["post_name"] ) { $d["post_content"] .= "x"; } return $d; } );' );
$made = $import( $request );
unlink( WPMU_PLUGIN_DIR . '/meddle.php' );
$assert( str_contains( wp_json_encode( $made ), 'original_html_page_changed' ), 'the import stops' );
$assert( get_post( 1, ARRAY_A ) === $before, 'the sample page is as it was, its dates too: ' . wp_json_encode( array_udiff_assoc( get_post( 1, ARRAY_A ), $before, static fn( $a, $b ) => $a <=> $b ) ) );
$assert( '1' === (string) get_option( 'fresh_site' ), 'the site still counts as new' );
$made = $import( $request );
$assert( ! empty( $made['success'] ) && 1 === (int) get_page_by_path( 'about' )->ID && 'low-barn' === get_option( 'stylesheet' ), 'the next import works and takes the sample page: ' . wp_json_encode( $made['error'] ?? null ) );

// Undoing an import run without a user, as from the command line, keeps the forms and icons of the owner's pages.
$own = '<!-- wp:html --><form action="/go"><input name="a"></form><svg viewBox="0 0 1 1"><path d="M0 0"></path></svg><!-- /wp:html -->';
$wpdb->update( $wpdb->posts, array( 'post_content' => $own ), array( 'ID' => 1 ) );
wp_cache_flush();
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php add_filter( "wp_insert_post_data", function ( $d ) { if ( "team" === $d["post_name"] ) { $d["post_content"] .= "x"; } return $d; } );' );
$undone = json_decode( WP_CLI::runcommand( 'eval ' . escapeshellarg( 'kses_init(); $b=(bool)has_filter("content_save_pre","wp_filter_post_kses"); $r=Static_Site_Importer_Canonical_Import_Service::import(json_decode(' . var_export( wp_json_encode( array( 'overwrite' => true ) + $request ), true ) . ',true)); echo wp_json_encode(array($b,(bool)has_filter("content_save_pre","wp_filter_post_kses"),is_wp_error($r)?$r->get_error_message():$r));' ), array( 'return' => 'stdout', 'launch' => true ) ), true );
unlink( WPMU_PLUGIN_DIR . '/meddle.php' );
wp_cache_flush();
$assert( array( true, true ) === array_slice( $undone, 0, 2 ) && str_contains( wp_json_encode( $undone[2] ), 'page' ), 'an import without a user is undone with the filter on before and after: ' . wp_json_encode( $undone ) );
$assert( $own === get_post( 1 )->post_content, 'the owner\'s form and icon are still there: ' . get_post( 1 )->post_content );

// Without overwrite the pages of an earlier import are the owner's, also when its theme is gone.
$team = get_page_by_path( 'team' );
wp_update_post( array( 'ID' => $team->ID, 'post_content' => 'My own words' ) );
switch_theme( wp_get_theme( 'twentytwentyfive' )->exists() ? 'twentytwentyfive' : array_key_first( array_diff_key( wp_get_themes(), array( 'low-barn' => 1 ) ) ) );
require_once ABSPATH . 'wp-admin/includes/file.php';
WP_Filesystem();
$GLOBALS['wp_filesystem']->delete( $folder, true );
$count = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts" );
$had   = $count();
$made  = $import( $request );
$assert( str_contains( wp_json_encode( $made ), 'static_site_importer_original_html_pages_exist' ) && 'My own words' === get_post( $team->ID )->post_content && $had === $count() && ! is_dir( $folder ), 'without overwrite the owner\'s changes stay and nothing is written: ' . wp_json_encode( $made['error'] ?? null ) );
$made = $import( array( 'overwrite' => true ) + $request );
$assert( ! empty( $made['success'] ) && str_contains( get_post( $team->ID )->post_content, 'Some words' ), 'with overwrite the same page is updated: ' . wp_json_encode( $made['error'] ?? null ) );

// A page the owner took off the site stays off it, unless the request says otherwise.
foreach ( array( 'private', 'draft' ) as $status ) {
	wp_update_post( array( 'ID' => $team->ID, 'post_status' => $status ) );
	$made = $import( array( 'overwrite' => true ) + $request );
	$assert( ! empty( $made['success'] ) && $status === get_post_status( $team->ID ) && str_contains( get_post( $team->ID )->post_content, 'Some words' ), 'a ' . $status . ' page is updated and stays ' . $status . ': ' . wp_json_encode( array( $made['error'] ?? null, get_post_status( $team->ID ) ) ) );
}
$made = $import( array( 'overwrite' => true, 'post_status' => 'publish' ) + $request );
$assert( 'publish' === get_post_status( $team->ID ), 'on request it is published' );

// A file the owner added where the new design has one of its own.
file_put_contents( $folder . '/assets/css/more.css', 'i{}' );
$clash = array( 'overwrite' => true ) + $request;
$clash['source']['files'][] = array( 'path' => 'css/more.css', 'content' => 'b{}' );
$clash['source']['files'][] = array( 'path' => 'dot.png', 'content_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' );
$clash['source']['files'][0]['content'] = str_replace( '<h1>', '<img src="dot.png" alt="Dot"><h1>', $clash['source']['files'][0]['content'] );
$had  = $count();
$made = $import( $clash );
$assert( str_contains( wp_json_encode( $made ), 'original_html_file_not_ours' ) && str_contains( wp_json_encode( $made['error'] ?? null ), 'more.css' ) && 'i{}' === file_get_contents( $folder . '/assets/css/more.css' ) && $had === $count(), 'the import stops before it writes anything and names the file: ' . wp_json_encode( $made['error'] ?? null ) );
unlink( $folder . '/assets/css/more.css' );

// A header changed in the Site Editor stays, and the report says so.
$framed = array( 'overwrite' => true ) + $request;
foreach ( $framed['source']['files'] as &$file ) {
	$file['content'] = str_replace( '<body>', '<body><header class="top"><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>', $file['content'] );
}
unset( $file );
$made = $import( $framed );
$assert( ! empty( $made['success'] ) && ! str_contains( wp_json_encode( $made ), 'original_html_part_kept' ), 'a header nobody changed is no news: ' . wp_json_encode( $made['error'] ?? null ) );
$part = wp_insert_post( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_title' => 'Header', 'post_name' => 'header', 'post_content' => 'Mine' ) );
wp_set_object_terms( $part, 'low-barn', 'wp_theme' );
$made = $import( $framed );
$assert( ! empty( $made['success'] ) && str_contains( wp_json_encode( $made ), 'original_html_part_kept' ) && 'Mine' === get_post( $part )->post_content, 'the owner\'s header stays and is named: ' . wp_json_encode( $made['error'] ?? null ) );
wp_delete_post( $part, true );

// Cut off while it writes the theme: the theme can still load, and the import can be repeated.
unlink( $folder . '/functions.php' );
unlink( $folder . '/attributes.php' );
mkdir( $folder . '/attributes.php' );
$clash['source']['files'][] = array( 'path' => 'js/new.js', 'content' => 'a()' );
WP_CLI::runcommand( 'eval ' . escapeshellarg( 'wp_set_current_user(1); do_action("wp_abilities_api_categories_init"); do_action("wp_abilities_api_init"); add_action("wp_error_added",function($code){if("theme_write_failed"===$code)exit;}); wp_get_ability("static-site-importer/import")->execute(json_decode(' . var_export( wp_json_encode( $clash ), true ) . ',true));' ), array( 'return' => 'all', 'launch' => true, 'exit_error' => false ) );
$assert( is_dir( $folder . '/attributes.php' ) && ! is_file( $folder . '/functions.php' ), 'functions.php comes after the files it needs' );
rmdir( $folder . '/attributes.php' );
wp_mkdir_p( $folder . '/assets/js' );
file_put_contents( $folder . '/assets/js/new.js', 'a()' );
$made = $import( $clash );
$assert( ! empty( $made['success'] ) && is_file( $folder . '/functions.php' ), 'a file it had written already is its own: ' . wp_json_encode( $made['error'] ?? null ) );

// The owner's post has the address a page of the design would get.
$old = get_option( 'permalink_structure' );
foreach ( array( '/%postname%/' => false, '/%year%/%postname%/' => true ) as $format => $fits ) {
	update_option( 'permalink_structure', $format );
	$post  = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Prices', 'post_name' => 'prices', 'post_content' => 'Mine' ) );
	$added = array( 'overwrite' => true ) + $request;
	$added['source']['files'][] = $page( 'prices.html', 'Prices' );
	$made  = $import( $added );
	$assert( $fits ? ! empty( $made['success'] ) : str_contains( wp_json_encode( $made ), 'original_html_address_taken' ), ( $fits ? 'another address is no reason to stop: ' : 'a page does not take the address of a post: ' ) . wp_json_encode( $made['error'] ?? null ) );
	wp_delete_post( $post, true );
}
update_option( 'permalink_structure', $old );
$made = $import( array( 'overwrite' => true ) + $request );

// A new version of the design: files the owner added stay, those of the old design go, and pages it has no more are named.
file_put_contents( $folder . '/mine.css', 'p{}' );
wp_mkdir_p( $folder . '/patterns' );
file_put_contents( $folder . '/patterns/mine.php', '<?php // Mine' );
$next = array( 'overwrite' => true ) + $request;
$next['source']['files'] = array( $page( 'index.html', 'Barn' ), $page( 'about.html', 'About' ) );
$made = $import( $next );
$assert( ! empty( $made['success'] ) && is_file( $folder . '/mine.css' ) && is_file( $folder . '/patterns/mine.php' ), 'the owner\'s own files stay in the theme: ' . wp_json_encode( $made['error'] ?? null ) );
$assert( ! is_file( $folder . '/assets/css/site.css' ), 'files of the old design are removed' );
$assert( 'publish' === get_post_status( $team->ID ) && str_contains( wp_json_encode( $made ), 'original_html_page_left' ) && str_contains( wp_json_encode( $made ), 'team.html' ), 'a page the design has no more stays and is reported' );
$made = $import( $next );
$assert( str_contains( wp_json_encode( $made ), 'original_html_page_left' ), 'it is reported as long as it is there' );
update_post_meta( $team->ID, '_wp_page_template', 'wide.php' );
$made = $import( array( 'stale_page_action' => 'draft' ) + $next );
$assert( ! empty( $made['success'] ) && 'draft' === get_post_status( $team->ID ), 'on request it becomes a draft, also later and with a template the theme does not know: ' . wp_json_encode( array( $made['error'] ?? null, get_post_status( $team->ID ) ) ) );
$made = $import( $next );
$assert( ! str_contains( wp_json_encode( $made ), 'original_html_page_left' ), 'then it is dealt with' );
$made = $import( array( 'overwrite' => true ) + $request );
$made = $import( $next );
wp_trash_post( $team->ID );
$made = $import( array( 'stale_page_action' => 'draft' ) + $next );
$assert( ! empty( $made['success'] ) && 'trash' === get_post_status( $team->ID ), 'a page the owner threw away stays there: ' . wp_json_encode( array( $made['error'] ?? null, get_post_status( $team->ID ) ) ) );

// An import that was cut off half-way can be repeated with overwrite.
$GLOBALS['wp_filesystem']->delete( $folder, true );
foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) as $old ) {
	wp_delete_post( $old->ID, true );
}
$code = 'wp_set_current_user(1); do_action("wp_abilities_api_categories_init"); do_action("wp_abilities_api_init"); add_action("save_post_page",function(){exit;}); wp_get_ability("static-site-importer/import")->execute(json_decode(' . var_export( wp_json_encode( $request ), true ) . ',true));';
WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => 'all', 'launch' => true, 'exit_error' => false ) );
wp_cache_flush();
$assert( is_dir( $folder ) && get_page_by_path( 'home' ) instanceof WP_Post && ! get_page_by_path( 'team' ), 'an import is cut off after its first page' );
$made = $import( array( 'overwrite' => true ) + $request );
$assert( ! empty( $made['success'] ) && get_page_by_path( 'team' ) instanceof WP_Post, 'it is repeated with overwrite: ' . wp_json_encode( $made['error'] ?? null ) );

// Also when it was cut off while it saved a page with an address of its own, a new one or the sample page.
foreach ( array( 'team', 'about' ) as $name ) {
	foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) as $old ) {
		wp_delete_post( $old->ID, true );
	}
	$GLOBALS['wp_filesystem']->delete( $folder, true );
	if ( 'about' === $name ) {
		$wpdb->insert( $wpdb->posts, array( 'ID' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'about', 'post_title' => 'About', 'post_author' => 1, 'post_content' => str_replace( 'SITE_ID', '123', $sample ), 'post_date' => $day, 'post_date_gmt' => $day, 'post_modified' => $day, 'post_modified_gmt' => $day, 'guid' => home_url( '/?about' ), 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
		wp_cache_flush();
		update_option( 'fresh_site', 1 );
	}
	wp_cache_flush();
	WP_CLI::runcommand( 'eval ' . escapeshellarg( str_replace( 'function(){exit;}', 'function($id,$p){if("' . $name . '"===$p->post_name)exit;},10,2', $code ) ), array( 'return' => 'all', 'launch' => true, 'exit_error' => false ) );
	wp_cache_flush();
	$half = get_page_by_path( $name );
	$assert( $half instanceof WP_Post && str_contains( $half->post_content, 'Some words' ), 'cut off while saving ' . $name );
	$made = $import( array( 'overwrite' => true ) + $request );
	$assert( ! empty( $made['success'] ) && $half->ID === get_page_by_path( $name )->ID, 'and repeated with the same page: ' . wp_json_encode( $made['error'] ?? null ) );
}

// On a new site also after the home page was published: the sample page is still nobody's.
foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) as $old ) {
	wp_delete_post( $old->ID, true );
}
$GLOBALS['wp_filesystem']->delete( $folder, true );
$wpdb->insert( $wpdb->posts, array( 'ID' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'about', 'post_title' => 'About', 'post_author' => 1, 'post_content' => str_replace( 'SITE_ID', '123', $sample ), 'post_date' => $day, 'post_date_gmt' => $day, 'post_modified' => $day, 'post_modified_gmt' => $day, 'guid' => home_url( '/?about' ), 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
wp_cache_flush();
update_option( 'fresh_site', 1 );
WP_CLI::runcommand( 'eval ' . escapeshellarg( str_replace( 'function(){exit;}', 'function($id,$p){if("home"===$p->post_name)exit;},10,2', $code ) ), array( 'return' => 'all', 'launch' => true, 'exit_error' => false ) );
wp_cache_flush();
$assert( get_page_by_path( 'home' ) instanceof WP_Post, 'cut off after the home page is published' );
$made = $import( array( 'overwrite' => true ) + $request );
$assert( ! empty( $made['success'] ) && 1 === (int) get_page_by_path( 'about' )->ID, 'the import is repeated and takes the sample page: ' . wp_json_encode( $made['error'] ?? null ) );
$assert( ! get_option( 'fresh_site' ), 'then the site is no longer new' );

// A page the owner protects is not cleaned up either.
foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ) as $old ) {
	wp_delete_post( $old->ID, true );
}
$wpdb->insert( $wpdb->posts, array( 'ID' => 2, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'sample-page', 'post_title' => 'Sample Page', 'post_author' => 1, 'post_content' => 'Sample', 'post_date' => $day, 'post_date_gmt' => $day, 'post_modified' => $day, 'post_modified_gmt' => $day, 'guid' => home_url( '/?page_id=2' ), 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
update_option( 'static_site_importer_protected_pages', array( 'sample-page' ) );
update_option( 'fresh_site', 1 );
wp_cache_flush();
$made = $import( array( 'remove_default_content' => true ) + $next );
$assert( ! empty( $made['success'] ) && get_post( 2 ) instanceof WP_Post, 'a protected sample page is not deleted: ' . wp_json_encode( $made['error'] ?? null ) );
delete_option( 'static_site_importer_protected_pages' );

// The site gets the design's language, unless the owner chose one, and undoing an import puts it back.
wp_mkdir_p( WP_LANG_DIR );
foreach ( array( 'de_DE', 'fr_FR' ) as $pack ) {
	file_put_contents( WP_LANG_DIR . '/' . $pack . '.mo', '' );
}
$offline = 'add_filter( "pre_http_request", fn() => new WP_Error( "offline" ) );';
$german  = array( 'overwrite' => true ) + $request;
foreach ( $german['source']['files'] as &$file ) {
	$file['content'] = str_replace( '<html>', '<html lang="' . ( 'index.html' === $file['path'] ? 'de' : 'fr' ) . '">', $file['content'] );
}
unset( $file );
delete_option( 'WPLANG' );
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php ' . $offline . ' foreach ( array( "add_option_WPLANG", "update_option_WPLANG" ) as $hook ) { add_action( $hook, function () { static $done; if ( ! $done ) { $done = true; throw new Exception( "stopped after " . get_option( "WPLANG" ) ); } } ); }' );
$made = $import( $german );
$assert( str_contains( wp_json_encode( $made ), 'stopped after de_DE' ) && '' === (string) get_option( 'WPLANG', '' ), 'an undone import leaves the site its language: ' . wp_json_encode( array( $made['error'] ?? null, get_option( 'WPLANG', '' ) ) ) );
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php ' . $offline );
$made = $import( $german );
$assert( ! empty( $made['success'] ) && 'de_DE' === get_option( 'WPLANG' ), 'the site has the language of the home page: ' . wp_json_encode( array( $made['error'] ?? null, get_option( 'WPLANG', '' ) ) ) );
update_option( 'WPLANG', 'fr_FR' );
$made = $import( $german );
$assert( ! empty( $made['success'] ) && 'fr_FR' === get_option( 'WPLANG' ), 'the language the owner chose stays' );
unlink( WPMU_PLUGIN_DIR . '/meddle.php' );
delete_option( 'WPLANG' );

echo "Original HTML reimport passed.\n";
