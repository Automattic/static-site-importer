<?php
/** The sample "About" page of a new WordPress.com site gives way to a design, an owner's page does not. @package StaticSiteImporter */
wp_set_current_user( 1 );
$assert = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . "\n";
};
// Each step is a request of its own, as it is on a site.
$import = static function ( array $ask ): array {
	for ( $turn = 0; $turn < 60; ++$turn ) {
		$code = 'wp_set_current_user(1); do_action("wp_abilities_api_categories_init"); do_action("wp_abilities_api_init"); $r=wp_get_ability("static-site-importer/import")->execute(json_decode(' . var_export( wp_json_encode( $ask ), true ) . ',true)); echo wp_json_encode(is_wp_error($r)?array("success"=>false,"error"=>array("code"=>$r->get_error_code(),"message"=>$r->get_error_message())):$r);';
		$made = json_decode( WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => 'stdout', 'launch' => true ) ), true );
		if ( empty( $made['success'] ) || empty( $made['continuation'] ) ) {
			break;
		}
		$ask['source'] = array( 'type' => 'files', 'import_id' => $made['import_id'] );
		if ( 'dependencies_prepared' === ( $made['continuation_reason'] ?? '' ) ) {
			$ask['runtime_lifecycle_phase']      = 'resume';
			$ask['runtime_lifecycle_request_id'] = (string) ( $made['result']['fresh_runtime']['request_id'] ?? '' );
			$ask['runtime_lifecycle_checkpoint'] = (string) ( $made['result']['runtime_lifecycle_checkpoint'] ?? '' );
		}
	}
	wp_cache_flush();
	return $made;
};
$sample = "<!-- wp:paragraph -->\n" . '<p>This is an example of a page. Unlike posts, which are displayed on your blog’s front page in the order they’re published, pages are better suited for more timeless content that you want to be easily accessible, like your About or Contact information. Click the Edit link to make changes to this page or <a title="Direct link to Add New Page in your Dashboard" href="https://wordpress.com/page/12345/new/">add another page</a>.</p>' . "\n<!-- /wp:paragraph -->";
// A new site again, with the given page 1.
$site = static function ( array $change = array(), string $fresh = '1' ) use ( $sample ): void {
	global $wpdb;
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'numberposts' => -1 ) ) as $post ) {
		wp_delete_post( $post->ID, true );
	}
	// The redirects of an import before this one hold its addresses.
	delete_option( 'static_site_importer_redirect_ownership' );
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'redirection_items' ) ) ) {
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'redirection_items' );
	}
	update_option( 'show_on_front', 'posts' );
	wp_insert_post( wp_slash( array( 'import_id' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About', 'post_name' => 'about', 'post_content' => $sample ) ) );
	if ( $change ) {
		$wpdb->update( $wpdb->posts, $change, array( 'ID' => 1 ) );
	}
	update_option( 'fresh_site', $fresh );
	wp_cache_flush();
};
$page  = static fn( string $words ) => '<!doctype html><html lang="en"><head><title>' . $words . '</title></head><body><header><nav><a href="index.html">Home</a></nav></header><main><section><h1>' . $words . '</h1><p>Some words about it.</p></section></main></body></html>';
$about = static fn() => get_page_by_path( 'about' );
$is    = static fn( $post, string $words ) => $post instanceof WP_Post && str_contains( $post->post_content, $words );

foreach ( array( 'original_html', 'blocks' ) as $mode ) {
	$ask = static function ( string $slug, bool $with_about ) use ( $mode, $page ): array {
		$files = array( array( 'path' => 'index.html', 'content' => $page( 'Front' ) ) );
		if ( $with_about ) {
			$files[] = array( 'path' => 'about.html', 'content' => $page( 'Our story' ) );
		}
		return array( 'operation' => 'apply', 'conversion' => $mode, 'slug' => $slug . '-' . str_replace( '_', '-', $mode ), 'activate' => true, 'allow_missing_jetpack' => true, 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => $files ) );
	};
	$why = static fn( array $made ) => ': ' . substr( (string) wp_json_encode( $made['error'] ?? null ), 0, 400 );

	$site();
	$made = $import( $ask( 'with', true ) );
	$assert( ! empty( $made['success'] ) && 1 === (int) ( $about()->ID ?? 0 ) && $is( $about(), 'Our story' ), $mode . ' - the design\'s About page takes the sample page\'s address' . $why( $made ) );
	$made = $import( array( 'overwrite' => true ) + $ask( 'with', true ) );
	$assert( ! empty( $made['success'] ) && 1 === (int) ( $about()->ID ?? 0 ) && $is( $about(), 'Our story' ) && ! get_page_by_path( 'about-2' ), $mode . ' - a second import updates the same page' . $why( $made ) );

	$site();
	$made = $import( $ask( 'without', false ) );
	$assert( ! empty( $made['success'] ) && null === get_post( 1 ), $mode . ' - a design without an About page leaves no sample page behind' . $why( $made ) );

	$later  = gmdate( 'Y-m-d H:i:s', time() + 60 );
	$edited = str_replace( 'This is an example of a page.', 'We bake bread.', $sample );
	foreach ( array(
		'an edited sample page'             => array( array( 'post_content' => $edited ), '1' ),
		'a sample page with another title'  => array( array( 'post_title' => 'About us' ), '1' ),
		'a sample page saved again'         => array( array( 'post_modified_gmt' => $later ), '1' ),
		'a sample page with words added'    => array( array( 'post_content' => $sample . "\n\n<p>More</p>" ), '1' ),
		'an owner\'s page'                  => array( array( 'post_content' => '<p>Mine</p>' ), '1' ),
		'a sample page on a site in use'    => array( array(), '0' ),
	) as $what => $state ) {
		$site( ...$state );
		$before = get_post( 1 );
		$made   = $import( $ask( 'kept', true ) );
		$assert( empty( $made['success'] ) && preg_match( '~address_taken|occupied|conflict~', (string) wp_json_encode( $made ) ) && $before->to_array() === get_post( 1 )->to_array(), $mode . ' - ' . $what . ' is not replaced' . $why( $made ) );
		$made = $import( $ask( 'beside-' . sanitize_title( $what ), false ) );
		$assert( ! empty( $made['success'] ) && get_post( 1 ) instanceof WP_Post && $before->post_content === get_post( 1 )->post_content, $mode . ' - ' . $what . ' is not removed' . $why( $made ) );
	}

	// An owner's page with another number, next to an untouched sample page that gave up the address.
	$site( array( 'post_name' => 'sample' ) );
	$own = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About', 'post_name' => 'about', 'post_content' => $sample ) );
	update_option( 'fresh_site', '1' );
	$made = $import( $ask( 'other', true ) );
	$assert( empty( $made['success'] ) && $sample === get_post( $own )->post_content, $mode . ' - the same words in a page with another number are the owner\'s' );
}
echo "WordPress.com sample page passed.\n";
