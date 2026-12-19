<?php
/**
 * Front-page title facts and theme separator presentation.
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}
function sanitize_text_field( string $text ): string {
	return trim( strip_tags( $text ) );
}
function get_option( string $name, $default = false ) {
	return $GLOBALS['title_options'][ $name ] ?? $default;
}
function update_option( string $name, $value ): bool {
	$GLOBALS['title_options'][ $name ] = $value;
	return true;
}
function get_bloginfo( string $name, string $filter = 'raw' ): string {
	return get_option( 'name' === $name ? 'blogname' : 'blogdescription', '' );
}
function is_front_page(): bool {
	return $GLOBALS['title_front_page'] ?? false;
}
function add_filter( string $name, callable $callback ): void {
	$GLOBALS['title_filters'][ $name ] = $callback;
}
require_once ABSPATH . 'vendor/autoload.php';
require_once ABSPATH . 'includes/class-static-site-importer-site-identity.php';
require_once ABSPATH . 'includes/class-static-site-importer-site-language.php';
require_once ABSPATH . 'includes/class-static-site-importer-import-destination.php';
require_once ABSPATH . 'includes/class-static-site-importer-site-plan-persistence.php';
require_once ABSPATH . 'includes/class-static-site-importer-media-library-materializer.php';

function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone URL parsing stub.
}

$cases = array();
foreach ( array( '-', '–', '—', '|', '·', '•', ':' ) as $separator ) {
	$cases[] = array( 'Name ' . $separator . ' Tagline', '', '', 'Tagline', $separator );
}
$cases[] = array( 'Atelier Exemple : céramique à Lyon', '', '', 'céramique à Lyon', ':', 'Atelier Exemple' );
$cases[] = array( 'Name: subtitle', '', '', '', '' );
$cases[] = array( 'Name :subtitle', '', '', '', '' );
$cases[] = array( 'Name - Tagline', 'Explicit', 'Slogan', 'Explicit', '-' );
$cases[] = array( 'Name - Tagline', '', 'Slogan', 'Slogan', '-' );
$cases[] = array( 'Name', '', '', '', '' );
$cases[] = array( 'Other - Tagline', '', '', '', '' );
$cases[] = array( 'Name extra - Tagline', '', '', '', '' );
$cases[] = array( 'Name - ', '', '', '', '' );
$cases[] = array( 'Name - Team - Tagline', '', '', 'Tagline', '-', 'Name - Team' );
$cases[] = array( 'Name &amp; Team &#124; News &amp; tips', '', '', 'News & tips', '|', 'Name & Team' );
$failures = array();
$assert   = static function ( bool $ok, string $label ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = $label;
	}
};
foreach ( $cases as $index => $case ) {
	list( $title, $explicit, $slogan, $expected, $separator ) = $case;
	$artifact = array(
		'entrypoint' => 'index.html',
		'files'      => array( array(
			'path'    => 'index.html',
			'content' => '<title>' . $title . '</title><meta property="og:site_name" content="' . ( $case[5] ?? 'Name' ) . '"><meta name="description" content="Une longue description du site."><script type="application/ld+json">' . json_encode( array( '@type' => 'WebSite', 'slogan' => $slogan ) ) . '</script>',
		) ),
	);
	$site_title = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
	$assert( ( $case[5] ?? 'Name' ) === $site_title, "$index site title" );
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, $explicit, $site_title );
	$assert( $expected === $evidence['tagline'], "$index tagline" );
	$assert( $separator === ( $evidence['title_separator'] ?? '' ), "$index separator evidence" );
	$GLOBALS['title_options'] = array();
	$state = array(
		'args'      => array( 'activate' => true, 'site_tagline' => $explicit, 'native_site_identity_evidence' => $evidence ),
		'theme_dir' => '/theme',
		'resolved'  => array( 'writes' => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => "<?php\n// Plan bootstrap.\n" ) ) ) ),
	);
	Static_Site_Importer_Media_Library_Materializer::materialize_identity( $state );
	$assert( $expected === get_option( 'blogdescription', '' ), "$index native tagline" );
	$GLOBALS['title_options']['blogdescription'] = 'Owner tagline';
	Static_Site_Importer_Media_Library_Materializer::materialize_identity( $state );
	$assert( 'Owner tagline' === get_option( 'blogdescription' ), "$index owner preserved" );
	foreach ( array( false, true ) as $composed ) {
		$run = $state;
		if ( $composed ) {
			$run['composed_theme_writes']['/theme/functions.php'] = "<?php\n// Prior overlay.\n";
		}
		Static_Site_Importer_Site_Identity::compose_title_separator( $run );
		$bootstrap = $run['composed_theme_writes']['/theme/functions.php'] ?? '';
		// Every detected separator is declared, `–` included: core's default
		// is `-`, and generated themes disable the wptexturize pass that
		// would otherwise render it as `–` (#3909).
		$needed    = '' !== $separator;
		$assert( $needed === str_contains( $bootstrap, "add_filter( 'document_title_separator'" ), "$index filter presence" );
		if ( $needed && str_contains( $bootstrap, "add_filter( 'document_title_separator'" ) ) {
			$assert( str_contains( $bootstrap, $composed ? '// Prior overlay.' : '// Plan bootstrap.' ), "$index bootstrap preserved" );
			$assert( $composed || $bootstrap === $run['resolved']['writes'][0]['payload']['data'], "$index plan write carries the filter" );
			$before = $bootstrap;
			Static_Site_Importer_Site_Identity::compose_title_separator( $run );
			$assert( $before === $run['composed_theme_writes']['/theme/functions.php'], "$index idempotent" );
			$GLOBALS['title_filters'] = array();
			eval( substr( $bootstrap, 5 ) );
			$actual = $GLOBALS['title_filters']['document_title_separator']( '-' );
			$assert( $separator === $actual, "$index executable separator" );
		}
	}
}
// Without branding metadata, an English colon title must also remain whole.
$artifact = array( 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => '<title>Name: subtitle</title>' ) ) );
$assert( 'Name: subtitle' === Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact ), 'unspaced colon majority route title' );
// Entity relationships cannot supply site branding, even alongside a site node.
$post         = '{"@type":"BlogPosting","publisher":{"@type":"Organization","name":"Blogger","slogan":"Publisher slogan","logo":{"@type":"ImageObject","url":"/media/blogger.png"}}}';
$organization = '{"@type":"Organization","name":"Site Organization","slogan":"Site slogan","logo":{"@type":"ImageObject","url":"/media/site.png"}}';
foreach ( array(
	'nested publisher'       => array( $post, false ),
	'top-level organization' => array( $organization, true ),
	'top-level array'        => array( '[' . $organization . ',' . $post . ']', true ),
	'graph members'          => array( '{"@graph":[' . $organization . ',' . $post . ']}', true ),
) as $label => list( $jsonld, $has_site_branding ) ) {
	$artifact = array(
		'entrypoint' => 'index.html',
		'files'      => array(
			array(
				'path'    => 'index.html',
				'content' => '<title>TrendKatha</title><script type="application/ld+json">' . $jsonld . '</script>',
			),
		),
	);
	$brand    = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact );
	$assert( ( $has_site_branding ? 'Site Organization' : 'TrendKatha' ) === $brand, "$label: site title" );
	$assert( ( $has_site_branding ? 'Site slogan' : '' ) === $evidence['tagline'], "$label: site tagline" );
	$assert( ( $has_site_branding ? '/media/site.png' : null ) === $evidence['logo'], "$label: site logo" );
}
// A brand can move between title edges across routes and separators.
$artifact = array( 'entrypoint' => 'index.html', 'files' => array() );
foreach ( array( 'Home | Acme Electric', 'Services | Installation | Acme Electric', 'Acme Electric — About', 'Acme Electric — Contact' ) as $index => $title ) {
	$artifact['files'][] = array(
		'path'    => 0 === $index ? 'index.html' : $index . '/index.html',
		'content' => '<title>' . $title . '</title>',
	);
}
$assert( 'Acme Electric' === Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact ), 'mixed-edge majority route title' );
// Public evidence/composition handoff preserves a brand-last homepage title.
foreach ( array( '|', '–' ) as $separator ) {
	$artifact = array( 'entrypoint' => 'index.html', 'files' => array(
		array( 'path' => 'index.html', 'content' => '<title>Home ' . $separator . ' My Site 1</title>' ),
		array( 'path' => 'about.html', 'content' => '<title>About ' . $separator . ' My Site 1</title>' ),
	) );
	$brand = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, '', $brand );
	$state = array(
		'args' => array( 'native_site_identity_evidence' => $evidence ),
		'theme_dir' => '/theme',
		'resolved' => array( 'writes' => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => "<?php\n" ) ) ) ),
	);
	Static_Site_Importer_Site_Identity::compose_title_separator( $state );
	$bootstrap = $state['composed_theme_writes']['/theme/functions.php'] ?? '<?php';
	$before = $bootstrap;
	Static_Site_Importer_Site_Identity::compose_title_separator( $state );
	$assert( $before === ( $state['composed_theme_writes']['/theme/functions.php'] ?? '<?php' ), 'brand-last composition is idempotent' );
	$GLOBALS['title_filters'] = array();
	eval( substr( $bootstrap, 5 ) );
	$filter = $GLOBALS['title_filters']['document_title_parts'] ?? static fn( array $parts ): array => $parts;
	$GLOBALS['title_front_page'] = true;
	$parts = $filter( array( 'title' => $brand, 'tagline' => $evidence['tagline'] ) );
	$assert( 'Home ' . $separator . ' My Site 1' === implode( ' ' . $separator . ' ', $parts ), 'brand-last source title renders through native parts' );
	$assert( array( 'tagline' => 'New tagline', 'title' => 'New brand' ) === $filter( array( 'title' => 'New brand', 'tagline' => 'New tagline' ) ), 'owner edits remain live' );
	$assert( array( 'title' => 'New brand' ) === $filter( array( 'title' => 'New brand' ) ), 'missing tagline stays absent' );
	$GLOBALS['title_front_page'] = false;
	$inner = array( 'title' => 'About', 'site' => $brand );
	$assert( $inner === $filter( $inner ), 'inner route ordering unchanged' );
}
// A site-wide shared document title must not acquire an inner page's heading.
// Exercise evidence intake and the generated theme filter, not private helpers.
foreach ( array( 'shared', 'brand-last', 'per-page', 'single', 'missing' ) as $shape ) {
	$titles = 'brand-last' === $shape ? array( 'Home | My Site', 'Home | My Site' ) : array( 'Business Casual - Start Bootstrap Theme', 'Business Casual - Start Bootstrap Theme' );
	if ( 'per-page' === $shape ) {
		$titles = array( 'Home | My Site', 'About | My Site' );
	} elseif ( 'single' === $shape ) {
		$titles = array( $titles[0] );
	} elseif ( 'missing' === $shape ) {
		$titles[] = '';
	}
	$artifact = array( 'entrypoint' => 'index.html', 'files' => array() );
	foreach ( $titles as $index => $title ) {
		$artifact['files'][] = array( 'path' => $index ? $index . '.html' : 'index.html', 'content' => '<title>' . $title . '</title>' . ( 'brand-last' === $shape ? '<meta property="og:site_name" content="My Site">' : '' ) );
	}
	// Capture bundles include untitled shared fragments alongside the routes.
	$artifact['files'][] = array( 'path' => 'parts/header.html', 'content' => '<header>Site header</header>' );
	$artifact['files'][] = array( 'path' => 'template-parts/footer.htm', 'content' => '<footer>Site footer</footer>' );
	$artifact['files'][] = array( 'path' => 'shared/nav.html', 'role' => 'template-part', 'content' => '<nav>Navigation</nav>' );
	$artifact['files'][] = array( 'path' => 'style.css', 'content' => 'body {}' );
	$brand = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, '', $brand );
	$state = array(
		'args' => array( 'native_site_identity_evidence' => $evidence ),
		'theme_dir' => '/theme',
		'resolved' => array( 'writes' => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => "<?php\n" ) ) ) ),
	);
	Static_Site_Importer_Site_Identity::compose_title_separator( $state );
	$GLOBALS['title_filters'] = array();
	$GLOBALS['title_options'] = array( 'blogname' => $brand, 'blogdescription' => $evidence['tagline'] );
	eval( substr( $state['composed_theme_writes']['/theme/functions.php'] ?? '<?php', 5 ) );
	$filter = $GLOBALS['title_filters']['document_title_parts'] ?? static fn( array $parts ): array => $parts;
	$GLOBALS['title_front_page'] = false;
	$inner = array( 'title' => 'About Our Cafe', 'site' => $brand );
	$shared = in_array( $shape, array( 'shared', 'brand-last' ), true );
	$parts = $filter( $inner );
	$separator = $evidence['title_separator'] ?? '–';
	$assert( $shared ? $titles[0] === implode( ' ' . $separator . ' ', $parts ) : $inner === $parts, "$shape inner route title" );
	if ( $shared ) {
		$GLOBALS['title_options'] = array( 'blogname' => 'Owner brand', 'blogdescription' => 'Owner tagline' );
		$expected = 'brand-last' === $shape ? array( 'tagline' => 'Owner tagline', 'title' => 'Owner brand' ) : array( 'title' => 'Owner brand', 'tagline' => 'Owner tagline' );
		$assert( $expected === $filter( $inner ), "$shape owner edits remain live" );
		$GLOBALS['title_options']['blogdescription'] = '';
		$assert( array( 'title' => 'Owner brand' ) === $filter( $inner ), "$shape empty tagline omitted" );
	}
}
// A standalone home title must not hide the inner-route branding consensus.
$artifact = array( 'entrypoint' => 'index.html', 'files' => array(
	array( 'path' => 'index.html', 'content' => '<title>Acme Widgets Company</title>' ),
	array( 'path' => 'about.html', 'content' => '<title>About | Acme</title>' ),
	array( 'path' => 'blog.html', 'content' => '<title>Blog | Acme</title>' ),
) );
$brand = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
$assert( 'Acme' === $brand, 'standalone home route consensus brand' );
$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, 'Meta description tagline', $brand );
$assert( '|' === ( $evidence['title_separator'] ?? '' ), 'route consensus separator' );
$assert( true === ( $evidence['title_brand_last'] ?? false ), 'route consensus brand last' );
$assert( 'Meta description tagline' === $evidence['tagline'], 'standalone home preserves tagline evidence' );
$state = array(
	'args' => array( 'native_site_identity_evidence' => $evidence ),
	'theme_dir' => '/theme',
	'resolved' => array( 'writes' => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => "<?php\n" ) ) ) ),
);
Static_Site_Importer_Site_Identity::compose_title_separator( $state );
$bootstrap = $state['composed_theme_writes']['/theme/functions.php'];
Static_Site_Importer_Site_Identity::compose_title_separator( $state );
$assert( $bootstrap === $state['composed_theme_writes']['/theme/functions.php'], 'standalone title composition idempotent' );
$GLOBALS['title_filters'] = array();
eval( substr( $bootstrap, 5 ) );
$filter = $GLOBALS['title_filters']['document_title_parts'];
$separator = $GLOBALS['title_filters']['document_title_separator']( '-' );
$GLOBALS['title_front_page'] = true;
$parts = $filter( array( 'title' => $brand, 'tagline' => $evidence['tagline'] ) );
$assert( 'Acme Widgets Company' === implode( ' ' . $separator . ' ', $parts ), 'standalone source home title renders through composed filters' );
$GLOBALS['title_front_page'] = false;
$parts = $filter( array( 'title' => 'About', 'site' => $brand ) );
$assert( 'About | Acme' === implode( ' ' . $separator . ' ', $parts ), 'inner title uses route separator without home override' );
$parts = $filter( array( 'title' => $brand, 'site' => $brand ) );
$assert( 'Acme' === implode( ' ' . $separator . ' ', $parts ), 'a route titled by the brand alone names the site once' );
// Routes that lead with the brand ("Brand - Page") keep that order and
// separator, even when the home title is the bare brand and only one inner
// route carries it. Routes that trail the brand keep core's order, and a
// branded home title keeps its own order however many routes trail the brand.
foreach ( array(
	'brand first'           => array( 'Example Studio', 'Example Studio - Pricing Plans', 'Example Studio - Pricing Plans', 1 ),
	'brand last'            => array( 'Example Studio | Design and build', 'Pricing Plans | Example Studio', 'Pricing Plans | Example Studio', 1 ),
	'brand last, outvoting' => array( 'Example Studio | Design and build', 'Pricing Plans | Example Studio', 'Pricing Plans | Example Studio', 3 ),
) as $label => list( $home_title, $inner_title, $expected, $inner_routes ) ) {
	$artifact = array( 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => '<title>' . $home_title . '</title>' ) ) );
	for ( $route = 0; $route < $inner_routes; $route++ ) {
		$artifact['files'][] = array( 'path' => "services/pricing-$route/index.html", 'content' => '<title>' . $inner_title . '</title>' );
	}
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, '', 'Example Studio' );
	$state    = array(
		'args'      => array( 'native_site_identity_evidence' => $evidence ),
		'theme_dir' => '/theme',
		'resolved'  => array( 'writes' => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => "<?php\n" ) ) ) ),
	);
	Static_Site_Importer_Site_Identity::compose_title_separator( $state );
	$GLOBALS['title_filters'] = array();
	eval( substr( $state['composed_theme_writes']['/theme/functions.php'] ?? '<?php', 5 ) );
	$filter    = $GLOBALS['title_filters']['document_title_parts'] ?? static fn( array $parts ): array => $parts;
	$separator = isset( $GLOBALS['title_filters']['document_title_separator'] ) ? $GLOBALS['title_filters']['document_title_separator']( '-' ) : '-';
	$GLOBALS['title_front_page'] = true;
	$assert( $home_title === implode( ' ' . $separator . ' ', 'brand first' === $label ? $filter( array( 'title' => 'Example Studio' ) ) : $filter( array( 'title' => 'Example Studio', 'tagline' => 'Design and build' ) ) ), "$label: home title" );
	$GLOBALS['title_front_page'] = false;
	$assert( $expected === implode( ' ' . $separator . ' ', $filter( array( 'title' => 'Pricing Plans', 'site' => 'Example Studio' ) ) ), "$label: inner route title" );
	if ( 'brand first' === $label ) {
		$assert( 'Example Studio' === implode( ' ' . $separator . ' ', $filter( array( 'title' => 'Example Studio', 'site' => 'Example Studio' ) ) ), "$label: a route titled by the brand alone names the site once" );
	}
}
// A homepage that states its tagline in markup (no head tagline, JSON-LD or
// description) supplies blogdescription, and the report names that evidence.
$home = static fn( string $body ): array => array(
	'entrypoint' => 'index.html',
	'files'      => array(
		array( 'path' => 'index.html', 'content' => '<html><head><title>example.test</title></head><body><main class="home">' . $body . '</main></body></html>' ),
		array( 'path' => '2024/01/02/note.html', 'content' => '<html><head><title>A note — example.test</title></head><body><article><h1>A note</h1><p class="tagline">Not the site tagline</p></article></body></html>' ),
		array( 'path' => '2024/02/03/other.html', 'content' => '<html><head><title>Another note — example.test</title></head><body><article><h1>Another note</h1></article></body></html>' ),
	),
);
$markup_cases = array(
	'tagline markup'        => array( '<h1>Sample Author</h1><p class="tagline">Small notes on   building things</p>', 'Small notes on building things', 'entrypoint_tagline_markup' ),
	'theme site-description' => array( '<header><p class="site-title">Sample</p><p class="site-description">Notes &amp; sketches</p></header>', 'Notes & sketches', 'entrypoint_tagline_markup' ),
	'article tagline'       => array( '<h1>Sample Author</h1><article><p class="tagline">A post subtitle</p></article>', '', null ),
	'ambiguous taglines'    => array( '<p class="tagline">One claim</p><p class="slogan">Another claim</p>', '', null ),
	'class substring'       => array( '<p class="taglines-list">Not a tagline</p>', '', null ),
	'json-ld slogan wins'   => array( '<script type="application/ld+json">{"@type":"WebSite","slogan":"Declared slogan"}</script><p class="tagline">Markup tagline</p>', 'Declared slogan', 'json_ld_slogan' ),
);
foreach ( $markup_cases as $label => list( $body, $expected, $source ) ) {
	$artifact = $home( $body );
	$brand    = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
	$assert( 'example.test' === $brand, "$label: the shared document title is the site title" );
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, '', $brand );
	$assert( $expected === $evidence['tagline'] && $source === $evidence['tagline_source'], "$label: tagline evidence" );
	$GLOBALS['title_options'] = array();
	$state  = array(
		'args'      => array( 'activate' => true, 'native_site_identity_evidence' => $evidence ),
		'theme_dir' => '/theme',
		'resolved'  => array( 'writes' => array() ),
	);
	$report = Static_Site_Importer_Media_Library_Materializer::materialize_identity( $state );
	$assert( $expected === get_option( 'blogdescription', '' ), "$label: blogdescription" );
	$assert( ( '' === $expected ? null : $source ) === ( $report['blogdescription']['source'] ?? null ), "$label: report names the tagline evidence" );
}
$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $home( '<p class="tagline">Markup tagline</p>' ), null, 'Caller tagline', 'example.test' );
$assert( 'Caller tagline' === $evidence['tagline'] && 'explicit_input' === $evidence['tagline_source'], 'explicit tagline wins over markup' );
// Routes repeating the home title verbatim (a second capture of the homepage)
// prove nothing beyond that one title: they must not make the brand ambiguous,
// and the front page must keep its source document title (#3574).
$identity_run = static function ( array $titles, string $body, string $description ): array {
	$artifact = array( 'entrypoint' => 'website/index.html', 'files' => array() );
	foreach ( $titles as $path => $title ) {
		$artifact['files'][] = array(
			'path'    => $path,
			'content' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title data-blocks-engine-node-id="n4">' . $title . '</title><meta name="description" content="' . $description . '"></head><body>' . $body . '</body></html>',
		);
	}
	$brand    = Static_Site_Importer_Site_Identity::site_title_from_website_artifact( $artifact );
	$evidence = Static_Site_Importer_Site_Identity::evidence_from_website_artifact( $artifact, null, '', $brand );
	$GLOBALS['title_options'] = array( 'blogname' => $brand );
	$state = array(
		'args'      => array( 'activate' => true, 'native_site_identity_evidence' => $evidence ),
		'theme_dir' => '/theme',
		'resolved'  => array(
			'operations' => array( array( 'kind' => 'site_reading', 'front_page_reconciliation_identity' => 'page:home' ) ),
			'pages'      => array( array( 'reconciliation_identity' => 'page:home', 'document_metadata' => array( 'meta' => array( array( 'name' => 'description', 'content' => html_entity_decode( $description, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ) ) ),
			'writes'     => array( array( 'target_path' => 'functions.php', 'payload' => array( 'encoding' => 'utf8', 'data' => "<?php\n" ) ) ),
		),
	);
	$report = Static_Site_Importer_Media_Library_Materializer::materialize_identity( $state );
	Static_Site_Importer_Site_Identity::compose_title_separator( $state );
	$GLOBALS['title_filters'] = array();
	eval( substr( $state['composed_theme_writes']['/theme/functions.php'] ?? '<?php', 5 ) );
	$filter    = $GLOBALS['title_filters']['document_title_parts'] ?? static fn( array $parts ): array => $parts;
	$separator = isset( $GLOBALS['title_filters']['document_title_separator'] ) ? $GLOBALS['title_filters']['document_title_separator']( '–' ) : '–';
	// Core's front-page parts: the site name, then the tagline when one is set.
	$parts = array( 'title' => get_option( 'blogname', '' ) );
	if ( '' !== get_option( 'blogdescription', '' ) ) {
		$parts['tagline'] = get_option( 'blogdescription' );
	}
	$GLOBALS['title_front_page'] = true;
	$front                       = implode( ' ' . $separator . ' ', $filter( $parts ) );
	$GLOBALS['title_front_page'] = false;
	return array( $brand, get_option( 'blogdescription', '' ), $front, $report['blogdescription']['source'] ?? null );
};
$nav         = '<nav class="nav"><a class="nav-logo" href="#"><img src="media/logo.png" alt="Now Deals worm mascot" width="52" height="52">Now Deals PA</a><div class="nav-links"><a href="#about">About</a></div></nav><main><h1>Building materials for less</h1></main>';
$description = 'NowDeal Spa &#8212; Pennsylvania&#039;s bargain outlet for discount lumber, flooring, cabinets, doors, windows, and home remodeling supplies.';
$source      = 'Now Deals PA — Bargain Outlet &amp; Discount Building Materials';
foreach ( array(
	'one home route'       => array( 'website/index.html' => $source ),
	'repeated home routes' => array( 'website/index.html' => $source, 'website/full-rel.html' => $source ),
) as $label => $titles ) {
	list( $brand, $tagline, $front, $tagline_source ) = $identity_run( $titles, $nav, $description );
	$assert( 'Now Deals PA' === $brand, "$label: blogname is the brand segment, got [$brand]" );
	$assert( 'Bargain Outlet & Discount Building Materials' === $tagline, "$label: blogdescription is the rest of the title, got [$tagline]" );
	$assert( 'front_page_title' === $tagline_source, "$label: tagline comes from the front-page title" );
	$assert( 'Now Deals PA — Bargain Outlet & Discount Building Materials' === $front, "$label: front-page title is the source title, got [$front]" );
}
// A shared title that cannot be split never lets the meta description change
// the rendered front-page title.
list( $brand, $tagline, $front, $tagline_source ) = $identity_run( array( 'website/index.html' => 'Acme Widgets Company', 'website/about.html' => 'Acme Widgets Company' ), '<main><h1>Acme</h1></main>', 'Quality widgets since 1999.' );
$assert( 'front_page_description' === $tagline_source && 'Quality widgets since 1999.' === $tagline, 'unsplittable shared title: description stays the tagline' );
$assert( 'Acme Widgets Company' === $front, "unsplittable shared title: front-page title is the source title, got [$front]" );
if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo "Title tagline smoke passed.\n";
