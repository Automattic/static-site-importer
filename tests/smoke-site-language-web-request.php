<?php
/** A design in a language the site does not have yet is imported over the web, where WordPress loads no admin files. @package StaticSiteImporter */
$assert = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . "\n";
};

// What WordPress.org would send.
$pack = get_temp_dir() . 'ssi-en_GB.zip';
$zip  = new ZipArchive();
$zip->open( $pack, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'en_GB.po', "msgid \"\"\nmsgstr \"\"\n" );
$zip->addFromString( 'en_GB.mo', pack( 'V7', 0x950412de, 0, 0, 28, 28, 0, 28 ) );
$zip->close();

$request = array(
	'operation'                => 'apply',
	'slug'                     => 'bakery',
	'activate'                 => true,
	'materialize_dependencies' => false,
	'source'                   => array(
		'type'       => 'files',
		'entrypoint' => 'index.html',
		'files'      => array(
			array(
				'path'    => 'index.html',
				'content' => '<!doctype html><html lang="en-GB"><head><title>Bakery</title></head><body><main><h1>Fresh bread</h1><p>Baked every day.</p></main></body></html>',
			),
		),
	),
);
// Each request is a process of its own, started as the web starts it: WP-CLI has loaded the admin files already.
$send = static function ( array $request ) use ( $pack ): string {
	$code = '$_SERVER["HTTP_HOST"]="localhost"; $_SERVER["REQUEST_URI"]="/"; require ' . var_export( ABSPATH . 'wp-load.php', true ) . ';'
		. ' $admin=function_exists("request_filesystem_credentials"); wp_set_current_user(1);'
		. ' add_filter("filesystem_method",fn()=>"direct"); add_filter("pre_http_request",fn()=>new WP_Error("offline"));'
		. ' add_filter("translations_api",fn()=>array("translations"=>array(array("language"=>"en_GB","version"=>"1.0","package"=>"https://packs.test/en_GB.zip"))));'
		. ' add_filter("upgrader_pre_download",function(){$copy=wp_tempnam("pack");copy(' . var_export( $pack, true ) . ',$copy);return $copy;});'
		. ' $r=Static_Site_Importer_Canonical_Import_Service::import(json_decode(' . var_export( wp_json_encode( $request ), true ) . ',true));'
		. ' echo "RESULT".wp_json_encode(array("admin"=>$admin,"success"=>$r["success"]??false,"error"=>$r["error"]??null,"next"=>empty($r["continuation"])?"":$r["import_id"],"step"=>$r["result"]["fresh_runtime"]??array()));';
	return (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=512M -r ' . escapeshellarg( $code ) . ' 2>&1' );
};
for ( $turn = 0; $turn < 20; ++$turn ) {
	$said   = $send( $request );
	$result = json_decode( explode( 'RESULT', $said, 2 )[1] ?? '', true );
	if ( ! is_array( $result ) || ! $result['success'] || '' === $result['next'] ) {
		break;
	}
	$request['source'] = array(
		'type'      => 'files',
		'import_id' => $result['next'],
	);
	if ( $result['step'] ) {
		$request['runtime_lifecycle_phase']      = 'resume';
		$request['runtime_lifecycle_request_id'] = $result['step']['request_id'];
		$request['runtime_lifecycle_checkpoint'] = $result['step']['lifecycle_checkpoint_id'];
	}
}
$assert( is_array( $result ) && ! $result['admin'] && $result['success'] && '' === $result['next'], 'the import ends, without admin files to begin with: ' . substr( $said, 0, 600 ) );
wp_cache_flush();
$assert( 'en_GB' === get_option( 'WPLANG' ) && is_file( WP_LANG_DIR . '/en_GB.mo' ), 'the site has the language of the design: ' . wp_json_encode( get_option( 'WPLANG' ) ) );

echo "Site language over the web passed.\n";
