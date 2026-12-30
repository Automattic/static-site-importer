<?php
/**
 * A data-liberation-agent content index declares slugs, dates, labels and
 * redirects through the public import interface.
 *
 * Real admission, Direct freezing, the content index extractor and Blocks
 * Engine compilation run; WordPress persistence is the harness stub. Set
 * BLOCKS_ENGINE_PHP_TRANSFORMER_ROOT to a php-transformer checkout to run
 * against a paired producer candidate.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, Universal.Files.SeparateFunctionsFromOO, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone smoke with WordPress stubs.

$ssi_engine_root = getenv( 'BLOCKS_ENGINE_PHP_TRANSFORMER_ROOT' );
if ( is_string( $ssi_engine_root ) && '' !== $ssi_engine_root ) {
	// Composer prepends the last registered loader, so the candidate checkout
	// loads after the installed package and before the harness loads any class.
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
	require_once rtrim( $ssi_engine_root, '/' ) . '/vendor/autoload.php';
}
require_once __DIR__ . '/fixtures/direct-import-harness.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-index.php';
require_once dirname( __DIR__ ) . '/includes/integrations/redirection/class-static-site-importer-redirection-materializer.php';
class WP {
	public string $matched_rule = '';
	public function parse_request() {}
	public function query_posts() {}
	public function handle_404() {}
}
class WP_Query {
	public function is_singular() { return false; }
	public function is_404() { return true; }
}
function get_permalink( $id ) { return 'https://native.test/?p=' . $id; }
function get_term_link( $id, $taxonomy ) { return 'https://native.test/tag/' . $GLOBALS['term_slugs'][ $id ] . '/'; }
function home_url( $path = '' ) { return 'https://native.test' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_posts( $args ) { return array(); }
function get_option( $key, $default = false ) { return $default; }
function sanitize_title_for_query( $value ) { return $value; }
function url_to_postid( $url ) { return 0; }
function redirect_canonical( $url, $redirect = true ) { return false; }
function redirect_guess_404_permalink() { return false; }

$assert    = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$fixture   = require __DIR__ . '/fixtures/content-index-artifact.php';
$files     = $fixture['files'];
$food_path = $fixture['food_path'];

try {
	// The extractor alone: the index leaves the artifact and its facts land on the files.
	$extracted = Static_Site_Importer_Content_Index::extract( array( 'files' => $files ) );
	$assert( is_array( $extracted ), 'The content index must extract.' );
	$stamped = array_column( $extracted['artifact']['files'], null, 'path' );
	$assert( ! isset( $stamped['website/content-index.json'] ), 'The content index is import metadata, not a file.' );
	$first = $stamped['website/2025/01/post-0.html']['metadata'] ?? array();
	$assert( 'post' === ( $first['post_type'] ?? null ) && '/2025/01/post-0' === ( $first['route_path'] ?? null ), 'Posts carry their type and permalink route: ' . json_encode( $first ) );
	$assert(
		array(
			'slug'      => 'post-0',
			'published' => '2025-01-10T09:00:00.000-08:00',
			'updated'   => '2025-02-01T12:00:00Z',
			'author'    => 'Ada',
			'title'     => 'First trip',
			'terms'     => array( 'Travel', 'Food' ),
		) === ( $first['declared_content'] ?? null ),
		'Posts declare their content record without its HTML.'
	);
	$travel = $stamped['website/search/label/Travel.html']['metadata'] ?? array();
	$assert( array( 'term_archive' => array( 'name' => 'Travel' ) ) === ( $travel['declared_content'] ?? null ) && '/search/label/travel' === ( $travel['route_path'] ?? null ) && ! isset( $travel['post_type'] ), 'Label listings declare their term on a canonical route: ' . json_encode( $travel ) );
	$food = $stamped[ 'website/' . $food_path ]['metadata'] ?? array();
	$assert( array( 'term_archive' => array( 'name' => 'Food', 'generated' => true ) ) === ( $food['declared_content'] ?? null ), 'A generated label listing declares itself generated: ' . json_encode( $food ) );
	$aliases = array_column( $extracted['aliases'], 'to', 'from' );
	$assert( 'search/label/Travel.html' === ( $aliases['search/label/Travel'] ?? null ) && ! isset( $aliases['2025/01/post-0.html'] ), 'Index redirects become aliases; self-redirects drop: ' . json_encode( $aliases ) );

	// A post's categories stay apart from its tags, also when both use one name.
	$category_index = array(
		'schema' => 'data-liberation-agent/content-index/v1',
		'posts'  => array( array( 'kind' => 'post', 'path' => '/post.html', 'permalink' => 'https://example.test/post', 'terms' => array( 'Sea' ), 'categories' => array( ' SEA ', 7 ) ) ),
		'terms'  => array(
			array( 'kind' => 'term-archive', 'name' => 'Sea', 'path' => '/terms/tag.html', 'sourceUrl' => 'https://example.test/blog/tags/sea', 'generated' => true ),
			array( 'kind' => 'term-archive', 'name' => 'SEA', 'taxonomy' => 'category', 'path' => '/terms/category.html', 'sourceUrl' => 'https://example.test/blog/categories/sea', 'generated' => true ),
		),
	);
	$categorized    = Static_Site_Importer_Content_Index::extract(
		array(
			'files' => array(
				array( 'path' => 'website/post.html', 'content' => '' ),
				array( 'path' => 'website/terms/tag.html', 'content' => '' ),
				array( 'path' => 'website/terms/category.html', 'content' => '' ),
				array( 'path' => 'website/content-index.json', 'content' => json_encode( $category_index ) ),
			),
		)
	);
	$declared       = array_map( static fn( array $file ): array => $file['metadata']['declared_content'], $categorized['artifact']['files'] );
	$assert(
		array(
			array( 'terms' => array( 'Sea' ), 'categories' => array( ' SEA ' ) ),
			array( 'term_archive' => array( 'name' => 'Sea', 'generated' => true ) ),
			array( 'term_archive' => array( 'name' => 'SEA', 'taxonomy' => 'category', 'generated' => true ) ),
		) === $declared,
		'Categories and tags are declared separately: ' . json_encode( $declared )
	);

	// Declared titles distinguish an explicit empty title from an absent title.
	foreach ( array(
		'non-empty' => array( array( 'title' => '  Source title  ' ), array( 'title' => 'Source title' ) ),
		'empty'     => array( array( 'title' => '' ), array( 'title' => '' ) ),
		'absent'    => array( array(), array() ),
	) as $case => list( $input, $expected ) ) {
		$title_index = array(
			'schema' => 'data-liberation-agent/content-index/v1',
			'posts'  => array( array_merge( array( 'kind' => 'post', 'path' => '/post.html', 'slug' => 'post' ), $input ) ),
		);
		$title_result = Static_Site_Importer_Content_Index::extract( array( 'files' => array(
			array( 'path' => 'website/post.html', 'content' => '<h1>HTML title</h1>' ),
			array( 'path' => 'website/content-index.json', 'content' => json_encode( $title_index ) ),
		) ) );
		$declared = $title_result['artifact']['files'][0]['metadata']['declared_content'];
		$assert( array_merge( array( 'slug' => 'post' ), $expected ) === $declared, 'Declared title (' . $case . '): ' . json_encode( $declared ) );
	}

	// A product's `author` is its store vendor (Shopify exports one per
	// product), not a byline: the product document declares no author, while
	// an ordinary page keeps its author.
	$vendor_index  = array(
		'schema'   => 'data-liberation-agent/content-index/v1',
		'posts'    => array(
			array( 'kind' => 'page', 'path' => '/products/hat/index.html', 'permalink' => 'https://shop.example/products/hat', 'slug' => 'hat', 'title' => 'Hat', 'author' => 'Vendor Co' ),
			array( 'kind' => 'page', 'path' => '/about/index.html', 'permalink' => 'https://shop.example/about', 'slug' => 'about', 'title' => 'About', 'author' => 'Ada' ),
		),
		'products' => array( array( 'name' => 'Hat', 'slug' => 'hat', 'regular_price' => '10.00', 'source_route' => '/products/hat', 'source_path' => '/products/hat/index.html' ) ),
	);
	$vendor_result = Static_Site_Importer_Content_Index::extract( array( 'files' => array(
		array( 'path' => 'website/products/hat/index.html', 'content' => '<h1>Hat</h1>' ),
		array( 'path' => 'website/about/index.html', 'content' => '<h1>About</h1>' ),
		array( 'path' => 'website/content-index.json', 'content' => json_encode( $vendor_index ) ),
	) ) );
	$vendor_files  = array_column( $vendor_result['artifact']['files'], null, 'path' );
	$hat_declared  = $vendor_files['website/products/hat/index.html']['metadata']['declared_content'] ?? array();
	$assert( ! isset( $hat_declared['author'] ) && 'Hat' === ( $hat_declared['title'] ?? null ), 'A product document declares no vendor author: ' . json_encode( $hat_declared ) );
	$assert( 'Ada' === ( $vendor_files['website/about/index.html']['metadata']['declared_content']['author'] ?? null ), 'A non-product page keeps its declared author.' );

	// Artifacts without a content index pass through unchanged, and a
	// differently shaped content-index.json is an ordinary asset.
	$plain = array( 'files' => array_slice( $files, 0, 4 ) );
	$plain_result = Static_Site_Importer_Content_Index::extract( $plain );
	$assert( $plain === $plain_result['artifact'] && array() === $plain_result['aliases'] && empty( $plain_result['findings'] ), 'No content index changes nothing.' );
	$foreign = array(
		'files' => array(
			array(
				'path'    => 'website/content-index.json',
				'content' => '{"schema":"example/content-index/v2","posts":[]}',
			),
		),
	);
	$assert( $foreign === Static_Site_Importer_Content_Index::extract( $foreign )['artifact'], 'A foreign content-index.json stays an asset.' );

	// Issue #3006: query variants must remain ordinary documents, not duplicate archives.
	$news_index = array(
		'schema' => 'data-liberation-agent/content-index/v1',
		'posts'  => array(),
		'terms'  => array(
			array( 'name' => 'News', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.test/label/news', 'path' => '/label/news/index.html' ),
			array( 'name' => 'News', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.test/label/news?start=2', 'path' => '/label/news/index-query-1.html' ),
		),
		'redirects' => array(),
	);
	$news_files = array();
	foreach ( array( 'index.html' => 'Home', 'label/news/index.html' => 'News', 'label/news/index-query-1.html' => 'Older news' ) as $path => $title ) {
		$news_files[] = array( 'path' => 'website/' . $path, 'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body><main><h1>' . $title . '</h1><p>Stories from our community.</p></main></body></html>' );
	}
	$news_files[] = array( 'path' => 'website/content-index.json', 'content' => json_encode( $news_index ) );
	$news = Static_Site_Importer_Content_Index::extract( array( 'files' => $news_files ) );
	$stamped = array_column( $news['artifact']['files'], null, 'path' );
	$archive = $stamped['website/label/news/index.html']['metadata'] ?? array();
	$assert( '/label/news' === ( $archive['route_path'] ?? null ) && array( 'term_archive' => array( 'name' => 'News' ) ) === ( $archive['declared_content'] ?? null ), 'The first News archive keeps its route and term.' );
	$assert( empty( $stamped['website/label/news/index-query-1.html']['metadata'] ), 'The query variant has no explicit route or declared content.' );
	$assert( array() === $news['aliases'], 'The skipped archive creates no alias.' );
	$assert( 1 === count( $news['findings'] ) && 'warning' === $news['findings'][0]['severity'] && str_contains( $news['findings'][0]['message'], 'website/label/news/index.html' ) && str_contains( $news['findings'][0]['message'], 'website/label/news/index-query-1.html' ), 'A warning names both conflicting files.' );

	// Canonical normalization and ownership apply across posts and terms, even
	// when the repeated entry names the same file as the original owner.
	$ordered_index = $news_index;
	$ordered_index['posts'] = array(
		array( 'kind' => 'post', 'path' => '/label/news/index.html', 'permalink' => 'https://example.test/Label/NEWS.html', 'slug' => 'winner' ),
		array( 'kind' => 'page', 'path' => '/label/news/index.html', 'permalink' => '/label/news', 'slug' => 'overwrite' ),
		array( 'kind' => 'post', 'path' => '/label/news/index-query-1.html', 'permalink' => '/label/news?start=2', 'slug' => 'loser' ),
	);
	$ordered_files = $news_files;
	$ordered_files[3]['content'] = json_encode( $ordered_index );
	$ordered = Static_Site_Importer_Content_Index::extract( array( 'files' => $ordered_files ) );
	$stamped = array_column( $ordered['artifact']['files'], null, 'path' );
	$winner = $stamped['website/label/news/index.html']['metadata'];
	$assert( 'post' === $winner['post_type'] && array( 'slug' => 'winner' ) === $winner['declared_content'] && '/label/news' === $winner['route_path'], 'The first post wins over later posts and terms, including same-file declarations.' );
	$assert( empty( $stamped['website/label/news/index-query-1.html']['metadata'] ) && 4 === count( $ordered['findings'] ), 'All later declarations are skipped.' );
	$assert( 1 === count( $ordered['aliases'] ) && 'label/news/index.html' === $ordered['aliases'][0]['to'], 'Only the winning declaration contributes an alias.' );

	if ( ! class_exists( 'Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\DeclaredContent' ) ) {
		// The installed producer predates declared content (Automattic/blocks-engine#5699).
		echo "Content index extraction passed; plan assertions need a Blocks Engine with declared content (set BLOCKS_ENGINE_PHP_TRANSFORMER_ROOT).\n";
		return;
	}

	$news_result = ssi_harness_drive( array( 'operation' => 'apply', 'slug' => 'news-index', 'source' => array( 'type' => 'files', 'files' => $news_files ) ) );
	$assert( ! empty( $news_result['success'] ), 'Duplicate archive import must complete without colliding page routes: ' . json_encode( $news_result ) );
	$news_import = end( $GLOBALS['ssi_harness_imports'] );
	$news_pages = array_column( $news_import['plan']['pages'], null, 'source_path' );
	$assert( isset( $news_pages['website/label/news/index-query-1.html'] ), 'The query variant imports as an ordinary document.' );
	$assert( ! empty( $news_import['args']['source_metadata']['intake_findings'] ), 'The duplicate declaration warning reaches the import.' );

	// Issue #3012: case-variant archives bind to one term, never a fallback page.
	$pending_index = array(
		'schema' => 'data-liberation-agent/content-index/v1',
		'terms' => array(
			array( 'name' => 'PENDING', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.test/collections/all/PENDING', 'path' => '/terms/upper.html' ),
			array( 'name' => 'pending', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.test/collections/all/pending', 'path' => '/terms/lower.html' ),
		),
		'redirects' => array(
			array( 'from' => 'https://example.test/collections/all/PENDING', 'to' => '/terms/upper.html' ),
			array( 'from' => 'https://example.test/collections/all/pending', 'to' => '/terms/lower.html' ),
		),
	);
	$pending_files = array( $news_files[0] );
	// Each capture includes a shared part; the collapsed one also has its own.
	foreach ( array( 'upper', 'lower' ) as $variant ) {
		$own             = 'lower' === $variant ? '<!--#include virtual="/parts/footer-lower.html" -->' : '';
		$pending_files[] = array( 'path' => 'website/terms/' . $variant . '.html', 'content' => '<html><head><title>Pending</title></head><body><!--#include virtual="/parts/header-shared.html" --><main><h1>Pending</h1></main>' . $own . '</body></html>' );
	}
	$pending_files[] = array( 'path' => 'website/parts/header-shared.html', 'content' => '<header><p>Shared</p></header>' );
	$pending_files[] = array( 'path' => 'website/parts/footer-lower.html', 'content' => '<footer><form class="newsletter-form"><input name="email"></form></footer>' );
	$pending_files[] = array( 'path' => 'website/content-index.json', 'content' => json_encode( $pending_index ) );
	$pending_result = ssi_harness_drive( array( 'operation' => 'apply', 'slug' => 'pending-index', 'source' => array( 'type' => 'files', 'files' => $pending_files ) ) );
	$assert( ! empty( $pending_result['success'] ), 'Case-variant archive import completes: ' . json_encode( $pending_result ) );
	$pending_import = end( $GLOBALS['ssi_harness_imports'] );
	$pending_pages = array_column( $pending_import['plan']['pages'], null, 'source_path' );
	$assert( ! isset( $pending_pages['website/terms/lower.html'] ) && ! isset( $pending_pages['website/terms/upper.html'] ), 'Neither archive is planned as a page.' );
	$assert( 1 === count( $pending_import['plan']['taxonomy_entities'] ), 'Case variants share one term.' );
	$pending_parts = wp_json_encode( $pending_import['plan']['template_parts'] ?? array() );
	$assert( str_contains( $pending_parts, 'Shared' ) && ! str_contains( $pending_parts, 'newsletter-form' ), 'Only the collapsed capture\'s own part leaves the site: ' . $pending_parts );
	$GLOBALS['term_slugs'][9] = 'pending';
	$pending_completed = array();
	foreach ( $pending_import['plan']['taxonomy_entities'] as $entity ) {
		$pending_completed[] = array( 'term_id' => 9, 'taxonomy' => $entity['taxonomy'], 'slug' => $entity['slug'], 'archive_route' => $entity['archive']['source_route'] );
	}
	$pending_receipt = array(
		'plan' => $pending_import['plan'],
		'completed' => array(
			'pages' => array_combine( array_keys( $pending_pages ), range( 100, 99 + count( $pending_pages ) ) ),
			'taxonomy_entities' => $pending_completed,
		),
	);
	$pending_routes = Static_Site_Importer_Redirection_Materializer::routes( $pending_receipt, $pending_import['args'] );
	$assert( is_array( $pending_routes ), 'Case-variant routes bind: ' . json_encode( $pending_routes ) );
	foreach ( array( '/collections/all/PENDING', '/collections/all/pending', '/terms/lower.html' ) as $from ) {
		$assert( get_term_link( 9, 'post_tag' ) === ( $pending_routes[ $from ] ?? null ), 'Archive alias redirects to the shared term: ' . $from );
	}

	// The public import: declared slugs, dates and labels reach the plan.
	$result = ssi_harness_drive(
		array(
			'operation' => 'apply',
			'slug'      => 'content-index',
			'source'    => array(
				'type'  => 'files',
				'files' => $files,
			),
		)
	);
	$assert( ! empty( $result['success'] ), 'Import must complete: ' . json_encode( $result ) );
	$import   = end( $GLOBALS['ssi_harness_imports'] );
	$plan     = $import['plan'];
	$pages    = array_column( $plan['pages'], null, 'source_path' );
	$expected = array(
		'website/2025/01/post-0.html' => array( 'post-0', '2025-01-10T17:00:00Z', '2025-02-01T12:00:00Z' ),
		'website/2025/02/post-1.html' => array( 'post-1', '2025-02-11T10:30:00Z', '2025-03-01T08:00:00Z' ),
		'website/2025/03/post-2.html' => array( 'post-2', '2025-03-12T00:00:00Z', '2025-03-13T00:00:00Z' ),
	);
	foreach ( $expected as $source => [ $slug, $published, $modified ] ) {
		$page = $pages[ $source ] ?? array();
		$assert( 'post' === ( $page['post_type'] ?? null ) && $slug === ( $page['slug'] ?? null ), 'Declared post and slug: ' . $source . ' ' . json_encode( array_intersect_key( $page, array_flip( array( 'post_type', 'slug' ) ) ) ) );
		$assert( $published === ( $page['publication_timestamp'] ?? null ) && $modified === ( $page['modified_timestamp'] ?? null ), 'Declared dates: ' . $source . ' ' . json_encode( array_keys( $page ) ) . json_encode( $page['content_decision'] ?? null ) . json_encode( array_intersect_key( $page, array_flip( array( 'publication_timestamp', 'modified_timestamp', 'publication_local_time', 'author_name' ) ) ) ) );
		$assert( 'metadata:content_index' === ( $page['content_decision']['provenance'] ?? null ), 'Declared provenance: ' . $source );
	}
	$assert( '2025-01-10T09:00:00-08:00' === ( $pages['website/2025/01/post-0.html']['publication_local_time'] ?? null ), 'The source offset keeps its wall-clock time.' );
	$assert( ! isset( $pages['website/search/label/Travel.html'] ) && ! isset( $pages[ 'website/' . $food_path ] ), 'Label listings are not posts or pages: ' . json_encode( array_keys( $pages ) ) );
	$terms = array_column( $plan['taxonomy_entities'] ?? array(), null, 'slug' );
	ksort( $terms );
	$assert( array( 'food', 'travel' ) === array_keys( $terms ), 'Two tags: ' . json_encode( array_keys( $terms ) ) );
	$assert( 'post_tag' === $terms['travel']['taxonomy'] && array( 'website/2025/01/post-0.html', 'website/2025/02/post-1.html' ) === $terms['travel']['membership_source_paths'], 'Travel memberships.' );
	$assert( 'post_tag' === $terms['food']['taxonomy'] && array( 'website/2025/01/post-0.html', 'website/2025/03/post-2.html' ) === $terms['food']['membership_source_paths'], 'Food memberships.' );
	$assert( '/search/label/travel' === ( $terms['travel']['archive']['source_route'] ?? null ) && '/search/label/food' === ( $terms['food']['archive']['source_route'] ?? null ), 'Label listings are the term archive routes.' );

	// Redirects: each old permalink to its post, each label URL to its term.
	$GLOBALS['term_slugs'] = array(
		7 => 'travel',
		8 => 'food',
	);
	$receipt               = array(
		'plan'      => $plan,
		'completed' => array(
			'pages'             => array_combine( array_keys( $pages ), range( 100, 99 + count( $pages ) ) ),
			'taxonomy_entities' => array(
				array(
					'term_id'       => 7,
					'taxonomy'      => 'post_tag',
					'slug'          => 'travel',
					'archive_route' => '/search/label/travel',
				),
				array(
					'term_id'       => 8,
					'taxonomy'      => 'post_tag',
					'slug'          => 'food',
					'archive_route' => '/search/label/food',
				),
			),
		),
	);
	$routes                = Static_Site_Importer_Redirection_Materializer::routes( $receipt, $import['args'] );
	$assert( is_array( $routes ), 'Redirect routes must bind: ' . json_encode( $routes ) );
	foreach ( array_keys( $expected ) as $source ) {
		$from = '/' . substr( $source, strlen( 'website/' ) );
		$assert( get_permalink( $receipt['completed']['pages'][ $source ] ) === ( $routes[ $from ] ?? null ), 'Old permalink redirects to its post: ' . $from );
	}
	foreach ( array(
		'Travel' => 'travel',
		'Food'   => 'food',
	) as $label => $slug ) {
		$assert( ! isset( $routes[ '/search/label/' . $label ] ) && ! isset( $routes[ '/search/label/' . $slug ] ), 'Labels keep their native term archives without claiming WordPress search URLs: ' . $label );
	}
	// Non-Latin archive segments must fall back to distinct derived page routes.
	$archive_files = array( $files[0] );
	$archive_terms = array();
	foreach ( array( '%D9%85%DA%A9%DA%BE%D9%86' => 'مکھن', '%D8%B4%DA%A9%D8%B1' => 'شکر' ) as $segment => $name ) {
		$path            = '/collections/all/' . $segment;
		$archive_files[] = array(
			'path'    => 'website' . $path . '/index.html',
			'content' => '<!doctype html><html><head><meta charset="utf-8"><title>' . $name . '</title></head><body><main><h1>' . $name . '</h1><p>Collection archive.</p></main></body></html>',
		);
		$archive_terms[] = array(
			'name'      => $name,
			'kind'      => 'term-archive',
			'sourceUrl' => 'https://example.com' . $path,
			'path'      => $path . '/index.html',
		);
	}
	$archive_files[] = array(
		'path'    => 'website/content-index.json',
		'content' => json_encode( array( 'schema' => 'example/content-index/v1', 'terms' => $archive_terms ) ),
	);
	$result         = ssi_harness_drive(
		array(
			'operation' => 'apply',
			'slug'      => 'non-latin-archives',
			'source'    => array(
				'type'  => 'files',
				'files' => $archive_files,
			),
		)
	);
	$assert( ! empty( $result['success'] ), 'Non-Latin archives must import: ' . json_encode( $result ) );
	$import = end( $GLOBALS['ssi_harness_imports'] );
	// Declared term listings materialize as taxonomy archives, not ordinary pages.
	$archives = array_column( array_column( $import['plan']['taxonomy_entities'], 'archive' ), null, 'source_path' );
	$routes   = array();
	foreach ( $archive_terms as $term ) {
		$archive = $archives[ 'website' . $term['path'] ] ?? array();
		$assert( ! empty( $archive['source_route'] ) && ! empty( $archive['presentation_markup'] ), 'Each non-Latin archive materializes with content and a route: ' . json_encode( $archive ) );
		$routes[] = $archive['source_route'];
	}
	$assert( 2 === count( array_unique( $routes ) ), 'Non-Latin archives have distinct derived routes: ' . json_encode( $routes ) );
	$extracted = Static_Site_Importer_Content_Index::extract( array( 'files' => $archive_files ) );
	foreach ( $extracted['artifact']['files'] as $file ) {
		$assert( ! isset( $file['metadata']['route_path'] ), 'A lost segment must not declare an explicit parent route.' );
	}
	$assert( array() === $extracted['aliases'], 'A lost segment must not create a route alias.' );
} finally {
	ssi_harness_cleanup();
}
echo "Content index import passed.\n";
