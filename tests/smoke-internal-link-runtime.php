<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/fixtures/link-runtime-stubs.php';
require __DIR__ . '/fixtures/core-html-api.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-capture-evidence.php';
require dirname( __DIR__ ) . '/includes/class-static-site-importer-internal-link-runtime.php';
function wp_register_script( $handle, ...$args ) { $GLOBALS['scripts'][ $handle ] = ''; }
function wp_enqueue_script( $handle ) {}
function wp_add_inline_script( $handle, $script ) { $GLOBALS['scripts'][ $handle ] .= $script; }
$assert = static function ( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};
$_SERVER['HTTP_HOST'] = 'playground.test';
$_SERVER['REQUEST_URI'] = '/scope:abc/bylaws/';
$link = '<a href="https://source.test/login" class="data-blocks-engine-capture-member-login-wix">Sign in</a>';
$resolved = Static_Site_Importer_Internal_Link_Runtime::filter_member_login( $link );
$assert( str_contains( $resolved, 'wp-login.php?redirect_to=' ) && ! str_contains( $resolved, 'source.test' ), 'Member links resolve to the local login.' );
$button = '<div class="wp-block-button data-blocks-engine-capture-member-login-wix"><button type="button" class="wp-block-button__link"><span>Sign in</span></button></div>';
$resolved_button = Static_Site_Importer_Internal_Link_Runtime::filter_member_login( $button );
$assert( str_contains( $resolved_button, '<a href=' ) && str_contains( $resolved_button, '<span>Sign in</span></a>' ) && ! str_contains( $resolved_button, '<button' ), 'Marked core buttons become login links.' );
$plain = '<a href="/about">About</a><button>Menu</button>';
$assert( $plain === Static_Site_Importer_Internal_Link_Runtime::filter_member_login( $plain ), 'Ordinary links and buttons are never rewritten.' );
$overlay = Static_Site_Importer_Internal_Link_Runtime::prepare_interaction_overlay( array(), array(), 'example' );
$runtime = $overlay['writes'][1]['content'];
$assert( ! str_contains( $runtime, 'get_permalink' ) && ! str_contains( $runtime, 'resolve_urls' ), 'Generated interaction support contains no link resolver.' );
$assert( ! str_contains( $runtime, 'Static_Site_Importer_Capture_Evidence::MEMBER_LOGIN' ), 'Capture markers are inlined for standalone themes.' );
$dir = sys_get_temp_dir() . '/ssi-member-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir );
file_put_contents( $dir . '/runtime.php', $runtime );
file_put_contents( $dir . '/run.php', '<?php define("ABSPATH", "/"); require ' . var_export( __DIR__ . '/fixtures/link-runtime-stubs.php', true ) . '; require ' . var_export( __DIR__ . '/fixtures/core-html-api.php', true ) . '; $_SERVER["HTTP_HOST"]="playground.test"; $_SERVER["REQUEST_URI"]="/scope:abc/bylaws/"; require ' . var_export( $dir . '/runtime.php', true ) . '; echo SSI_Theme_EXAMPLE_Internal_Link_Runtime::filter_member_login(' . var_export( $link, true ) . ');' );
$assert( $resolved === shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $dir . '/run.php' ) ), 'Member sign-in works without the importer.' );

// Member sign-in rewrites read attributes through the HTML parser: text inside
// an attribute value never becomes an attribute, and a marker that only
// appears inside another attribute's value never triggers a rewrite.
$marker = 'data-blocks-engine-capture-member-login';
$cases  = array(
	'title' => array( '<a class="' . $marker . '-wix" title=" href=x onmouseover=alert(1) x=" href="https://source.test/login">Sign in</a>', array( 'a:class,href,title' ) ),
	'rel-and-data' => array( '<a href="https://source.test/login" rel=\' type=x onfocus=alert(1) \' data-note=" href=y onclick=alert(1) x=" ' . $marker . '>Sign in</a>', array( 'a:' . $marker . ',data-note,href,rel' ) ),
	'split-href' => array( '<a class="' . $marker . '-wix" title="a href=x" data-b=" onmouseover=alert(1) " href="https://source.test/login">Sign in</a>', array( 'a:class,data-b,href,title' ) ),
	'split-type' => array( '<button ' . $marker . ' rel="a type=x" data-b=" onclick=alert(1) ">Sign in</button>', array( 'a:data-b,' . $marker . ',href,rel' ) ),
	'class' => array( '<a class="' . $marker . '-wix href=x onclick=alert(1)" href="https://source.test/login">Sign in</a>', array( 'a:class,href' ) ),
	'button' => array( '<button class="' . $marker . '-wix" type="button" title=" type=x onclick=alert(1) x=" data-x=\' href=x onfocus=y \'><span>Sign in</span></button>', array( 'a:class,data-x,href,title', 'span:' ) ),
	'wrapped-button' => array( '<div class="wp-block-button ' . $marker . '-wix">' . "\n" . '<button type="submit" class="wp-block-button__link" rel=" type=x onclick=alert(1) x=">Sign in</button></div>', array( 'div:class', 'a:class,href,rel' ) ),
);
$names = static function ( string $html ): array {
	$processor = new WP_HTML_Tag_Processor( $html );
	$tags      = array();
	while ( $processor->next_tag() ) {
		$attributes = $processor->get_attribute_names_with_prefix( '' ) ?? array();
		sort( $attributes );
		$tags[] = strtolower( $processor->get_tag() ) . ':' . implode( ',', $attributes );
	}
	return $tags;
};
$value_only = array(
	'<a title="' . $marker . '-wix" href="/about">About</a>',
	'<a data-note=\' ' . $marker . ' \' href="/about">About</a>',
	'<a title=\'x class="' . $marker . '-wix"\' href="/about">About</a>',
	'<div title="' . $marker . '-wix"><button type="button">Menu</button></div>',
	'<button aria-label="' . $marker . '" type="button">Menu</button>',
);
$plugin_outputs = array();
foreach ( $cases as $name => list( $html, $expected ) ) {
	$out = Static_Site_Importer_Internal_Link_Runtime::filter_member_login( $html );
	$plugin_outputs[ $name ] = $out;
	$assert( $expected === $names( $out ), "Member sign-in rewrite keeps only stored attributes ($name): " . $out );
	$processor = new WP_HTML_Tag_Processor( $out );
	$processor->next_tag( 'A' );
	$assert( str_starts_with( (string) $processor->get_attribute( 'href' ), 'https://playground.test/scope:abc/wp-login.php?redirect_to=' ), "Member sign-in link points at the login ($name)." );
	$assert( ! str_contains( $out, '<button' ) && ! str_contains( $out, '</button>' ), "Marked buttons become links ($name)." );
}
$title = new WP_HTML_Tag_Processor( $plugin_outputs['title'] );
$title->next_tag( 'A' );
$assert( ' href=x onmouseover=alert(1) x=' === $title->get_attribute( 'title' ), 'Attribute values survive the rewrite unchanged.' );
foreach ( $value_only as $index => $html ) {
	$assert( $html === Static_Site_Importer_Internal_Link_Runtime::filter_member_login( $html ), "A marker inside another attribute's value does not rewrite ($index)." );
}
// The generated theme copy behaves the same.
file_put_contents( $dir . '/cases.json', json_encode( array_merge( array_column( $cases, 0 ), $value_only ) ) );
file_put_contents( $dir . '/run.php', '<?php define("ABSPATH", "/"); require ' . var_export( __DIR__ . '/fixtures/link-runtime-stubs.php', true ) . '; require ' . var_export( __DIR__ . '/fixtures/core-html-api.php', true ) . '; $_SERVER["HTTP_HOST"]="playground.test"; $_SERVER["REQUEST_URI"]="/scope:abc/bylaws/"; require ' . var_export( $dir . '/runtime.php', true ) . '; echo json_encode( array_map( array( "SSI_Theme_EXAMPLE_Internal_Link_Runtime", "filter_member_login" ), json_decode( file_get_contents( ' . var_export( $dir . '/cases.json', true ) . ' ), true ) ) );' );
$theme_outputs = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $dir . '/run.php' ) ), true );
$assert( array_merge( array_values( $plugin_outputs ), $value_only ) === $theme_outputs, 'The generated theme copy parses member sign-in attributes the same way.' );
unlink( $dir . '/cases.json' );
unlink( $dir . '/run.php' ); unlink( $dir . '/runtime.php' ); rmdir( $dir );
$GLOBALS['scripts'] = array();
Static_Site_Importer_Internal_Link_Runtime::maybe_enqueue_tab_query_script( '<section id="blocks-engine-set-abc" role="tabpanel"></section>' );
$assert( array() === $GLOBALS['scripts'], 'Generated panel ids do not enqueue.' );
$keyed = '<section id="braces" role="tabpanel"></section>';
$assert( $keyed === Static_Site_Importer_Internal_Link_Runtime::maybe_enqueue_tab_query_script( $keyed ), 'Tab markup is unchanged.' );
Static_Site_Importer_Internal_Link_Runtime::maybe_enqueue_tab_query_script( $keyed );
$assert( Static_Site_Importer_Internal_Link_Runtime::tab_query_script() === $GLOBALS['scripts']['static-site-importer-tab-query'], 'Tab deep links enqueue exactly once.' );
echo "captured interactions smoke passed\n";
