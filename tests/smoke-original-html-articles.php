<?php
/** Articles of a kept design become posts, and WordPress knows its titles, descriptions, icon and photos. @package StaticSiteImporter */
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
$show   = static fn( string $query, string $before = '' ) => (string) $fresh( $before . ' wp("' . $query . '"); ob_start(); include apply_filters("template_include",get_page_template()); echo wp_json_encode(ob_get_clean());' );
$named  = static fn( string $slug ) => get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'name' => $slug, 'numberposts' => 1 ) )[0] ?? null;
$terms  = static fn( int $id, string $taxonomy ) => wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'names' ) );

$png   = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$text  = str_repeat( '<p>We walked along the river for most of the morning and came home with wet boots, two apples and a long story about a heron.</p>', 6 );
$page  = static fn( string $title, string $main, string $head = '' ) => array( 'content' => '<!doctype html><html lang="fr"><head><title>' . $title . ' · Low Meadow</title><link rel="icon" href="/img/dot.png">' . $head . '</head><body><header><a href="/index.html">Low Meadow</a></header><main>' . $main . '</main></body></html>' );
$story = static fn( string $title, string $label, string $day, string $extra = '' ) => $page( $title, '<div><b>' . $label . '</b><time datetime="' . $day . '">' . $day . '</time></div><h1>' . $title . '</h1><p>By Sam Reed</p>' . $text . $extra, '<meta name="description" content="' . $title . ' &amp; more">' );
$trip  = static fn( string $name, string $more = '' ) => array( 'path' => 'trips/' . $name . '.html' ) + $page( ucfirst( $name ), '<h1>' . ucfirst( $name ) . '</h1><article><p>Wet boots.</p></article>', '<script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting"' . $more . '}</script>' );
$home  = static fn( string $list ) => $page( 'Home', '<h1>Hello</h1>' . $list );
$row   = static fn( string $file, string $title, string $day ) => '<li><a href="' . $file . '">' . $title . '</a> <time datetime="' . $day . '">' . $day . '</time></li>';
$files = array(
	array( 'path' => 'index.html' ) + $page( 'Home', '<h1>Hello</h1><img src="img/dot.png" alt="A dot"><h2>Journal</h2><ul>' . $row( 'party.html', 'The party', '2999-01-01' ) . $row( 'otters.html', 'Otters', '2026-03-04' ) . $row( 'blog/bridge.html', 'The bridge', '2026-02-11' ) . '</ul><a href="about.html">About</a>', '<meta name="description" content="A farm">' ),
	array( 'path' => 'about.html' ) + $page( 'About us', '<h1>About</h1><p>Hi</p>', '<meta name="description" content="A farm">' ),
	array( 'path' => 'otters.html' ) + $story( 'Otters', 'Animals', '2026-03-04', '<a href="blog/bridge.html">Next</a><script>const next = "blog/bridge.html";</script>' ),
	array( 'path' => 'blog/bridge.html' ) + $story( 'The bridge', 'Walks', '2026-02-11' ),
	array( 'path' => 'party.html' ) + $story( 'The party', 'Farm', '2999-01-01' ),
	array( 'path' => 'img/dot.png', 'content_base64' => $png ),
	array(
		'path'    => 'feed.xml',
		'content' => '<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><link>https://example.com/</link><item><link>https://example.com/otters.html</link><pubDate>Wed, 04 Mar 2026 00:00:00 +0000</pubDate><dc:creator>Sam Reed</dc:creator><category>Animals</category></item><item><link>https://example.com/blog/bridge.html</link><category>Walks</category></item></channel></rss>',
	),
);
$request = array(
	'operation'             => 'apply',
	'conversion'            => 'original_html',
	'slug'                  => 'low-meadow',
	'activate'              => true,
	'allow_missing_jetpack' => true,
	'source'                => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => $files ),
);

// A post of the owner at the same address is never replaced, nor does an article get its name in another month: WordPress would rename one of them later.
$GLOBALS['wp_rewrite']->set_permalink_structure( '/%year%/%monthnum%/%postname%/' );
delete_option( 'rewrite_rules' );
foreach ( array( '2026-03-20 10:00:00', '2025-01-10 10:00:00' ) as $date ) {
	$taken = wp_insert_post( array( 'post_title' => 'Mine', 'post_name' => 'otters', 'post_status' => 'publish', 'post_date' => $date ) );
	$made  = $import( $request );
	$assert( str_contains( wp_json_encode( $made ), 'original_html_address_taken' ) && str_contains( wp_json_encode( $made ), 'another post (' . $taken . ')' ) && 'Mine' === get_post( $taken )->post_title && 1 === count( get_posts( array( 'name' => 'otters', 'post_type' => 'post' ) ) ), 'a post of the owner from ' . $date . ' keeps its name: ' . wp_json_encode( $made['error'] ?? null ) );
	wp_delete_post( $taken, true );
}

// An import that stops leaves no posts, terms or icon.
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php add_filter( "wp_insert_post_data", function ( $d ) { if ( "party" === $d["post_name"] ) { $d["post_content"] .= "x"; } return $d; } );' );
$made = $import( $request );
unlink( WPMU_PLUGIN_DIR . '/meddle.php' );
$assert( str_contains( wp_json_encode( $made ), 'original_html_page_changed' ) && ! $named( 'otters' ) && ! term_exists( 'Animals', 'category' ) && ! get_option( 'site_icon' ), 'a stopped import leaves no posts, categories or icon' );

$made   = $import( $request );
$report = wp_json_encode( $made );
$otters = $named( 'otters' );
$bridge = $named( 'bridge' );
$party  = $named( 'party' );
$about  = $named( 'about' );
$assert( ! empty( $made['success'] ) && 'post' === $otters->post_type && 'post' === $bridge->post_type && 'page' === $about->post_type, 'articles are posts and other pages are pages: ' . wp_json_encode( $made['error'] ?? null ) );
$assert( 'Otters' === $otters->post_title && '2026-03-04 00:00:00' === $otters->post_date && 'publish' === $otters->post_status && array( 'Animals' ) === $terms( $otters->ID, 'category' ) && array( 'Walks' ) === $terms( $bridge->ID, 'category' ), 'a post has the title, date and category of its article: ' . wp_json_encode( array( $otters->post_title, $otters->post_date, $terms( $otters->ID, 'category' ), $terms( $bridge->ID, 'category' ) ) ) );
$assert( 'page' === $party->post_type && 'publish' === $party->post_status && str_contains( $report, 'static_site_importer_original_html_article_kept_as_page' ), 'an article dated later than today stays a page that can be seen' );
$assert( str_contains( $report, 'Sam Reed' ) && str_contains( $otters->post_content, 'By Sam Reed' ) && ! get_user_by( 'slug', 'sam-reed' ), 'the author is reported and no user is made' );
$assert( '/2026/03/otters/' === wp_make_link_relative( get_permalink( $otters ) ) && str_contains( get_post( (int) get_option( 'page_on_front' ) )->post_content, 'href="/2026/03/otters/"' ) && str_contains( $otters->post_content, 'href="/2026/02/bridge/"' ), 'links go to the addresses WordPress gives the posts' );
$shown = $show( 'p=' . $otters->ID );
$assert( str_contains( $shown, '<html lang="fr">' ) && str_contains( $shown, '<b>Animals</b><time datetime="2026-03-04">' ) && str_contains( $shown, 'const next = "/2026/02/bridge/"' ) && str_contains( $shown, '<title>Otters · Low Meadow</title>' ), 'an article looks as the design wrote it' );

// What WordPress knows.
$icon = (int) get_option( 'site_icon' );
$assert( 'About us' === $about->post_title && 'A farm' === get_post_meta( $about->ID, 'advanced_seo_description', true ) && '' === $about->post_excerpt && 'Otters & more' === $otters->post_excerpt, 'titles leave out the site, and descriptions are stored' );
$assert( $icon && 'A dot' === get_post_meta( $icon, '_wp_attachment_image_alt', true ), 'the design\'s icon is the site\'s, and a photo has its words' );
$assert( 1 === preg_match_all( '/<link[^>]+rel="[^"]*icon/', $shown ), 'visitors get one icon' );
$seo  = 'add_action("wp_head",function(){foreach((array)apply_filters("jetpack_seo_meta_tags",array("description"=>"Skip to content","robots"=>"all")) as $n=>$c){echo "<meta name=\"$n\" content=\"$c\" />";} foreach(apply_filters("jetpack_open_graph_tags",array("og:description"=>"Skip to content")) as $n=>$c){echo "<meta property=\"$n\" content=\"$c\" />";}});';
$told = static fn( string $html ) => preg_match_all( '/<meta name="description" content="([^"]*)"/', $html, $found ) ? $found[1] : array();
$page = $show( 'page_id=' . $about->ID, $seo );
$assert( array( 'A farm' ) === $told( $page ) && ! str_contains( $page, 'Skip to content' ) && str_contains( $page, '"robots"' ), 'the design\'s description is the only one' );
update_post_meta( $about->ID, 'advanced_seo_description', 'Changed "here"' );
$assert( array( 'Changed &quot;here&quot;' ) === $told( $show( 'page_id=' . $about->ID, $seo ) ), 'one changed in WordPress is used' );
$assert( str_contains( $page, '.screen-reader-text{' ) && ! str_contains( $page, 'wp-block-library' ), 'words for screen readers are hidden without core\'s stylesheet' );
$assert( array( 'Theirs' ) === $told( $show( 'page_id=' . $about->ID, 'add_action("wp_head",fn()=>print("<meta name=\"description\" content=\"Theirs\">"));' ) ), 'an SEO plugin\'s own is not doubled' );
// What Jetpack asks before it adds something below the words of a page.
$extras = static fn( int $id ) => $fresh( 'wp("' . ( 'page' === get_post_type( $id ) ? 'page_id' : 'p' ) . '=' . $id . '"); echo wp_json_encode(array_map(fn($name)=>apply_filters($name,true),array("sharing_show","wpl_is_likes_visible","jetpack_relatedposts_filter_enabled_for_request")));' );
$none   = array( false, false, false );
$assert( $none === $extras( $otters->ID ), 'nothing is added below an article' );
$assert( $none === $extras( $about->ID ) && $none === $extras( (int) get_option( 'page_on_front' ) ), 'nor below a page of the design' );
$words = $about->post_content;
wp_update_post( wp_slash( array( 'ID' => $about->ID, 'post_content' => $words . '<!-- wp:paragraph --><p>Added later</p><!-- /wp:paragraph -->' ) ) );
$assert( $none === $extras( $about->ID ), 'also once it was edited' );
wp_update_post( wp_slash( array( 'ID' => $about->ID, 'post_content' => $words ) ) );
foreach ( array( 'page', 'post' ) as $type ) {
	$later = wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Written later', 'post_content' => 'Words' ) );
	$assert( array( true, true, true ) === $extras( $later ), 'a ' . $type . ' written later is as WordPress has it' );
	wp_delete_post( $later, true );
}

// Again: the same posts. What the owner added stays.
wp_set_object_terms( $otters->ID, array( 'Favourites' ), 'category', true );
update_post_meta( $icon, '_wp_attachment_image_alt', 'My dot' );
$made  = $import( array( 'overwrite' => true ) + $request );
$sorts = $terms( $otters->ID, 'category' );
sort( $sorts );
$assert( ! empty( $made['success'] ) && $otters->ID === $named( 'otters' )->ID && $bridge->ID === $named( 'bridge' )->ID && 2 === count( get_posts( array( 'numberposts' => -1, 'meta_key' => '_imported_design_page' ) ) ), 'a second import updates the same posts: ' . wp_json_encode( $made['error'] ?? null ) );
$assert( array( 'Animals', 'Favourites' ) === $sorts && 'My dot' === get_post_meta( $icon, '_wp_attachment_image_alt', true ) && $icon === (int) get_option( 'site_icon' ), 'the owner\'s category and words stay' );
// A site imported before articles were posts.
set_post_type( $bridge->ID, 'page' );
$made = $import( array( 'overwrite' => true ) + $request );
$assert( ! empty( $made['success'] ) && 'post' === get_post_type( $bridge->ID ) && array( 'Walks' ) === $terms( $bridge->ID, 'category' ), 'a page of an earlier import becomes the post' );
// The owner's icon.
$other = wp_insert_attachment( array( 'post_title' => 'Own', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), get_attached_file( $icon ) );
update_option( 'site_icon', $other );
$made  = $import( array( 'overwrite' => true ) + $request );
$shown = $show( 'p=' . $otters->ID );
$assert( ! empty( $made['success'] ) && $other === (int) get_option( 'site_icon' ) && ! str_contains( $shown, 'assets/img/dot.png"></head' ) && ! preg_match( '~<link rel="icon" href="[^"]*/themes/~', $shown ), 'an icon the owner chose is kept and shown' );

// Short reports that the design marks and gives no date. They follow the order of its list.
$trips  = static fn( array $reports ) => array(
	'slug'   => 'trips',
	'source' => array(
		'type'       => 'files',
		'entrypoint' => 'index.html',
		'files'      => array_merge( array( array( 'path' => 'index.html' ) + $home( '<ul><li><a href="trips/maples.html">Maples</a></li><li><a href="trips/alders.html">Alders</a></li><li><a href="trips/birches.html">Birches</a></li></ul>' ) ), $reports ),
	),
) + $request;
$listed = static fn() => wp_list_pluck( get_posts( array( 'post__in' => wp_list_pluck( array_filter( array_map( $named, array( 'maples', 'alders', 'birches' ) ) ), 'ID' ), 'numberposts' => 3 ) ), 'post_name' );
$made   = $import( $trips( array( $trip( 'alders' ), $trip( 'birches' ), $trip( 'maples' ) ) ) );
$maples = $named( 'maples' );
$assert( ! empty( $made['success'] ) && 'post' === $maples->post_type && array( 'maples', 'alders', 'birches' ) === $listed(), 'short marked reports without a date are posts in the order of the list: ' . wp_json_encode( $made['error'] ?? $listed() ) );
$assert( abs( strtotime( $maples->post_date_gmt . ' UTC' ) - time() ) < DAY_IN_SECONDS && 'publish' === $maples->post_status, 'they are dated by the day of the import' );
$again = $import( array( 'overwrite' => true ) + $trips( array( $trip( 'alders' ), $trip( 'birches' ), $trip( 'maples' ) ) ) );
$assert( ! empty( $again['success'] ) && $maples->post_date === $named( 'maples' )->post_date, 'a second import keeps their dates' );

// Permalinks that hold what is not known beforehand.
update_option( 'permalink_structure', '/archives/%post_id%' );
delete_option( 'rewrite_rules' );
$made = $import( array( 'slug' => 'low-meadow-two' ) + array( 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => array_map( static fn( array $file ): array => array( 'path' => str_replace( array( 'otters', 'bridge', 'party', 'about' ), array( 'otter', 'bridges', 'parties', 'us' ), $file['path'] ) ) + ( isset( $file['content'] ) ? array( 'content' => str_replace( array( 'otters.html', 'bridge.html', 'party.html', 'about.html' ), array( 'otter.html', 'bridges.html', 'parties.html', 'us.html' ), $file['content'] ) ) : $file ), $files ) ) ) + $request );
$assert( ! empty( $made['success'] ) && 'page' === $named( 'otter' )->post_type && str_contains( wp_json_encode( $made ), 'permalinks' ), 'with such permalinks articles stay pages: ' . wp_json_encode( $made['error'] ?? null ) );
echo "Original HTML articles passed.\n";
