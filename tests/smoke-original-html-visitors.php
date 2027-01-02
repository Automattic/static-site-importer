<?php
/** What visitors of a kept design see and send: nothing of theirs is lost, nothing protected is shown. @package StaticSiteImporter */
wp_set_current_user( 1 );
$assert = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . strtok( $message, ":\n" ) . "\n";
};
$run    = static fn( string $code ) => json_decode( WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => 'stdout', 'launch' => true ) ), true );
// Stands in for Jetpack Forms: its hidden fields, and its errors when asked for.
$jetpack = 'eval("namespace Automattic\\\\Jetpack\\\\Forms\\\\ContactForm; class Contact_Form {}"); add_shortcode("contact-form",function($a,$c){static $n=0; ++$n; $GLOBALS["codes"][]=$c; $e=$GLOBALS["refuse"]??""; return "<form><input type=\"hidden\" name=\"contact-form-id\" value=\"1\"><input type=\"hidden\" name=\"contact-form-hash\" value=\"hash$n\">".($e?"<li class=\'form-error-message\'>$e</li>":"")."</form>";}); ';
$show    = static fn( int $id, string $before = '' ) => (string) $run( 'wp_set_current_user(0); ' . $before . ' wp("' . ( 'page' === get_post_type( $id ) ? 'page_id' : 'p' ) . '=' . $id . '"); ob_start(); include apply_filters("template_include",get_page_template()); echo wp_json_encode(ob_get_clean());' );
$page    = static fn( string $main, string $more = '' ) => '<!doctype html><html lang="en" class="calm" data-note="SECRET-html"><head><title>Low Barn</title><meta name="description" content="SECRET-description"><meta property="og:title" content="SECRET-shared"><script type="application/ld+json">{"name":"SECRET-data"}</script><link rel="stylesheet" href="css/site.css"><style>.a{color:red}</style><script>var a="SECRET-head"</script></head><body class="inner"><header class="top"><nav><a href="index.html">Home</a><a href="#where">Where</a><a href="#menu">Menu</a><a href="#main">Skip</a><a href="#foot">Foot</a></nav></header>' . $more . '<main class="wide" id="main"><section>' . $main . '</section></main><footer id="foot"><p>See you soon</p></footer><script>var b="SECRET-foot"</script></body></html>';
$mail    = '<input type="email" name="mail"><input name="name">';
$request = array(
	'operation'             => 'apply',
	'conversion'            => 'original_html',
	'slug'                  => 'low-barn',
	'activate'              => true,
	'allow_missing_jetpack' => true,
	'source'                => array(
		'type'       => 'files',
		'entrypoint' => 'index.html',
		'files'      => array(
			array( 'path' => 'index.html', 'content' => $page( '<h1 id="where">Barn</h1><div class="wp-block-button"><a href="/" class="wp-element-button">Home</a></div><img src="img/a.png" alt="" onerror="tell()"><img src="img/a.png" alt="" loading="lazy" style="transform:rotate(3deg)">' ) ),
			array( 'path' => 'members.html', 'content' => str_replace( '</head>', '<script>var b="ONLY-members"</script></head>', $page( '<h1>SECRET-main</h1>', '<section class="intro"><p>SECRET-before</p></section>' ) ) ),
			array( 'path' => 'ask.html', 'content' => $page( '<FORM ACTION="/go">' . $mail . '<input type="hidden" name="slot" value="2"><input name="when" readonly value="Mon"><label><input type="radio" name="size">Small</label><label><input type="radio" name="size">Large</label><label><input type="radio" name="guests" value="0">None</label><label><input type="radio" name="guests" value="2">Two</label><select name="kind"><option>One</option><option>Two</option></select><div role="status"><b>Ready</b></div><BUTTON>Send</BUTTON></FORM>' ) ),
			array( 'path' => 'twice.html', 'content' => $page( '<form>' . $mail . '<p role="status"></p><button>Send</button></form><form>' . $mail . '<p role="status"></p><button>Send</button></form>' ) ),
			array( 'path' => 'css/site.css', 'content' => 'h1{color:red}' ),
			array( 'path' => 'img/a.png', 'content_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ),
		),
	),
);
$made = $run( 'wp_set_current_user(1); do_action("wp_abilities_api_categories_init"); do_action("wp_abilities_api_init"); $r=wp_get_ability("static-site-importer/import")->execute(json_decode(' . var_export( wp_json_encode( $request ), true ) . ',true)); echo wp_json_encode(is_wp_error($r)?array("success"=>false,"error"=>$r->get_error_message()):$r);' );
wp_cache_flush();
$assert( ! empty( $made['success'] ), 'the design is imported: ' . wp_json_encode( $made['error'] ?? null ) );
$id = static fn( string $path ) => (int) get_page_by_path( $path )->ID;

// Whoever may write a post may write its blocks' settings. WordPress does not filter those, so the theme does.
$sly  = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Sly', 'post_content' =>
	'<!-- wp:image {"metadata":{"original":{"src":"/a.png","attrs":{"onerror":"a()","srcdoc":"x","loading":"lazy","data-a":"1","aria-hidden":"true","srcset":"/a.png 2x","style":"background:url(javascript:a());object-position:50% 20%;transform:rotate(3deg)","width":["x"]}}}} --><figure class="wp-block-image"><img src="/a.png" alt=""/></figure><!-- /wp:image -->'
	. '<!-- wp:group {"metadata":{"original":{"attrs":{"onclick":"b()","tabindex":"-1","formaction":"x"}}}} --><div class="wp-block-group"><!-- wp:paragraph {"metadata":{"original":{"attrs":{"onmouseover":"c()"}}}} --><p class="wp-block-paragraph">Hello</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
	. '<!-- wp:group {"metadata":{"original":"odd"}} --><div class="wp-block-group">Odd</div><!-- /wp:group --><!-- wp:image {"metadata":{"original":{"src":"/a.png","attrs":"odd"}}} --><figure class="wp-block-image"><img src="/a.png" alt=""/></figure><!-- /wp:image -->',
) ) );
$seen = substr( $show( $sly ), (int) strpos( $show( $sly ), '<main' ) );
$assert( str_contains( $seen, 'Hello' ) && str_contains( $seen, 'Odd' ) && ! preg_match( '/onerror|onclick|onmouseover|srcdoc|formaction|javascript/', $seen ), 'no code comes from a block\'s settings: ' . $seen );
$assert( str_contains( $seen, 'loading="lazy"' ) && str_contains( $seen, 'data-a="1"' ) && str_contains( $seen, 'aria-hidden="true"' ) && str_contains( $seen, 'srcset="/a.png 2x"' ) && str_contains( $seen, 'tabindex="-1"' ) && str_contains( $seen, 'object-position:50% 20%;transform:rotate(3deg)' ), 'harmless attributes do' );
$home = (int) get_option( 'page_on_front' );
$seen = $show( $home );
$assert( str_contains( $seen, 'onerror="tell()"' ) && ! preg_match( '/<!-- wp:[^>]*onerror/', get_post( $home )->post_content ) && 1 === substr_count( get_post( $home )->post_content, '<!-- wp:image' ) && str_contains( $seen, 'style="transform:rotate(3deg)"' ), 'a design\'s own handler stays in its HTML: ' . get_post( $home )->post_content );

// The theme prints pages with its own canvas, but leaves an empty template from another plugin empty.
$file = static fn( string $given ) => $run( 'wp("page_id=' . $home . '"); echo wp_json_encode(apply_filters("template_include",' . var_export( $given, true ) . '));' );
$assert( '' === $file( '' ) && str_ends_with( $file( '/a/page.php' ), '/canvas.php' ), 'an empty template stays empty: ' . $file( '' ) );

// Before the password is given only what all pages share is shown.
$members = $id( 'members' );
$assert( 6 <= substr_count( $show( $members ), 'SECRET' ), 'the page shows all of itself' );
wp_update_post( array( 'ID' => $members, 'post_password' => 'hay' ) );
$seen = $show( $members );
$assert( ! str_contains( $seen, 'SECRET' ), 'a locked page tells nothing: ' . $seen );
$assert( str_contains( $seen, 'post-password-form' ) && str_contains( $seen, '<header class="top">' ) && str_contains( $seen, 'See you soon' ) && str_contains( $seen, 'css/site.css' ) && str_contains( $seen, '.a{color:red}' ) && str_contains( $seen, 'class="calm"' ), 'it still looks like the design' );
$file = get_theme_file_path( 'frames.php' );
$assert( is_file( $file ) && ! is_file( get_theme_file_path( 'frames.json' ) ) && '' === trim( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) ) ), 'nor does the theme\'s file with what stands around it' );

// The address of a page that is not public says nothing of it.
wp_update_post( array( 'ID' => $members, 'post_password' => '' ) );
$missing = static fn( int $user ) => (string) $run( 'wp_set_current_user(' . $user . '); wp("pagename=members"); ob_start(); wp_head(); wp_footer(); $s=ob_get_clean(); echo wp_json_encode((is_404()?"404":"shown").wp_get_document_title().wp_json_encode(array(imported_design_frame(),imported_design_part_attributes(file_get_contents(get_theme_file_path("parts/header.html")),"header"),imported_design_description())).$s);' );
$asked   = $missing( 0 );
$assert( str_starts_with( $asked, 'shown' ) && str_contains( $asked, 'ONLY-members' ), 'a public page is shown with its own scripts' );
foreach ( array( 'draft', 'private' ) as $status ) {
	wp_update_post( array( 'ID' => $members, 'post_status' => $status ) );
	$asked = $missing( 0 );
	$assert( str_starts_with( $asked, '404' ) && ! str_contains( $asked, 'ONLY-members' ), 'a ' . $status . ' page tells nothing: ' . $asked );
}
$assert( str_contains( $missing( 1 ), 'ONLY-members' ), 'someone who may read it sees all of it' );
wp_update_post( array( 'ID' => $members, 'post_status' => 'publish' ) );

// What stands round a page is as private as the page itself, also where it is borrowed: on a page not found, a page made later, or in the editor.
$front = (int) get_option( 'page_on_front' );
$plain = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Plain', 'post_content' => '<!-- wp:paragraph --><p>Plain words</p><!-- /wp:paragraph -->' ) );
$lost  = static fn() => (string) $run( 'wp_set_current_user(0); wp("error=404"); ob_start(); wp_head(); wp_footer(); echo wp_json_encode(ob_get_clean().wp_json_encode(imported_design_frame()));' );
$assert( str_contains( $lost(), 'SECRET-head' ) && str_contains( $show( $plain ), 'SECRET-foot' ), 'a page the design does not have borrows from a public home page' );
$assert( ! str_contains( $show( $front ), 'id="imported-design-added"' ), 'an untouched page needs no extra stylesheet' );
$assert( str_contains( $show( $front ), 'wp-element-button' ), 'the source button class is present' );
$plugin_header = 'add_filter("render_block_core/template-part",static function($html){return $html.do_blocks("<!-- wp:example/widget /-->");});';
$assert( ! str_contains( $show( $front, $plugin_header ), 'id="imported-design-added"' ), 'a shared plugin block does not restyle the design' );
$styles = file_get_contents( get_theme_file_path( 'added.css' ) );
$assert( ! str_contains( $styles, '[class*="wp-block-"]' ) && str_contains( $styles, ':is(.imported-design-added,.wp-site-blocks main) :is(.wp-element-button' ), 'button styles only target added content' );
$assert( 2 === substr_count( $styles, 'input:not(.wc-block-components-quantity-selector__input,' ), 'the quantity control keeps its own border and spacing' );
$sheet = new ReflectionMethod( Static_Site_Importer_Original_Html_Import::class, 'added_css' );
$row = static fn( string $style, string $media = '' ) => array( 'style' => $style, 'media' => $media, 'state' => '' );
$css = wp_strip_all_tags( $sheet->invoke( null, array(
	'title' => array( $row( 'font-weight:300' ) ),
	'heading' => array( $row( 'font-weight:401', '(width <= 600px)' ), $row( 'font-family:"{Example}"' ), $row( 'font-weight:600' ) ),
) ) );
$assert( ! str_contains( $css, '401' ) && ! str_contains( $css, 'Example' ) && str_contains( $css, ':is(h1,.wp-block-post-title):not(.wp-block-query *,.wp-block-post-template *){font-weight:300}' ) && str_contains( $css, 'font-weight:600' ), 'leave out values that are not plain declarations and keep the title and headings distinct' );
$assert( str_contains( $css, ':is(.wp-block-query,.wp-block-post-template) .wp-block-post-title{font-weight:600}' ), 'listed titles take the heading style' );
$paragraph = '<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->';
$header = '<!-- wp:template-part {"slug":"header","area":"header"} /-->';
$middle = $paragraph . $header . str_replace( 'First', 'Last', $paragraph );
wp_update_post( wp_slash( array( 'ID' => $plain, 'post_content' => $middle ) ) );
$assert( preg_match( '~First.*<header.*Last~s', $show( $plain ) ), 'a template part can stand between two paragraphs' );
update_post_meta( $plain, '_wp_page_template', 'no-header-footer' );
wp_update_post( wp_slash( array( 'ID' => $plain, 'post_content' => '<!-- wp:group --><div class="wp-block-group">' . $middle . '</div><!-- /wp:group -->' ) ) );
$seen = $show( $plain );
$assert( ! str_contains( $seen, '<header' ) && preg_match( '~First.*Last~s', $seen ), 'the bare template drops nested parts and keeps their siblings' );
delete_post_meta( $plain, '_wp_page_template' );
wp_update_post( array( 'ID' => $plain, 'post_content' => str_replace( 'First', 'Plain words', $paragraph ) ) );
$kept = $run( '$b=parse_blocks(\'<!-- wp:html {"metadata":{"name":"Section"}} --><section>Edited</section><!-- /wp:html -->\'); $out=[]; foreach([["header"],["footer"],["header","footer"]] as $areas){$f=["made_of"=>["core/html"],"parts"=>array_combine($areas,$areas)]; $out[]=imported_design_with_parts($b,$f)===$b;} echo wp_json_encode($out);' );
$assert( array( true, true, true ) === $kept, 'removing the only header, only footer or both keeps the edited section alone' );
$original = get_post_field( 'post_content', $members, 'raw' );
$without = preg_replace( '/<!-- wp:template-part \{[^}]*"area":"header"[^}]*\} \/-->/', '', $original );
wp_update_post( wp_slash( array( 'ID' => $members, 'post_content' => $without ) ) );
$seen = $show( $members );
$assert( ! str_contains( $seen, '<header' ) && str_contains( $seen, '<footer' ), 'removing one part leaves it out' );
wp_update_post( array( 'ID' => $members, 'post_content' => get_post_field( 'post_content', $plain, 'raw' ) ) );
$seen = $show( $members );
$assert( 1 === substr_count( $seen, '<header' ) && 1 === substr_count( $seen, '<footer' ) && str_contains( $seen, 'class="imported-design-added"' ), 'replaced content has the shared parts and width' );
update_post_meta( $members, '_wp_page_template', 'no-header-footer' );
$seen = $show( $members );
$assert( ! str_contains( $seen, '<header' ) && ! str_contains( $seen, '<footer' ) && str_contains( $seen, 'Plain words' ), 'the bare template omits both parts' );
delete_post_meta( $members, '_wp_page_template' );
wp_update_post( wp_slash( array( 'ID' => $members, 'post_content' => $original ) ) );
$about = '~SECRET-(?:description|shared|data)~';
$assert( ! preg_match( $about, $show( $plain ) ) && ! preg_match( $about, $lost() ) && 3 === preg_match_all( $about, $show( $front ) ), 'but not what the home page says about itself' );
foreach ( array( array( 'post_status' => 'draft' ), array( 'post_status' => 'private' ), array( 'post_status' => 'publish', 'post_password' => 'hay' ) ) as $closed ) {
	wp_update_post( array( 'ID' => $front ) + $closed );
	$seen = $lost() . $show( $plain );
	$assert( ! str_contains( $seen, 'SECRET' ) && str_contains( $seen, '.a{color:red}' ) && str_contains( $seen, 'class="calm"' ) && preg_match( '~<main[^>]*>\s*<div class="imported-design-added">\s*<p[^>]*>Plain words~', $seen ), 'but only its looks from one that is not: ' . wp_json_encode( $closed ) . $seen );
}
wp_update_post( array( 'ID' => $front, 'post_status' => 'publish', 'post_password' => '' ) );
$writer = wp_insert_user( array( 'user_login' => 'writer', 'user_pass' => wp_generate_password(), 'role' => 'contributor' ) );
$edited = static fn( int $user, int $post ) => wp_json_encode( $run( 'define("WP_ADMIN",true); wp_set_current_user(' . $user . '); $_GET["post"]="' . $post . '"; echo wp_json_encode(imported_design_edited_frame());' ) );
$assert( ! str_contains( $edited( $writer, $members ), 'ONLY-members' ) && ! str_contains( $edited( $writer, $members ), 'SECRET' ) && str_contains( $edited( 1, $members ), 'ONLY-members' ), 'in the editor only who may edit a page sees it: ' . $edited( $writer, $members ) );
$drawn = $run( 'echo wp_json_encode(imported_design_locked_frame(array("sprite"=>"<svg>x</svg>","main"=>array("open"=>"<main data-a=1>","close"=>"</main>"))+imported_design_frame()));' );
$assert( '' === $drawn['sprite'] && ! str_contains( $drawn['main']['open'], 'data-a' ), 'the drawings of a page are not its looks' );

// Forms, whatever way their HTML is written.
$ask  = $id( 'ask' );
$seen = $show( $ask, $jetpack );
$assert( preg_match( '~<FORM [^>]*data-send="wordpress"~', $seen ) && str_contains( $seen, 'name="contact-form-hash"' ), 'a form written in capitals is connected: ' . $seen );
$assert( str_contains( $seen, 'name="size" value="Small"' ) || str_contains( $seen, 'value="Small" type="radio" name="size"' ), 'a choice without a value has its label as value' );
preg_match( '~name="imported-design-form" value="([^"]*)"~', $seen, $mark );
$sent = $run( '$_POST=array("imported-design-form"=>' . var_export( html_entity_decode( $mark[1] ), true ) . ',"contact-form-hash"=>"hash1","imported-design-asked"=>"[\\"guest[]\\",[\\"note\\"]]","slot"=>"2","guest"=>"x"); imported_design_receive_form("mail=a%40b.c&name=Ada&slot=3&when=Tue&size=Large&guests=0&kind=Two&guest%5B%5D=Bo&guest%5B%5D=Cy&note=a%26b&empty=&imported-design-form=x&contact-form-id=1"); echo wp_json_encode(wp_unslash($_POST));' );
$assert( '3' === $sent['f-slot'] && 'Tue' === $sent['f-when'] && 'Large' === $sent['f-size'] && '0' === $sent['f-guests'], 'hidden and read-only fields are sent: ' . wp_json_encode( $sent ) );
$assert( "guest[]: Bo, Cy\nnote: a&b" === $sent['imported-design-other'], 'so is what the design\'s script added' );
$sent = $run( '$_POST=array("imported-design-form"=>' . var_export( html_entity_decode( $mark[1] ), true ) . ',"contact-form-hash"=>"hash1","imported-design-asked"=>"[\\"slot\\",\\"when[]\\"]"); imported_design_receive_form("slot=3&size=Large&slot=9&slot=10&when=Tue&when%5B%5D=Wed&imported-design-form=x"); echo wp_json_encode(wp_unslash($_POST));' );
$assert( '3' === $sent['f-slot'] && 'Tue' === $sent['f-when'] && "slot: 9, 10\nwhen: Wed" === $sent['imported-design-other'], 'more values than the form has fields of that name are kept as well: ' . wp_json_encode( $sent ) );
// A button has no say in where the message goes or how, and one without a field that can be read is not taken.
$html = $run( $jetpack . 'echo wp_json_encode(imported_design_connect_forms(' . var_export( '<form data-send="wordpress"><input name="a"><button formaction="/api/ask" formmethod="get">Ask</button><input type="submit" formenctype="multipart/form-data" FORMTARGET="_blank"></form>', true ) . '));' );
$assert( str_contains( $html, 'contact-form-hash' ) && ! preg_match( '~\sform(?:action|method|enctype|target)~i', $html ), 'a button does not send the form elsewhere: ' . $html );
foreach ( array( '' => false, 'imported-design-form=x&action=grunion-contact-form' => false, 'a=&imported-design-form=x' => true ) as $body => $taken ) {
	$assert( $taken === $run( '$_POST=$_REQUEST=array("action"=>"grunion-contact-form","imported-design-form"=>"x"); imported_design_receive_form(' . var_export( $body, true ) . '); echo wp_json_encode(isset($_POST["action"],$_REQUEST["action"]));' ), 'a message without fields is refused: ' . $body );
}

// While nothing can receive a form it looks the same, and is marked so that the page tells whoever sends it.
foreach ( array( 'without Jetpack Forms' => '', 'without a form it knows' => str_replace( 'contact-form-hash', 'other', $jetpack ) ) as $when => $before ) {
	$seen = $show( $ask, $before );
	$assert( preg_match( '~<FORM (?=[^>]*data-unsent="Your message was not sent\.[^"]*")(?=[^>]*data-unsent-close="Close")[^>]*ACTION="/go"~', $seen ) && ! preg_match( '~data-send=|contact-form-hash|name="imported-design-form"~', $seen ) && str_contains( $seen, 'message.js' ) && str_contains( $seen, 'dataset.unsent' ), $when . ' the visitor will be told: ' . $seen );
}
$html = $run( 'echo wp_json_encode(imported_design_connect_forms("<form data-send=\"wordpress\"><input type=\"password\" name=\"p\"></form><form id=\"sum\"><input name=\"n\"></form>"));' );
$assert( ! str_contains( $html, 'data-unsent' ), 'a form that is left alone stays with the design: ' . $html );

// Names that look alike, lists the design's script makes longer, and boxes with a value for when they are empty.
$take = static function ( string $form, string $sent, string $asked = '' ) use ( $run, $jetpack ) {
	$html = $run( $jetpack . 'echo wp_json_encode(imported_design_connect_forms(' . var_export( '<form data-send="wordpress">' . $form . '</form>', true ) . '));' );
	preg_match( '~name="imported-design-form" value="([^"]*)"~', $html, $mark );
	return $run( '$_POST=array("action"=>"grunion-contact-form","imported-design-form"=>' . var_export( html_entity_decode( $mark[1] ), true ) . ',"contact-form-hash"=>"hash1","imported-design-asked"=>' . var_export( $asked, true ) . '); $_REQUEST=$_POST; imported_design_receive_form(' . var_export( $sent . '&imported-design-form=x&action=grunion-contact-form', true ) . '); echo wp_json_encode(wp_unslash($_POST)+array("asked"=>$_REQUEST["action"]??null));' );
};
$guests = $take( '<input name="guest[]">', 'guest%5B%5D=Ann&guest%5B%5D=Bo&guest%5B%5D=Cy', '["guest[]"]' );
$assert( 'Ann' === $guests['f-guest'] && 'guest: Bo, Cy' === $guests['imported-design-other'], 'a field the script copies keeps every value: ' . wp_json_encode( $guests ) );
// The theme's script says which fields there were, without the secret ones. What it does not name is not kept, and the owner is told.
foreach ( array( '["a","row"]', '', '{"pin":1}' ) as $asked ) {
	$made = $take( '<input name="a">', 'a=x&pin=s3cret&a=s3cond&row=7', $asked );
	$assert( 'x' === $made['f-a'] && ! str_contains( wp_json_encode( $made ), 's3cret' ) && str_contains( $made['imported-design-other'], 'pin: ' ) && ( '["a","row"]' === $asked ) === str_contains( $made['imported-design-other'], 'row: 7' ), 'a field nobody vouches for is named without its value: ' . wp_json_encode( $made ) );
}
$box = '<input type="hidden" name="ok" value="0"><input type="checkbox" name="ok" value="1">';
$on  = $take( $box, 'ok=0&ok=1' );
$off = $take( $box, 'ok=0' );
$assert( '1' === $on['f-ok'] && '' === $on['imported-design-other'] && empty( $off['f-ok'] ) && '' === $off['imported-design-other'], 'a box and its value for when it is empty are one answer: ' . wp_json_encode( array( $on, $off ) ) );

// A card number is neither stored nor mailed, wherever it is written. The numbers are those card companies give for tests.
foreach ( array( 'a=4242+4242-4242+4242', 'credit_card=4242424242424242', 'a=x&a=378282246310005', 'a=30569309025904', 'rows%5B%5D=5555555555554444' ) as $sent ) {
	$card = $take( '<input name="a"><input name="b">', $sent . '&b=Hello' );
	$assert( ! isset( $card['action'] ) && ! isset( $card['asked'] ) && ! preg_match( '~4242|5555|3782|3056~', wp_json_encode( $card ) ) && 'Hello' === $card['f-b'], 'a card number is not sent: ' . wp_json_encode( $card ) );
}
foreach ( array( 'a=4242424242424241', 'a=490154203237518', 'a=1767225600007', 'a=0049+1512+3456785', 'a=%2B44+20+7946+0958', 'a=2026-01-02', 'a=My+number+is+12' ) as $sent ) {
	$assert( 'grunion-contact-form' === $take( '<input name="a">', $sent )['action'], 'other numbers are: ' . $sent );
}
$shown = $show( $ask, $jetpack . '$_POST=array("imported-design-form"=>"x","contact-form-hash"=>"hash1","action"=>"grunion-contact-form"); imported_design_receive_form("mail=a%40b.c&x=4242424242424242&imported-design-form=x"); ' );
$assert( str_contains( $shown, 'card number' ) && ! str_contains( $shown, 'Thank you' ), 'and the visitor is told: ' . $shown );
$codes = $run( $jetpack . 'imported_design_connect_forms(' . var_export( $seen = get_post( $ask )->post_content, true ) . '); echo wp_json_encode($GLOBALS["codes"]);' );
$assert( 1 === count( $codes ) && str_contains( $codes[0], 'id="f-slot"' ) && str_contains( $codes[0], 'id="f-when"' ) && str_contains( $codes[0], 'options="Small,Large"' ) && str_contains( $codes[0], 'options="0,2"' ) && str_contains( $codes[0], 'id="imported-design-other"' ), 'Jetpack knows them all: ' . $codes[0] );

$line = static fn( string $other ) => $run( '$_POST=array("imported-design-form"=>"x","imported-design-other"=>"' . $other . '"); add_shortcode("contact-field",fn($a)=>$a["id"]); echo wp_json_encode(do_shortcode("[contact-field id=\"f-a\"/][contact-field id=\"imported-design-other\"/]"));' );
$assert( 'f-a' === $line( '' ) && 'f-aimported-design-other' === $line( 'x' ), 'a message without other details has no line for them' );

// A message that was refused says so, with what was written still there, and only at its own form.
$post  = static fn( string $hash, array $fields = array() ) => '$_POST=json_decode(' . var_export( wp_json_encode( $fields + array( 'imported-design-form' => 'x', 'contact-form-hash' => $hash ) ), true ) . ',true); ';
$said  = static fn( string $html ) => preg_match_all( '~data-message[^>]*>([^<]*)<~', $html, $lines ) ? $lines[1] : array();
$shown = $show( $ask, $jetpack . $post( 'hash1', array( 'f-name' => 'Ada', 'f-kind' => 'Two', 'f-size' => 'Large' ) ) );
$assert( array( 'Your message was not sent. Please try again.' ) === $said( $shown ), 'a refusal without a reason is told: ' . wp_json_encode( $said( $shown ) ) );
$assert( str_contains( $shown, '<b>Ready</b></div>' ) && preg_match( '~<option selected>Two~', $shown ) && preg_match( '~<input[^>]*checked[^>]*value="Large"|<input[^>]*value="Large"[^>]*checked~', $shown ) && str_contains( $shown, 'value="Ada"' ), 'the design\'s own status box stays whole and the answers are kept: ' . $shown );
$shown = $show( $id( 'twice' ), $jetpack . $post( 'hash2' ) );
preg_match_all( '~<form\b.*?</form>~s', $shown, $forms );
$assert( array() === $said( $forms[0][0] ) && array( 'Your message was not sent. Please try again.' ) === $said( $forms[0][1] ), 'of two forms alike only the one that was sent says so' );
preg_match_all( '~<form\b[^>]*\bid="([^"]+)"~', $shown, $names );
$assert( 2 === count( array_unique( $names[1] ) ), 'and each has a name of its own' );

$group = $run( 'echo wp_json_encode(array_column(imported_design_form_fields("<form><input type=\"radio\" name=\"r\" value=\"1\"><input type=\"radio\" name=\"r\" value=\"2\" required></form>"),"required"));' );
$assert( array( true ) === $group, 'a choice is required when any part of it says so' );

// What must not be sent, or cannot be received, is not connected.
foreach ( array( '<input type="PASSWORD" name="p">', '<input type="file" name="p">', '<input name="p" autocomplete="billing cc-number">', '<select name="p" autocomplete="cc-exp-month"></select>', '<input name="p" autocomplete="username">', '<input name="cardNumber">', '<input name="p" placeholder="1234 5678 9012 3456">', '<input name="p"><button formaction="//elsewhere.test/x">Go</button>' ) as $field ) {
	$html = $run( $jetpack . 'echo wp_json_encode(imported_design_connect_forms(' . var_export( '<form data-send="wordpress">' . $field . '</form>', true ) . '));' );
	$assert( '<form >' . $field . '</form>' === $html, 'not connected: ' . $field );
}
foreach ( array( 'https://elsewhere.test/x', ' //elsewhere.test/x', home_url( '/x' ), 'mailto:a@example.com', '/x', '' ) as $place => $address ) {
	$html = $run( $jetpack . 'echo wp_json_encode(imported_design_connect_forms(' . var_export( '<form data-send="wordpress" action="' . $address . '"><input name="p"></form>', true ) . '));' );
	$assert( $place > 1 === str_contains( $html, 'contact-form-hash' ) && ( $place > 1 || str_contains( $html, 'action="' . $address . '"' ) ), 'a form someone marked goes to WordPress only when it does not go to another site: ' . $html );
}
$html = '<!-- <form data-send="wordpress"> --><form data-send=\'wordpress\' title="a > b"><textarea name="t"></form></textarea><input name="a"></form>';
$made = $run( $jetpack . 'echo wp_json_encode(imported_design_connect_forms(' . var_export( $html, true ) . '));' );
$assert( 1 === substr_count( $made, 'contact-form-hash' ) && str_contains( $made, '<input name="a"><span' ), 'a form ends where it ends for a browser: ' . $made );

// A form is sent to the address being shown, whichever article a list has at hand, and is checked where the design checks it.
foreach ( array( '/page/2/?s=a%20b&contact-form-sent=3&_wpnonce=x' => '/page/2/?s=a+b#', '//elsewhere.test/x' => '/elsewhere.test/x#', '/%0a/elsewhere.test/x' => '/elsewhere.test/x#', '/%0d%0a/elsewhere.test/x' => '/elsewhere.test/x#', '/\\/elsewhere.test/x' => '/elsewhere.test/x#', '/^/elsewhere.test/x' => '/elsewhere.test/x#' ) as $asked => $action ) {
	$html = $run( $jetpack . '$_SERVER["REQUEST_URI"]=' . var_export( $asked, true ) . '; echo wp_json_encode(imported_design_connect_forms(' . var_export( '<form data-send="wordpress" novalidate><input name="a" required></form>', true ) . '));' );
	$assert( str_contains( $html, 'action="' . $action . 'form-' ) && preg_match( '~<form[^>]* novalidate~', $html ), 'sent to the address being shown: ' . $html );
}

foreach ( array( '&#9;', '&#x9;', '&amp;#9;', '&Tab;', '&#10' ) as $gone ) {
	$html = $run( $jetpack . '$_SERVER["REQUEST_URI"]=' . var_export( "/$gone/elsewhere.test/x", true ) . '; echo wp_json_encode(imported_design_connect_forms(' . var_export( '<form data-send="wordpress"><input name="a"></form>', true ) . '));' );
	preg_match( '~action="([^"]*)"~', $html, $found );
	$assert( ! preg_match( '~^[/\\\\]{2}~', preg_replace( '~[\t\r\n]~', '', html_entity_decode( $found[1], ENT_QUOTES | ENT_HTML5 ) ) ), 'no address turns into another site: ' . $found[1] );
}

// What nobody could fill in does not stop a message: the page says which fields it showed.
$needed = static fn( string $form, array $post ) => $run( '$_POST=json_decode(' . var_export( wp_json_encode( $post + array( 'imported-design-form' => 'x' ) ), true ) . ',true); echo wp_json_encode(shortcode_atts(array("required"=>""),array("id"=>"f-a","imported"=>"' . $form . '","required"=>"1"),"contact-field")["required"]);' );
foreach ( array( 'text', 'choice' ) as $form ) {
	$assert( '' === $needed( $form, array( 'f-a' => '', 'imported-design-asked' => '["b"]' ) ), 'a hidden ' . $form . ' is not required' );
	$assert( '1' === $needed( $form, array( 'f-a' => '', 'imported-design-asked' => '["a","b"]' ) ), 'one that is shown is: ' . $form );
}
$assert( '1' === $needed( 'choice', array() ) && '' === $needed( 'text', array() ) && '1' === $needed( 'text', array( 'f-a' => '' ) ), 'without that word a field that was sent is required' );

// Shortcodes do not run in what is told to the visitor.
$shown = $show( $ask, 'add_shortcode("ran",fn()=>"RAN"); $GLOBALS["refuse"]="Not [ran]"; ' . $jetpack . $post( 'hash1' ) );
$assert( array( 'Not [ran]' ) === $said( $shown ), 'an error is shown as it is: ' . wp_json_encode( $said( $shown ) ) );

// A page the design does not have has none of its sections, so those links go to the home page.
$links = static fn( string $html ) => preg_match_all( '~<a\b[^>]*href="([^"]*#[^"]*)"~', strstr( $html, '</nav>', true ), $found ) ? $found[1] : array();
$list  = static fn( string $query ) => (string) $run( 'wp_set_current_user(0); wp(' . var_export( $query, true ) . '); echo wp_json_encode(do_blocks(file_get_contents(get_theme_file_path("templates/index.html"))));' );
$away  = array( home_url( '/' ) . '#where', '#menu', '#main', '#foot' );
$later = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Later', 'post_content' => '<!-- wp:paragraph --><p>Later</p><!-- /wp:paragraph -->' ) ) );
$assert( $away === $links( $show( $later ) ), 'on a page made later: ' . wp_json_encode( $links( $show( $later ) ) ) );
$assert( $away === $links( $list( 's=barn' ) ) && $away === $links( $list( 'error=404' ) ), 'on a search and a page not found' );
wp_update_post( array( 'ID' => $later, 'post_content' => '<!-- wp:heading {"anchor":"where"} --><h2 class="wp-block-heading" id="where">Here</h2><!-- /wp:heading -->' ) );
$assert( '#where' === $links( $show( $later ) )[0], 'not when the page has that section itself' );
$assert( '#where' === $links( $show( $home ) )[0] && str_contains( file_get_contents( get_theme_file_path( 'parts/header.html' ) ), 'href="#where"' ), 'the home page and the saved header stay as they are' );

echo "Original HTML visitors passed.\n";
