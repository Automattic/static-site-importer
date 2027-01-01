<?php
/** The import mode that keeps a design's own HTML, through the public ability. @package StaticSiteImporter */
wp_set_current_user( 1 );
$assert = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . "\n";
};
// Each step is a request of its own, as it is on a site.
$fresh  = static fn( string $code ) => json_decode( WP_CLI::runcommand( 'eval ' . escapeshellarg( 'wp_set_current_user(1); ' . $code ), array( 'return' => 'stdout', 'launch' => true ) ), true );
$import = static fn( array $request ) => $fresh( 'do_action("wp_abilities_api_categories_init"); do_action("wp_abilities_api_init"); $r=wp_get_ability("static-site-importer/import")->execute(json_decode(' . var_export( wp_json_encode( $request ), true ) . ',true)); echo wp_json_encode(is_wp_error($r)?array("success"=>false,"error"=>array("code"=>$r->get_error_code(),"message"=>$r->get_error_message())):$r);' );
// Spaces left inside a tag mean nothing to a browser.
$show   = static fn( int $id, string $before = '' ) => preg_replace( '~\s+(?=>)~', '', (string) $fresh( $before . ' wp("page_id=' . $id . '"); ob_start(); include apply_filters("template_include",get_page_template()); echo wp_json_encode(ob_get_clean());' ) );
$count  = static fn() => count( get_posts( array( 'post_type' => array( 'page', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1 ) ) );

$png    = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$header = '<header class="top"><nav><a href="index.html">Home</a><a href="visit.html">Visit</a></nav></header>';
$footer = '<footer><p>See you soon</p></footer>';
$files  = array(
	array( 'path' => 'index.html', 'content' => '<!doctype html><html lang="en"><head><title>Little Mill</title><link rel="stylesheet" href="css/site.css"></head><body class="home">' . $header . '<main><section class="hero"><h1>Fresh bread</h1><p>Baked -- "daily" &amp; sold here</p><img src="img/dot.png" alt="Dot" class="round"></section><section><p>Odd' . "<!--\x01 wp:rss {\"feedURL\":\"x\"} /--><!--\x00 wp:rss /--><!--\x0B wp:rss /-->" . '<!--\\0 wp:rss /--></p></section></main>' . $footer . '<script>if (1 && 2) window.x = "img/dot.png";</script></body></html>' ),
	array( 'path' => 'visit.html', 'content' => '<!doctype html><html lang="en"><head><title>Visit us</title></head><body>' . $header . '<main><section><h2>Ask</h2><form action="mailto:mill@example.com"><label for="n">Your name</label><input id="n" name="name" required><label><input type="checkbox" name="day" value="Mon">Monday</label><label><input type="checkbox" name="day" value="Tue">Tuesday</label><button>Send</button></form><p class="fine">Demo only. Nothing is sent.</p><form id="cost"><input name="hours"><input name="people"><button>Calculate</button></form></section></main>' . $footer . '</body></html>' ),
	array( 'path' => 'css/site.css', 'content' => '.hero{color:red}.round{border-radius:9px}' ),
	array( 'path' => 'img/dot.png', 'content_base64' => $png ),
);
$request = array(
	'operation'             => 'apply',
	'conversion'            => 'original_html',
	'slug'                  => 'little-mill',
	'activate'              => true,
	'allow_missing_jetpack' => true,
	'source'                => array(
		'type'       => 'files',
		'entrypoint' => 'index.html',
		'files'      => $files,
	),
);

$bad = $import( array( 'conversion' => 'pictures' ) + $request );
$assert( empty( $bad['success'] ) && str_contains( wp_json_encode( $bad ), 'conversion' ), 'an unknown conversion is refused' );

// An address someone else uses: nothing is written.
$taken  = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Owner', 'post_name' => 'visit', 'post_status' => 'publish', 'post_content' => 'Mine' ) );
$before = $count();
$result = $import( $request );
$assert( empty( $result['success'] ) && str_contains( wp_json_encode( $result ), 'static_site_importer_original_html_address_taken' ), 'a page of the owner is not replaced' );
$assert( $before === $count() && ! is_dir( get_theme_root() . '/little-mill' ) && 'Mine' === get_post( $taken )->post_content, 'a refused import writes nothing' );
wp_delete_post( $taken, true );

// Over the web this mode asks for the same permissions as any other import.
$web    = static fn( string $lacks ) => json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=512M -r ' . escapeshellarg( '$_SERVER["HTTP_HOST"]="localhost"; $_SERVER["REQUEST_URI"]="/"; require ' . var_export( ABSPATH . 'wp-load.php', true ) . '; wp_set_current_user(1); add_filter("user_has_cap",fn($c)=>array_diff_key($c,array(' . var_export( $lacks, true ) . '=>1))); echo wp_json_encode(Static_Site_Importer_Canonical_Import_Service::import(json_decode(' . var_export( wp_json_encode( $request ), true ) . ',true)));' ) ), true );
$before = $count();
foreach ( array( 'install_themes', 'manage_options', 'publish_pages' ) as $lacks ) {
	$result = $web( $lacks );
	$assert( empty( $result['success'] ) && str_contains( wp_json_encode( $result ), 'requires the ' . $lacks . ' capability' ), 'nobody imports without ' . $lacks . ': ' . substr( wp_json_encode( $result['error'] ?? $result ), 0, 300 ) );
}
$assert( $before === $count() && ! is_dir( get_theme_root() . '/little-mill' ), 'and nothing is written' );

// A page changed while it is saved: everything is put back.
$theme = get_option( 'stylesheet' );
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php add_filter( "wp_insert_post_data", function ( $d ) { if ( "visit" === $d["post_name"] ) { $d["post_content"] .= "x"; } return $d; } );' );
$before = $count();
$result = $import( $request );
unlink( WPMU_PLUGIN_DIR . '/meddle.php' );
wp_cache_flush();
$assert( empty( $result['success'] ) && str_contains( wp_json_encode( $result ), 'static_site_importer_original_html_page_changed' ), 'a changed page stops the import' );
$assert( $before === $count() && ! is_dir( get_theme_root() . '/little-mill' ) && get_option( 'stylesheet' ) === $theme, 'a stopped import is undone' );

$result = $import( $request );
$assert( ! empty( $result['success'] ), 'the import succeeds: ' . wp_json_encode( $result['error'] ?? null ) );
wp_cache_flush();
$home  = (int) get_option( 'page_on_front' );
$visit = get_page_by_path( 'visit' );
$text  = get_post( $home )->post_content;
$assert( 'little-mill' === get_option( 'stylesheet' ) && 'page' === get_option( 'show_on_front' ) && $visit instanceof WP_Post, 'theme, home page and pages are in place' );
$assert( str_contains( $text, '<!-- wp:html' ) && str_contains( $text, '<!-- wp:heading' ) && str_contains( $text, '<!-- wp:image {"id":' ) && ! str_contains( $text, '<script' ) && ! str_contains( $text, '&&' ), 'sections hold core blocks and no code' );
// Someone without unfiltered_html saves the page again: WordPress filters it, which takes some characters out.
$saved = (string) wp_unslash( wp_filter_post_kses( wp_slash( $text ) ) );
$assert( str_contains( $text, 'Odd' ) && '' !== $saved && ! preg_match( '~<!--\s+wp:rss~', $text . $saved ), 'no comment of the design becomes a block when the page is filtered: ' . strstr( $saved, 'Odd' ) );
$assert( is_file( get_theme_file_path( 'parts/header.html' ) ) && is_file( get_theme_file_path( 'assets/css/site.css' ) ), 'header, footer and styles are files of the theme' );
$assert( 'pass' === ( $result['result']['quality']['status'] ?? 'pass' ) && empty( $result['result']['quality']['fallback_count'] ), 'kept HTML is not reported as a failed conversion' );
$assert( str_contains( wp_json_encode( $result['diagnostics'] ?? array() ), 'original_html_forms_not_connected' ), 'a form nobody receives is reported' );

$page = $show( $home );
$assert( str_contains( $page, '<section class="hero"><h1>Fresh bread</h1><p>Baked -- "daily" &amp; sold here</p><img' ) && str_contains( $page, 'if (1 && 2) window.x' ), 'the page is shown as the design wrote it' );
$assert( 1 === substr_count( $page, '<header' ) && ! str_contains( $page, 'wp-block-template-part' ) && str_contains( $page, 'href="/visit/"' ), 'the shared header is shown with working links' );
$form = $show( $visit->ID );
$assert( 1 === preg_match( '~<form (?=[^>]*data-unsent="Your message was not sent)[^>]*action="mailto:mill@example.com"~', $form ) && str_contains( $form, '<label for="n">Your name</label><input id="n" name="name" required>' ), 'without Jetpack Forms the form looks as it was, and will say that nothing is sent' );
$assert( str_contains( $form, '<p class="fine">Demo only. Nothing is sent.</p>' ), 'and so does the notice that nothing is sent' );
$assert( str_contains( $form, '<form id="cost">' ) && str_contains( wp_json_encode( $result['diagnostics'] ?? array() ), 'original_html_form_left_alone' ), 'a calculator keeps to itself and is reported' );
$points = array_filter( $result['diagnostics'] ?? array(), static fn( array $row ): bool => isset( $row['advice'] ) );
$assert( array( 'visit.html', 'form#cost' ) === array( reset( $points )['source_path'] ?? '', reset( $points )['selector'] ?? '' ), 'the report says where it is and what can be done: ' . wp_json_encode( $points ) );
$assert( is_file( get_theme_file_path( 'message.js' ) ), 'the theme can show what became of a message' );
$assert( is_file( get_theme_file_path( 'review.js' ) ), 'the theme can send a form from the design\'s own review' );
$fields = $fresh( 'echo wp_json_encode(imported_design_form_fields(' . var_export( $visit->post_content, true ) . '));' );
$assert( 'Your name' === $fields['f-name']['label'] && $fields['f-name']['required'] && array( 'Mon', 'Tue' ) === $fields['f-day']['options'], 'the form\'s fields are read from its HTML' );

// A field the design's script switched off is not sent, so it is not asked for. An empty one still is.
$sent  = static fn( array $post, string $name, string $kind = 'text' ) => $fresh( '$_POST=wp_slash(json_decode(' . var_export( wp_json_encode( $post ), true ) . ',true)); $a=shortcode_atts(array("id"=>null,"required"=>null),array("id"=>"f-' . $name . '","required"=>"1")+(' . var_export( '' !== $kind, true ) . '?array("imported"=>"' . $kind . '"):array()),"contact-field"); echo wp_json_encode($a["required"]);' );
$ours  = array( 'imported-design-form' => '' );
$asked = static fn( string ...$names ) => array( 'imported-design-asked' => wp_json_encode( $names ) );
$assert( '' === $sent( $ours, 'guests' ) && '1' === $sent( $ours + array( 'f-guests' => '' ), 'guests' ), 'a field switched off is not required, an empty one is' );
$assert( '' === $sent( $ours + $asked( 'day[]' ), 'meal', 'choice' ) && '1' === $sent( $ours + $asked( 'day[]', 'meal' ), 'meal', 'choice' ) && '1' === $sent( $ours + $asked( 'day[]' ), 'day', 'choice' ), 'a choice switched off is not required, one nobody made is' );
$assert( '' === $sent( $ours + array( 'f-guests' => '0' ), 'guests', 'choice' ), 'an answer of 0 is an answer' );
$assert( '1' === $sent( $ours, 'meal', 'choice' ) && '1' === $sent( array(), 'guests' ) && '1' === $sent( $ours, 'guests', '' ), 'nothing else is asked less' );
$named = $fresh( 'echo wp_json_encode(array_column(imported_design_form_fields("<form><label>Food<select name=\"food\"><option>Pie</option><option>Soup</option></select></label><label>Words <b>for us</b><textarea name=\"w\">Hello</textarea></label></form>"),"label"));' );
$assert( array( 'Food', 'Words for us' ) === $named, 'a field is named by its label without its own choices: ' . wp_json_encode( $named ) );

// Nothing a visitor fills in is lost: fields without a name, with the same name, or with names that look alike.
$lost = $fresh( '$f="<form><input type=\"email\" name=\"mail\"><label>Your words<textarea></textarea></label><input name=\"\" placeholder=\"Town\"><input name=\"Guest\"><input name=\"guest\"><input name=\"guest\"></form>"; $f=imported_design_name_fields($f); echo wp_json_encode(array($f,array_map(fn($x)=>array($x["label"],$x["type"]),imported_design_form_fields($f))));' );
$assert( str_contains( $lost[0], '<textarea name="field-2">' ) && array( 'Your words', 'textarea' ) === ( $lost[1]['f-field-2'] ?? null ) && array( 'Town', 'text' ) === ( $lost[1]['f-field-3'] ?? null ), 'a field without a name gets one: ' . wp_json_encode( $lost ) );
$assert( 5 === count( $lost[1] ) && isset( $lost[1]['f-guest'] ), 'names that differ only in capitals stay two fields' );
$joined = $fresh( 'echo wp_json_encode(array(imported_design_sent_value("f-guest",array("Ann","","Bo"),array("+f-guest")),imported_design_sent_value("f-day",array("Mon","Tue"),array("*f-day")),imported_design_sent_value("f-ok",array("1","2"),array("f-ok"))));' );
$assert( array( array( 'Ann, Bo', array() ), array( array( 'Mon', 'Tue' ), array() ), array( '1', array( '2' ) ) ) === $joined, 'fields with the same name are all sent: ' . wp_json_encode( $joined ) );

// The message goes to the site's address of today, not to whoever imported the design.
$to = static fn( string $mark ) => $fresh( '$_POST=array("imported-design-form"=>' . $mark . ',"contact-form-hash"=>"hash"); add_filter("pre_option_admin_email",fn()=>"owner@example.com"); echo wp_json_encode(apply_filters("contact_form_to",array("importer@example.com"),array()));' );
$assert( array( 'owner@example.com' ) === $to( 'imported_design_sign_marks(array("f-day"),"hash")' ), 'the site\'s own address is used' );
$assert( array( 'importer@example.com' ) === $to( '"f-day"' ) && array( 'importer@example.com' ) === $to( 'null' ), 'other forms keep their address' );

$signed = static fn( string $hash ) => $fresh( '$m=imported_design_sign_marks(array("f-a","*f-day"),"one"); $_POST=array("contact-form-hash"=>"' . $hash . '","imported-design-form"=>$m); echo wp_json_encode(imported_design_marks());' );
$assert( array( 'f-a', '*f-day' ) === $signed( 'one' ) && array() === $signed( 'two' ), 'only what the theme itself wrote in this form counts' );

$refill = $fresh( 'define("IMPORTED_DESIGN_CANVAS",true); add_shortcode("hours",fn()=>"RAN"); $_POST["f-a"]="[hours] <b>"; $o=""; foreach(array("<textarea></textarea>","<input>") as $h){$t=new WP_HTML_Tag_Processor($h);$t->next_tag();imported_design_refill($t,"f-a","text");$o.=$t->get_updated_html();} echo wp_json_encode(array(do_shortcode($o),strtr(do_shortcode($o),array_flip(IMPORTED_DESIGN_BRACKETS))));' );
$assert( ! str_contains( $refill[0], 'RAN' ) && 2 === substr_count( $refill[1], '[hours]' ), 'a shortcode a visitor types is only text: ' . $refill[1] );

// Plugins add to a page where they expect to: in its content, once.
$adds  = 'add_filter("the_content",fn($c)=>is_singular()&&in_the_loop()&&is_main_query()?$c."<i>added</i>":$c); add_shortcode("hours",fn()=>"<i>9 to 5</i>");';
wp_update_post( wp_slash( array( 'ID' => $home, 'post_content' => str_replace( 'sold here', 'sold here [hours]', $text ) ) ) );
$page  = $show( $home, $adds );
$main  = substr( $page, (int) strpos( $page, '<main' ), (int) strpos( $page, '</main>' ) - (int) strpos( $page, '<main' ) );
$assert( 1 === substr_count( $page, '<i>added</i>' ) && str_contains( $main, '<i>added</i>' ) && str_contains( $main, 'sold here <i>9 to 5</i>' ), 'content filters and shortcodes work inside main' );

// A page made later has the design's header and footer.
$later = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Later', 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p class="wp-block-paragraph">New</p><!-- /wp:paragraph -->' ) );
$page  = $show( $later );
$assert( str_contains( $page, '<header class="top">' ) && str_contains( $page, 'See you soon' ) && str_contains( $page, 'New' ), 'a page made later gets the header and footer' );

// Again: only on request, and into the same pages.
$again = $import( $request );
$assert( empty( $again['success'] ) && str_contains( wp_json_encode( $again ), 'static_site_importer_original_html_theme_exists' ), 'a second import needs overwrite' );
$media = $count();
$again = $import( array( 'overwrite' => true ) + $request );
wp_cache_flush();
$assert( ! empty( $again['success'] ) && $home === (int) get_option( 'page_on_front' ) && $visit->ID === get_page_by_path( 'visit' )->ID && $media === $count(), 'overwriting updates the same pages and photos' );
$assert( $text === get_post( $home )->post_content, 'the same design gives the same content' );

// Names that meet: a file called home, a photo with a page's name, and names WordPress keeps for itself.
$page  = static fn( string $words ) => '<!doctype html><html><head><title>' . $words . '</title></head><body><main><p>' . $words . ' <a href="home.html">home</a> <a href="404.html">lost</a></p></main></body></html>';
$names = static function () use ( $fresh ): array {
	wp_cache_flush();
	$rows = $fresh( '$o=array(); foreach(get_posts(array("post_type"=>"page","post_status"=>"any","numberposts"=>-1,"meta_key"=>"_imported_design_page")) as $p){ if(str_contains((string)get_post_meta($p->ID,"_static_site_importer_provenance",true),"\"corner\"")){$o[get_post_meta($p->ID,"_imported_design_page",true)]=array($p->ID,wp_make_link_relative(get_permalink($p)),wp_strip_all_tags($p->post_content));} } ksort($o); echo wp_json_encode($o);' );
	return is_array( $rows ) ? $rows : array();
};
wp_delete_post( $home, true );
wp_insert_post( array( 'post_type' => 'attachment', 'post_title' => 'Offer', 'post_name' => 'offer', 'post_status' => 'inherit', 'post_mime_type' => 'image/png' ) );
$corner = array( 'slug' => 'corner', 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => $page( 'Front' ) ), array( 'path' => 'offer.html', 'content' => $page( 'Offer' ) ), array( 'path' => '404.html', 'content' => $page( 'Lost' ) ) ) ) ) + $request;
$result = $import( $corner );
$first  = $names();
$assert( ! empty( $result['success'] ) && '/offer/' === ( $first['offer.html'][1] ?? '' ) && '/404-2/' === ( $first['404.html'][1] ?? '' ), 'a photo\'s name and a reserved name do not stop an import: ' . wp_json_encode( array( $result['error'] ?? null, $first ) ) );
$corner['overwrite']         = true;
$corner['source']['files'][] = array( 'path' => 'home.html', 'content' => $page( 'Second' ) );
foreach ( array( 'a file called home joins the design', 'and is imported again' ) as $message ) {
	$result = $import( $corner );
	$second = $names();
	$assert( ! empty( $result['success'] ) && '/' === $second['index.html'][1] && '/home/' === ( $second['home.html'][1] ?? '' ) && $first['index.html'][0] === $second['index.html'][0], $message . ': ' . wp_json_encode( array( $result['error'] ?? null, $second ) ) );
}
$again = $import( array( 'slug' => 'corner-two' ) + $corner );
$assert( str_contains( wp_json_encode( $again ), 'static_site_importer_original_html_address_taken' ), 'another theme\'s pages are not replaced' );

// Over a site the normal conversion made: the importer's own pages are taken over, nobody else's.
$until = static function ( array $ask ) use ( $import ): array {
	for ( $turn = 0; $turn < 60; ++$turn ) {
		$made = $import( $ask );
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
	return $made;
};
$plain = static fn( string $words, string $links ) => '<!doctype html><html><head><title>' . $words . '</title></head><body><header><nav>' . $links . '</nav></header><main><section><h1>' . $words . '</h1><p>Some words about it.</p></section></main></body></html>';
$links = '<a href="index.html">Home</a><a href="team/index.html">Team</a>';
$swap  = array( 'slug' => 'swap', 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => $plain( 'Swap', $links ) ), array( 'path' => 'team/index.html', 'content' => $plain( 'Team', $links ) ) ) ) ) + $request;
$made  = $until( array( 'conversion' => 'blocks' ) + $swap );
$pages = static function (): array {
	wp_cache_flush();
	return array( (int) get_option( 'page_on_front' ), (int) ( get_page_by_path( 'team' )->ID ?? 0 ) );
};
$blocks = $pages();
$assert( ! empty( $made['success'] ) && 'swap' === get_option( 'stylesheet' ) && $blocks[1] > 0, 'the normal conversion makes the site first: ' . wp_json_encode( $made['error'] ?? $made['result']['status'] ?? null ) );
$old  = get_post( $blocks[1] );
$meta = get_post_meta( $blocks[1], '_static_site_importer_provenance', true );
update_post_meta( $blocks[1], '_static_site_importer_provenance', '' );
$swap['overwrite'] = true;
$result            = $import( $swap );
$assert( str_contains( wp_json_encode( $result ), 'static_site_importer_original_html_address_taken' ) && $blocks === $pages() && $old->post_content === get_post( $blocks[1] )->post_content, 'a page that is not marked as the importer\'s is not taken over' );
update_post_meta( $blocks[1], '_static_site_importer_provenance', wp_slash( $meta ) );
file_put_contents( WPMU_PLUGIN_DIR . '/meddle.php', '<?php add_filter( "wp_insert_post_data", function ( $d ) { if ( "team" === $d["post_name"] && str_contains( $d["post_content"], "wp:html" ) ) { $d["post_content"] .= "x"; } return $d; } );' );
$result = $import( $swap );
unlink( WPMU_PLUGIN_DIR . '/meddle.php' );
$assert( str_contains( wp_json_encode( $result ), 'original_html_page_changed' ) && $blocks === $pages() && $old->post_content === get_post( $blocks[1] )->post_content && $meta === get_post_meta( $blocks[1], '_static_site_importer_provenance', true ) && '' === get_post_meta( $blocks[1], '_imported_design_page', true ), 'a stopped take-over is undone' );
$result = $import( $swap );
$assert( ! empty( $result['success'] ) && $blocks === $pages() && str_contains( get_post( $blocks[1] )->post_content, 'wp:html' ) && $old->post_date === get_post( $blocks[1] )->post_date, 'pages of the normal conversion are taken over: ' . wp_json_encode( $result['error'] ?? null ) );
$result = $import( $swap );
$assert( ! empty( $result['success'] ) && $blocks === $pages(), 'and stay the same pages from then on' );
update_option( 'static_site_importer_protected_pages', array( (string) $blocks[1] ) );
$result = $import( $swap );
$assert( str_contains( wp_json_encode( $result ), 'static_site_importer_original_html_page_protected' ), 'a page the owner protects stops the import' );
delete_option( 'static_site_importer_protected_pages' );

// All pages share one header, whatever marks the design gives each. The front end keeps them.
$top = static function ( string $at, string $over = '' ): string {
	$item = static fn( string $file, string $name ): string => '<li' . ( $file === $at ? ' class="now"' : '' ) . '><a class="link' . ( $file === $at ? ' on" aria-current="page' : '' ) . '" href="' . $file . '">' . $name . '</a></li>';
	return '<header class="top' . $over . '"><a href="' . ( 'index.html' === $at ? '#start' : 'index.html' ) . '">Mill</a><nav><ul>' . $item( 'index.html', 'Home' ) . $item( 'bread.html', 'Bread' ) . $item( 'jam.html', 'Jam' ) . '</ul></nav></header>';
};
$marked = array( 'index.html' => $top( 'index.html', ' over' ), 'bread.html' => $top( 'bread.html' ), 'jam.html' => $top( 'jam.html' ), 'terms.html' => $top( '' ) );
$sheets = array();
$foot   = static fn( string $file ): string => '<footer><form id="news"><input type="email" name="mail"><button>Join</button></form><p class="copy' . ( 'index.html' === $file ? ' first' : '' ) . '">See you soon</p></footer>';
foreach ( $marked as $file => $html ) {
	$sheets[] = array( 'path' => $file, 'content' => '<!doctype html><html><head><title>' . $file . '</title></head><body>' . $html . '<main><section id="start"><h1>' . $file . '</h1><p>Words</p></section></main>' . ( 'terms.html' === $file ? '<footer><p>Other</p></footer>' : $foot( $file ) ) . '</body></html>' );
}
$result = $import( array( 'slug' => 'marks', 'source' => array( 'type' => 'files', 'entrypoint' => 'index.html', 'files' => $sheets ) ) + $request );
wp_cache_flush();
$rows = array_column( $result['diagnostics'] ?? array(), null, 'code' );
$assert( ! empty( $result['success'] ) && array( 'footer-terms.html', 'footer.html', 'header.html' ) === array_map( 'basename', glob( get_theme_file_path( 'parts/*.html' ) ) ), 'pages that mark their own link share one header: ' . wp_json_encode( $result['error'] ?? glob( get_theme_file_path( 'parts/*.html' ) ) ) );
$assert( array( 'terms.html' ) === ( $rows['original_html_parts_differ']['source_paths'] ?? null ) && '' !== ( $rows['original_html_parts_differ']['advice'] ?? '' ), 'a footer that differs is named with its page: ' . wp_json_encode( $rows['original_html_parts_differ'] ?? null ) );
// The same tags with the same attributes, in whatever order.
$tree = static function ( string $html ): array {
	$tags = array();
	$tag  = new WP_HTML_Tag_Processor( $html );
	while ( $tag->next_tag() ) {
		$has = array();
		foreach ( $tag->get_attribute_names_with_prefix( '' ) as $name ) {
			$has[ $name ] = $tag->get_attribute( $name );
		}
		ksort( $has );
		$tags[] = array( $tag->get_tag(), $has );
	}
	return $tags;
};
$top_of = static fn( string $html ): string => preg_match( '~<header.*</header>~s', $html, $found ) ? $found[0] : '';
$linked = static fn( string $html ): string => strtr( $html, array( '"index.html"' => '"/"', '"bread.html"' => '"/bread/"', '"jam.html"' => '"/jam/"' ) );
foreach ( $marked as $file => $html ) {
	$id   = 'index.html' === $file ? (int) get_option( 'page_on_front' ) : get_page_by_path( basename( $file, '.html' ) )->ID;
	$seen = $top_of( $show( $id ) );
	$assert( $tree( $linked( $html ) ) === $tree( $seen ), $file . ' shows its own marks: ' . $seen );
}
$seen = $top_of( $show( $later, '$_SERVER["REQUEST_URI"]="/later/";' ) );
$assert( $tree( $linked( $top( '' ) ) ) === $tree( $seen ), 'a page made later has no mark: ' . $seen );
// Someone adds a link to the shared header: every page has it, and its own mark.
$part = get_theme_file_path( 'parts/header.html' );
file_put_contents( $part, preg_replace( '~<li~', '<li><a href="/new/">New</a></li><li', file_get_contents( $part ), 1 ) );
foreach ( array( 'bread', 'jam' ) as $name ) {
	$seen = $top_of( $show( get_page_by_path( $name )->ID ) );
	$assert( str_contains( $seen, 'href="/new/"' ) && 1 === substr_count( $seen, 'class="now"' ) && 1 === preg_match( '~class="now"><a (?=[^>]*aria-current="page")(?=[^>]*class="link on")[^>]*href="/' . $name . '/"~', $seen ), 'a change to the menu reaches ' . $name . ': ' . $seen );
}

// Someone gives the shared header another class: each page keeps its own beside it.
file_put_contents( $part, str_replace( 'class="top"', 'class="top sticky"', file_get_contents( $part ) ) );
foreach ( array( 'index.html' => 'sticky top over', 'bread.html' => 'top sticky' ) as $file => $classes ) {
	$tag = new WP_HTML_Tag_Processor( $top_of( $show( 'index.html' === $file ? (int) get_option( 'page_on_front' ) : get_page_by_path( 'bread' )->ID ) ) );
	$tag->next_tag();
	$assert( array() === array_diff( explode( ' ', $classes ), explode( ' ', $tag->get_attribute( 'class' ) ) ) && substr_count( $classes, ' ' ) === substr_count( $tag->get_attribute( 'class' ), ' ' ), $file . ' keeps its own class beside a new one: ' . $tag->get_attribute( 'class' ) );
}
// A search has the address of the home page, but is not it. A page made later that is in the menu is marked there.
$list = static fn( string $query, string $address ): string => $top_of( (string) $fresh( '$_SERVER["REQUEST_URI"]=' . var_export( $address, true ) . '; wp(' . var_export( $query, true ) . '); echo wp_json_encode(do_blocks(file_get_contents(get_theme_file_path("templates/index.html"))));' ) );
$assert( '' !== $list( 's=words', '/?s=words' ) && ! str_contains( $list( 's=words', '/?s=words' ), 'aria-current' ), 'a search is not the home page: ' . $list( 's=words', '/?s=words' ) );
file_put_contents( $part, str_replace( 'href="/new/"', 'class="link" href="/later/"', file_get_contents( $part ) ) );
$seen = $top_of( $show( $later, '$_SERVER["REQUEST_URI"]="/later/";' ) );
$assert( 1 === substr_count( $seen, 'aria-current' ) && preg_match( '~<a (?=[^>]*aria-current="page")[^>]*href="/later/"~', $seen ), 'a page made later has its own link marked: ' . $seen );
// What the theme writes in a form of the footer is not counted among the design's tags.
$jetpack = 'eval("namespace Automattic\\\\Jetpack\\\\Forms\\\\ContactForm; class Contact_Form {}"); add_shortcode("contact-form",fn()=>"<form><input type=\"hidden\" name=\"contact-form-hash\" value=\"hash\"></form>"); ';
foreach ( array( '', $jetpack, $jetpack . '$_POST=array("imported-design-form"=>"x","contact-form-hash"=>"hash");' ) as $number => $before ) {
	$seen = (string) strstr( $show( (int) get_option( 'page_on_front' ), $before ), '<footer' );
	$assert( ( 2 === $number ) === str_contains( $seen, 'Please try again' ) && str_contains( $seen, '<p class="copy first">' ), 'the footer keeps the page\'s own class below its form (' . $number . '): ' . $seen );
}

// What the mode cannot do yet is done the normal way, and said.
$ask = array( 'operation' => 'plan' ) + $request;
for ( $turn = 0; $turn < 40; ++$turn ) {
	$plan = $import( $ask );
	if ( empty( $plan['success'] ) || empty( $plan['continuation'] ) ) {
		break;
	}
	$ask['source'] = array( 'type' => 'files', 'import_id' => $plan['import_id'] );
}
$assert( ! empty( $plan['success'] ) && str_contains( wp_json_encode( $plan ), 'static_site_importer_original_html_unavailable' ), 'a plan falls back to the normal conversion and says so' );
echo "Original HTML import passed.\n";
