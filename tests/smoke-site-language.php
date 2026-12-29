<?php
/** Language ownership: WPLANG via the core pack path, route-owner records, and a runtime that never echoes a source lang. */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/vendor/autoload.php';

class WP_Error {
	public function __construct( private string $code, private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string {
		return $this->code; }
}

$GLOBALS['ssi_options']          = array();
$GLOBALS['ssi_options_missing']  = array();
$GLOBALS['ssi_post_meta']        = array();
$GLOBALS['ssi_meta_exists']      = array();
$GLOBALS['ssi_available']        = array();
$GLOBALS['ssi_pack_results']     = array();
$GLOBALS['ssi_pack_calls']       = array();
$GLOBALS['ssi_catalog']          = array( 'translations' => array( array( 'language' => 'nl_NL' ) ) );
$GLOBALS['ssi_catalog_cache']    = false;
$GLOBALS['ssi_catalog_calls']    = 0;
$GLOBALS['ssi_retry_pauses']     = array();
$GLOBALS['ssi_file_mod_allowed'] = true;
$GLOBALS['ssi_filters']          = array();

function get_option( string $option, mixed $default_value = false ): mixed {
	if ( array_key_exists( $option, $GLOBALS['ssi_options'] ) ) {
		return $GLOBALS['ssi_options'][ $option ]; }
	if ( isset( $GLOBALS['ssi_options_missing'][ $option ] ) ) {
		return $GLOBALS['ssi_options_missing'][ $option ]; }
	return $default_value; }
function update_option( string $option, mixed $value ): bool {
	$GLOBALS['ssi_options'][ $option ] = $value;
	return true; }
function delete_option( string $option ): bool {
	unset( $GLOBALS['ssi_options'][ $option ] );
	return true; }
function get_post_meta( int $id, string $key, bool $single = true ): mixed {
	return $GLOBALS['ssi_post_meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( int $id, string $key, mixed $value ): bool {
	$GLOBALS['ssi_post_meta'][ $id ][ $key ] = $value;
	return true; }
function delete_post_meta( int $id, string $key ): bool {
	unset( $GLOBALS['ssi_post_meta'][ $id ][ $key ] );
	return true; }
function metadata_exists( string $type, int $id, string $key ): bool {
	return isset( $GLOBALS['ssi_meta_exists'][ $id ][ $key ] ) || isset( $GLOBALS['ssi_post_meta'][ $id ][ $key ] ); }
function get_available_languages(): array {
	return $GLOBALS['ssi_available']; }
function wp_is_file_mod_allowed( string $context ): bool {
	return $GLOBALS['ssi_file_mod_allowed']; }
function add_filter( string $hook, callable $callback, int ...$args ): void {
	$GLOBALS['ssi_filters'][ $hook ] = $callback;
}
function remove_filter( string $hook, callable $callback, int $priority = 10 ): void {
	if ( ( $GLOBALS['ssi_filters'][ $hook ] ?? null ) === $callback ) {
		unset( $GLOBALS['ssi_filters'][ $hook ] );
	}
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	return isset( $GLOBALS['ssi_filters'][ $hook ] ) ? $GLOBALS['ssi_filters'][ $hook ]( $value, ...$args ) : $value;
}
function get_site_transient( string $name ): array|false {
	return 'available_translations' === $name ? $GLOBALS['ssi_catalog_cache'] : false;
}
function wp_download_language_pack( string $download ): string|false {
	$GLOBALS['ssi_pack_calls'][] = $download;
	if ( ! $GLOBALS['ssi_file_mod_allowed'] ) {
		return false;
	}
	$translations = get_site_transient( 'available_translations' );
	if ( false === $translations ) {
		++$GLOBALS['ssi_catalog_calls'];
		$catalog = apply_filters( 'translations_api_result', $GLOBALS['ssi_catalog'], 'core' );
		if ( is_wp_error( $catalog ) || empty( $catalog['translations'] ) ) {
			return false;
		}
		$translations = array_column( $catalog['translations'], null, 'language' );
		$GLOBALS['ssi_catalog_cache'] = $translations;
	}
	return isset( $translations[ $download ] ) && ( array_shift( $GLOBALS['ssi_pack_results'] ) ?? true ) ? $download : false;
}
// WordPress.org translation API (network): the update check offers packs per locale.
$GLOBALS['ssi_translation_updates'] = array();
function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error; }
function wp_clean_update_cache(): void {}
function wp_update_plugins(): void {}
function wp_update_themes(): void {}
function wp_get_translation_updates(): array {
	return $GLOBALS['ssi_translation_updates']; }
class Automatic_Upgrader_Skin {}
class Language_Pack_Upgrader {
	public function __construct( Automatic_Upgrader_Skin $skin ) {}
	public function bulk_upgrade( array $updates, array $args ): array {
		return array_map( static fn( object $update ): mixed => 'broken' === $update->slug ? new WP_Error( 'download_failed' ) : array( 'destination_name' => $update->slug ), $updates ); }
}
function is_admin(): bool {
	return $GLOBALS['ssi_is_admin'] ?? false; }
function is_login(): bool {
	return false; }
function sanitize_text_field( string $value ): string {
	return trim( preg_replace( '/<[^>]*>/', '', $value ) ?? '' ); }

final class Static_Site_Importer_Persistence_Journal {
	/** @var array<int,bool> */
	public static array $journaled_options = array();

	public static function journal_option( array &$state, string $option ): void {
		self::$journaled_options[ $option ] = true; }
}

final class Static_Site_Importer_Site_Plan_Persistence {
	/** @var array<int,array{int,string,bool}> */
	public static array $written_meta = array();

	public static function reset(): void {
		Static_Site_Importer_Persistence_Journal::$journaled_options = array();
		self::$written_meta = array(); }

	public static function write_option( string $option, mixed $value ): bool {
		return update_option( $option, $value ); }

	public static function write_post_meta( int $id, string $key, string $value ): bool {
		self::$written_meta[] = array( $id, $key, $value );
		return update_post_meta( $id, $key, $value ); }
}

require dirname( __DIR__ ) . '/includes/class-static-site-importer-site-language.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message ); }
};
$reset_runtime = static function (): void {
	$GLOBALS['ssi_options']          = array();
	$GLOBALS['ssi_post_meta']        = array();
	$GLOBALS['ssi_meta_exists']      = array();
	$GLOBALS['ssi_available']        = array();
	$GLOBALS['ssi_pack_results']        = array();
	$GLOBALS['ssi_pack_calls']          = array();
	$GLOBALS['ssi_catalog']             = array( 'translations' => array( array( 'language' => 'nl_NL' ) ) );
	$GLOBALS['ssi_catalog_cache']       = false;
	$GLOBALS['ssi_catalog_calls']       = 0;
	$GLOBALS['ssi_retry_pauses']        = array();
	$GLOBALS['ssi_file_mod_allowed']    = true;
	$GLOBALS['ssi_translation_updates'] = array();
	Static_Site_Importer_Site_Plan_Persistence::reset();
};
$page = static fn( string $path, array $metadata, bool $entrypoint = false ): array => array(
	'source_path'       => $path,
	'entrypoint'        => $entrypoint,
	'document_metadata' => $metadata,
);
$html_lang_page   = static fn( string $path, string $lang, bool $entrypoint = false ): array => $page( $path, array( 'root_attributes' => array( 'lang' => $lang, 'class' => 'home' ) ), $entrypoint );
$content_lang_page = static fn( string $path, string $lang, bool $entrypoint = false ): array => $page( $path, array( 'meta' => array( array( 'http_equiv' => 'content-language', 'content' => $lang ) ) ), $entrypoint );

// Extraction: <html lang> wins, content-language is the fallback, junk is rejected.
$assert( 'nl' === Static_Site_Importer_Site_Language::language_from_page( $html_lang_page( 'index.html', 'nl', true ) ), '<html lang> is the source document language.' );
$assert( 'nl' === Static_Site_Importer_Site_Language::language_from_page( $content_lang_page( 'index.html', 'nl', true ) ), 'A content-language meta is the fallback source language.' );
$assert( 'nl' === Static_Site_Importer_Site_Language::language_from_page( $page( 'index.html', array( 'root_attributes' => array( 'lang' => 'nl', 'class' => 'x' ), 'meta' => array( array( 'http_equiv' => 'content-language', 'content' => 'fr' ) ) ), true ) ), 'An explicit <html lang> wins over a content-language meta.' );
$assert( '' === Static_Site_Importer_Site_Language::language_from_page( $page( 'index.html', array(), true ) ), 'A document without a language declares none.' );
$assert( '' === Static_Site_Importer_Site_Language::language_from_page( $html_lang_page( 'index.html', 'not a lang tag!!', true ) ), 'A malformed tag is not a language.' );

// Locale resolution: known mappings, explicit regions, and unknown languages.
$locale = Static_Site_Importer_Site_Language::locale_from_language(...);
$assert( 'nl_NL' === $locale( 'nl' ) && 'fr_FR' === $locale( 'fr' ) && 'en_US' === $locale( 'en' ), 'Bare languages resolve to their WordPress locale.' );
$assert( 'ja' === $locale( 'ja' ) && 'ja' === $locale( 'ja-JP' ) && 'el' === $locale( 'el-gr' ), 'Bare WordPress locales stay bare, including with an explicit region.' );
$assert( 'pt_BR' === $locale( 'pt-BR' ) && 'zh_TW' === $locale( 'zh-TW' ) && 'de_CH' === $locale( 'de-CH' ), 'Explicit regions resolve to the region locale.' );
$assert( 'sr_RS' === $locale( 'sr-RS' ) && 'nb_NO' === $locale( 'nb' ) && 'nn_NO' === $locale( 'nn' ), 'Region and language-variant conventions resolve.' );
$assert( array( 'zh_TW', 'zh_CN' ) === Static_Site_Importer_Site_Language::locale_candidates( 'zh-TW' ), 'Candidates keep the region form before the bare fallback.' );
$assert( '' === $locale( 'xx' ) && '' === $locale( '' ) && '' === $locale( 'under_score' ), 'Unknown or malformed languages resolve no locale.' );

// Site-language decision: entrypoint extraction and owner preservation.
$decision = static fn( array $pages, array $options = array() ): array => Static_Site_Importer_Site_Language::decision(
	array(
		'ordered_pages' => $pages,
		'args'          => $options,
	)
);
$reset_runtime();
$home = $decision( array( $html_lang_page( 'index.html', 'nl', true ), $html_lang_page( 'about.html', 'en' ) ) );
$assert( 'apply' === $home['mode'] && 'nl' === $home['source_tag'] && 'html_lang' === $home['source_from'] && 'nl_NL' === $home['locale'] && '' === $home['current_locale'], 'An unset site language is applied from the entry document.' );
$explicit = $decision( array( $html_lang_page( 'index.html', 'nl', true ) ), array( 'site_language' => 'fr' ) );
$assert( 'apply' === $explicit['mode'] && 'fr' === $explicit['source_tag'] && 'fr_FR' === $explicit['locale'] && 'explicit' === $explicit['source_from'], 'An explicit site-language arg wins over the document.' );
$unsupported = $decision( array( $html_lang_page( 'index.html', 'xx', true ) ) );
$assert( 'unsupported_language' === $unsupported['mode'] && '' === $unsupported['locale'], 'A language with no WordPress locale is unsupported, never applied.' );
$fabricated = $decision( array( $html_lang_page( 'index.html', 'xx-YY', true ) ) );
$assert( 'apply' === $fabricated['mode'] && 'xx_YY' === $fabricated['locale'], 'A region-shaped tag maps structurally; the pack path decides installability.' );
$GLOBALS['ssi_options']['WPLANG'] = 'fr_FR';
$preserved = $decision( array( $html_lang_page( 'index.html', 'nl', true ) ) );
$assert( 'preserved_owner_value' === $preserved['mode'] && 'fr_FR' === $preserved['current_locale'], 'A language the site owner already set is preserved.' );

// Materialization: applied through the core language-pack path, journaled for rollback.
$reset_runtime();
$GLOBALS['ssi_available'] = array( 'nl_NL' );
$state = array(
	'ordered_pages' => array( $html_lang_page( 'index.html', 'nl', true ), $html_lang_page( 'about.html', 'en' ) ),
	'args'          => array(),
	'source_ids'    => array( 'index.html' => 11, 'about.html' => 12 ),
	'diagnostics'   => array(),
	'rollback'      => array( 'options' => array(), 'route_language' => array() ),
);
$applied = Static_Site_Importer_Site_Language::materialize_site_language( $state );
$assert( 'applied' === $applied['status'] && 'nl_NL' === $applied['locale'] && 'nl_NL' === get_option( 'WPLANG' ), 'An installed language pack makes the source language the site language owner.' );
$assert( array() === $GLOBALS['ssi_pack_calls'], 'An already-installed pack needs no download.' );
$assert( isset( Static_Site_Importer_Persistence_Journal::$journaled_options['WPLANG'] ), 'The language write is journaled for rollback.' );
$assert( array() === $applied['translations'], 'No offered packs installs no code translations.' );

// Code installed before the language was set (a store plugin) gets its pack in the new locale.
$reset_runtime();
$GLOBALS['ssi_available']           = array( 'nl_NL' );
$GLOBALS['ssi_translation_updates'] = array(
	(object) array( 'type' => 'plugin', 'slug' => 'woocommerce', 'language' => 'nl_NL' ),
	(object) array( 'type' => 'theme', 'slug' => 'twentytwentyfive', 'language' => 'nl_NL' ),
	(object) array( 'type' => 'plugin', 'slug' => 'woocommerce', 'language' => 'fr_FR' ),
	(object) array( 'type' => 'core', 'slug' => 'default', 'language' => 'nl_NL' ),
	(object) array( 'type' => 'plugin', 'slug' => 'broken', 'language' => 'nl_NL' ),
);
$code_state = $state;
$code       = Static_Site_Importer_Site_Language::materialize_site_language( $code_state );
$assert( array( 'plugin:woocommerce', 'theme:twentytwentyfive' ) === $code['translations'], 'Installed plugins and themes get their packs in the applied locale only; failed packs are not reported.' );

$reset_runtime();
$download_state = array(
	'ordered_pages' => array( $html_lang_page( 'index.html', 'nl', true ) ),
	'args'          => array(),
	'source_ids'    => array( 'index.html' => 11 ),
	'diagnostics'   => array(),
	'rollback'      => array( 'options' => array() ),
);
$downloaded = Static_Site_Importer_Site_Language::materialize_site_language( $download_state );
$assert( 'applied' === $downloaded['status'] && array( 'nl_NL' ) === $GLOBALS['ssi_pack_calls'] && 'nl_NL' === get_option( 'WPLANG' ), 'An uninstalled pack goes through the core download path.' );

// Retry without sleeping in the smoke, but verify where the production pauses fall.
$skip_retry_pause = static function ( int $delay ): int {
	$GLOBALS['ssi_retry_pauses'][] = array( count( $GLOBALS['ssi_pack_calls'] ), $delay > 0 );
	return 0;
};
add_filter( 'static_site_importer_language_pack_retry_delay_us', $skip_retry_pause );
$reset_runtime();
$GLOBALS['ssi_pack_results'] = array( false, true );
$retry_state = $download_state;
$retried     = Static_Site_Importer_Site_Language::materialize_site_language( $retry_state );
$assert( 'applied' === $retried['status'] && 'nl_NL' === get_option( 'WPLANG' ), 'A transient download failure does not keep the site in the default language.' );
$assert( array( 'nl_NL', 'nl_NL' ) === $GLOBALS['ssi_pack_calls'] && array( array( 1, true ) ) === $GLOBALS['ssi_retry_pauses'], 'A failed download is retried after one pause.' );

// Both an unreachable catalog and a broken download keep the default after three attempts.
foreach ( array( 'catalog', 'download' ) as $failure ) {
	$reset_runtime();
	if ( 'catalog' === $failure ) {
		$GLOBALS['ssi_catalog'] = new WP_Error( 'translations_api_failed' );
	} else {
		$GLOBALS['ssi_pack_results'] = array( false, false, false );
	}
	$handoff_state = $download_state;
	$handoff       = Static_Site_Importer_Site_Language::materialize_site_language( $handoff_state );
	$assert( 'owner_handoff' === $handoff['status'] && 'language_pack_download_failed' === $handoff['reason'] && 'en_US' === $handoff['kept_locale'], 'A persistent failure is an owner handoff with the download reason.' );
	$assert( array( 'nl_NL', 'nl_NL', 'nl_NL' ) === $GLOBALS['ssi_pack_calls'] && array( array( 1, true ), array( 2, true ) ) === $GLOBALS['ssi_retry_pauses'], 'A persistent failure gets exactly three attempts and two pauses.' );
	$assert( ( 'catalog' === $failure ? 3 : 1 ) === $GLOBALS['ssi_catalog_calls'], 'Core reuses a successful catalog but retries a failed lookup.' );
	$assert( ! array_key_exists( 'WPLANG', $GLOBALS['ssi_options'] ), 'The site default survives a failed pack install.' );
	$diagnostic = $handoff_state['diagnostics'][0];
	$assert( 'site_language_pack_unavailable' === $diagnostic['reason_code'] && 'owner_handoff' === $diagnostic['constraints'] && 'language_pack_download_failed' === $diagnostic['pack_reason'], 'The diagnostic retains the download reason.' );
}

// A successful catalog without the locale is conclusive, including on a cache hit.
foreach ( array( false, true ) as $cached ) {
	$reset_runtime();
	if ( $cached ) {
		$GLOBALS['ssi_catalog_cache'] = array( 'nl_NL' => array( 'language' => 'nl_NL' ) );
	}
	$missing_state = $download_state;
	$missing_state['ordered_pages'] = array( $html_lang_page( 'index.html', 'xx-YY', true ) );
	$missing                        = Static_Site_Importer_Site_Language::materialize_site_language( $missing_state );
	$assert( 'owner_handoff' === $missing['status'] && 'language_pack_not_available' === $missing['reason'] && 'en_US' === $missing['kept_locale'], 'A locale without a pack has a distinct handoff reason.' );
	$assert( array( 'xx_YY' ) === $GLOBALS['ssi_pack_calls'] && ( $cached ? 0 : 1 ) === $GLOBALS['ssi_catalog_calls'] && array() === $GLOBALS['ssi_retry_pauses'], 'A locale without a pack is checked once without a pause.' );
	$assert( ! array_key_exists( 'WPLANG', $GLOBALS['ssi_options'] ) && 'language_pack_not_available' === $missing_state['diagnostics'][0]['pack_reason'], 'The missing pack is recorded and the default is kept.' );
}
$reset_runtime();
$GLOBALS['ssi_file_mod_allowed'] = false;
$disallowed_state = array(
	'ordered_pages' => array( $html_lang_page( 'index.html', 'nl', true ) ),
	'args'          => array(),
	'source_ids'    => array( 'index.html' => 11 ),
	'diagnostics'   => array(),
	'rollback'      => array( 'options' => array() ),
);
$disallowed = Static_Site_Importer_Site_Language::materialize_site_language( $disallowed_state );
$assert( 'owner_handoff' === $disallowed['status'] && ! array_key_exists( 'WPLANG', $GLOBALS['ssi_options'] ), 'A runtime that forbids file changes keeps the default and hands off.' );
$assert( array() === $GLOBALS['ssi_pack_calls'] && array() === $GLOBALS['ssi_retry_pauses'], 'A runtime that forbids file changes does not attempt downloads.' );
remove_filter( 'static_site_importer_language_pack_retry_delay_us', $skip_retry_pause );
$reset_runtime();
$absent_state = array(
	'ordered_pages' => array( $page( 'index.html', array(), true ) ),
	'args'          => array(),
	'source_ids'    => array( 'index.html' => 11 ),
	'diagnostics'   => array(),
	'rollback'      => array( 'options' => array() ),
);
$absent = Static_Site_Importer_Site_Language::materialize_site_language( $absent_state );
$assert( 'absent' === $absent['status'] && ! array_key_exists( 'WPLANG', $GLOBALS['ssi_options'] ), 'A source without a language leaves the site language untouched.' );

// Route owners: languages that differ from the site language are recorded; matching ones are not.
$reset_runtime();
$GLOBALS['ssi_available'] = array( 'nl_NL' );
$route_state = array(
	'ordered_pages' => array( $html_lang_page( 'index.html', 'nl', true ), $html_lang_page( 'en/about.html', 'en' ), $html_lang_page( 'fr/contact.html', 'fr' ), $html_lang_page( 'over-ons.html', 'nl' ) ),
	'args'          => array(),
	'source_ids'    => array( 'index.html' => 11, 'en/about.html' => 12, 'fr/contact.html' => 13, 'over-ons.html' => 14 ),
	'diagnostics'   => array(),
	'rollback'      => array( 'options' => array(), 'route_language' => array() ),
);
$routes = Static_Site_Importer_Site_Language::materialize_route_languages( $route_state );
$assert( 'completed' === $routes['status'] && 'nl_NL' === $routes['site_locale'], 'Route recording resolves the effective site locale.' );
$recorded = array_column( array_filter( $routes['routes'], static fn( array $row ): bool => 'recorded' === $row['status'] ), 'language', 'source_path' );
$assert( array( 'en/about.html' => 'en', 'fr/contact.html' => 'fr' ) === $recorded, 'Route languages that differ from the site language are recorded on their owner.' );
$matching = array_filter( $routes['routes'], static fn( array $row ): bool => 'matches_site_language' === $row['status'] );
$assert( 2 === count( $matching ) && ! isset( $matching['index.html'] ), 'Routes sharing the site language are matched, not recorded.' );
$assert( 'en' === get_post_meta( 12, Static_Site_Importer_Site_Language::ROUTE_META_KEY, true ) && 'fr' === get_post_meta( 13, Static_Site_Importer_Site_Language::ROUTE_META_KEY, true ), 'The route owner carries its source language.' );
$assert( ! metadata_exists( 'post', 11, Static_Site_Importer_Site_Language::ROUTE_META_KEY ) && ! metadata_exists( 'post', 14, Static_Site_Importer_Site_Language::ROUTE_META_KEY ), 'Routes without a language difference stay unwritten.' );

// Effective locale: owner value first, then the applied decision, then the default.
$reset_runtime();
$assert( 'nl_NL' === Static_Site_Importer_Site_Language::effective_locale( array( 'mode' => 'apply', 'locale' => 'nl_NL' ) ), 'Without an owner value the applied locale is effective.' );
$assert( 'en_US' === Static_Site_Importer_Site_Language::effective_locale( array( 'mode' => 'absent', 'locale' => '' ) ), 'Without a decision the default locale is effective.' );
$GLOBALS['ssi_options']['WPLANG'] = 'fr_FR';
$assert( 'fr_FR' === Static_Site_Importer_Site_Language::effective_locale( array( 'mode' => 'preserved_owner_value', 'locale' => 'nl_NL' ) ), 'An owner value is always the effective locale.' );

// Runtime composition: the composed bootstrap strips the source-lang replay, idempotently.
// Use the real vendored document-root bootstrap: the composed runtime must be a drop-in
// whose only change is removing the source lang from the replayed roots.
$vendor_pages = array(
	array(
		'reconciliation_identity' => 'website/index.html',
		'route'                   => array( 'path' => '/' ),
		'entrypoint'              => true,
		'document_metadata'       => array( 'root_attributes' => array( 'lang' => 'nl', 'class' => 'be-r home' ), 'body_attributes' => array() ),
	),
);
$canonical = "<?php\n" . Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::bootstrap( $vendor_pages );
function is_singular(): bool {
	return false; }
function get_queried_object_id(): int {
	return 0; }
function is_front_page(): bool {
	return true; }
function get_page_uri( int $id ): string {
	return ''; }
function get_post_type( int $id ): string {
	return 'page'; }
function add_action( ...$args ): void {}
function wp_add_inline_script( ...$args ): void {}
$composed = Static_Site_Importer_Site_Language::with_runtime_ownership( $canonical );
$assert( str_contains( $composed, "unset( \$blocks_engine_document_roots[ \$static_site_importer_root_key ]['attributes']['lang'] );" ), 'The composed runtime removes the source lang from the replayed document roots.' );
$assert( str_contains( $composed, $canonical ), 'Runtime ownership appends to the canonical bootstrap.' );
$assert( Static_Site_Importer_Site_Language::with_runtime_ownership( $composed ) === $composed, 'Runtime ownership is idempotent across overlay chains.' );
$bootstrap_path = tempnam( sys_get_temp_dir(), 'ssi-language-bootstrap-' );
file_put_contents( $bootstrap_path, $composed );
require $bootstrap_path;
$assert( ! isset( $blocks_engine_document_roots['website/index.html']['attributes']['lang'] ), 'Executing the composed bootstrap leaves no source lang for the language_attributes replay.' );
$assert( isset( $blocks_engine_document_roots['website/index.html']['attributes']['class'] ), 'Every other source root attribute keeps its replay owner.' );
$plain = "<?php\nadd_action( 'after_setup_theme', static function (): void {} );\n";
$assert( Static_Site_Importer_Site_Language::with_runtime_ownership( $plain ) === $plain, 'A bootstrap without document roots is left untouched.' );

// Composition over prepared state: overlay-composed and canonical bootstraps both gain ownership.
$compose_state = static function ( array $writes, array $composed = array() ): array {
	return array(
		'theme_dir'             => '/tmp/ssi-language-theme',
		'resolved'              => array( 'writes' => $writes ),
		'composed_theme_writes' => $composed,
		'font_overlay'          => array(),
		'internal_link_overlay' => array(),
	);
};
$overlay_state = $compose_state(
	array(),
	array( '/tmp/ssi-language-theme/functions.php' => $canonical )
);
$overlay_state['font_overlay'] = array( 'writes' => array(
	array( 'target_path' => 'functions.php', 'content' => $canonical ),
) );
Static_Site_Importer_Site_Language::compose_runtime_ownership( $overlay_state );
$assert( str_contains( (string) $overlay_state['composed_theme_writes']['/tmp/ssi-language-theme/functions.php'], "['attributes']['lang']" ), 'Overlay-composed bootstraps gain the ownership section.' );
$assert( str_contains( (string) $overlay_state['font_overlay']['writes'][0]['content'], "['attributes']['lang']" ), 'The overlay write that persistence applies carries the ownership section too.' );
$canonical_state = $compose_state( array(
	array(
		'target_path' => 'functions.php',
		'payload'     => array( 'encoding' => 'utf8', 'data' => $canonical ),
		'payload_hash' => hash( 'sha256', $canonical ),
	),
) );
Static_Site_Importer_Site_Language::compose_runtime_ownership( $canonical_state );
$write = $canonical_state['resolved']['writes'][0];
$assert( str_contains( (string) $write['payload']['data'], "['attributes']['lang']" ) && hash_equals( (string) $write['payload_hash'], hash( 'sha256', (string) $write['payload']['data'] ) ), 'A canonical-only bootstrap is patched with its payload hash kept consistent.' );
$assert ( str_contains( (string) $canonical_state['composed_theme_writes']['/tmp/ssi-language-theme/functions.php'], "['attributes']['lang']" ), 'The patched canonical write is registered as composed content.' );

// Second-language pages: WordPress has one site language, so a page in another
// language keeps its own lang; pages in the imported language follow the option.
$render_roots = static function ( array $pages, array $args = array(), int $passes = 1 ) use ( $compose_state ): array {
	$plan_pages = array();
	foreach ( $pages as $index => $row ) {
		$plan_pages[] = $row + array(
			'reconciliation_identity' => 'website/' . $row['source_path'],
			'route'                   => array( 'path' => 0 === $index ? '/' : '/' . basename( $row['source_path'], '.html' ) . '/' ),
		);
	}
	$bootstrap = "<?php\n" . Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::bootstrap( $plan_pages );
	$state     = $compose_state( array(), array( '/tmp/ssi-language-theme/functions.php' => $bootstrap ) ) + array( 'ordered_pages' => $pages, 'args' => $args );
	for ( $pass = 0; $pass < $passes; $pass++ ) {
		Static_Site_Importer_Site_Language::compose_runtime_ownership( $state );
	}
	$code = $state['composed_theme_writes']['/tmp/ssi-language-theme/functions.php'];
	foreach ( array_keys( $GLOBALS ) as $name ) {
		if ( str_starts_with( (string) $name, 'blocks_engine_' ) ) {
			unset( $GLOBALS[ $name ] ); }
	}
	$file = tempnam( sys_get_temp_dir(), 'ssi-language-bootstrap-' );
	file_put_contents( $file, $code );
	require $file;
	unlink( $file );
	$front = $editor = array();
	foreach ( $GLOBALS['blocks_engine_document_roots'] as $identity => $root ) {
		$path           = substr( $identity, strlen( 'website/' ) );
		$front[ $path ] = $root['attributes']['lang'] ?? null;
		$GLOBALS['ssi_post_meta'][99]['_blocks_engine_reconciliation_identity'] = $identity;
		$settings        = $GLOBALS['ssi_filters']['block_editor_settings_all']( array(), (object) array( 'post' => (object) array( 'ID' => 99 ) ) );
		$editor[ $path ] = $settings['blocksEngineDocumentContext']['html']['lang'] ?? null;
	}
	return array( 'code' => $code, 'front' => $front, 'editor' => $editor );
};
$arabic_site = array( $html_lang_page( 'index.html', 'ar', true ), $html_lang_page( 'contact.html', 'ar-SA' ), $html_lang_page( 'english.html', 'en' ), $html_lang_page( 'american.html', 'EN-us' ) );
$kept        = array( 'index.html' => null, 'contact.html' => null, 'english.html' => 'en', 'american.html' => 'EN-us' );
$reset_runtime();
$arabic = $render_roots( $arabic_site );
$assert( $kept === $arabic['front'], 'Only pages in another language than the imported site language keep their lang; regional variants do not differ.' );
$assert( $kept === $arabic['editor'], 'The editor canvas gets the same lang as the front end.' );
$assert( $render_roots( $arabic_site, array(), 2 )['code'] === $arabic['code'], 'Composing twice gives the same bytes.' );
$GLOBALS['ssi_options']['WPLANG'] = 'en_US';
$assert( $render_roots( $arabic_site )['code'] === $arabic['code'], 'The imported language, not the current site option, decides which pages keep their lang.' );
$reset_runtime();
$preserved_entry                            = $arabic_site;
$preserved_entry[0]['skip_materialization'] = true;
$assert( $kept === $render_roots( $preserved_entry )['front'], 'An entry page the import does not write still states the imported language.' );
$assert( array( 'index.html' => 'ar', 'contact.html' => 'ar-SA', 'english.html' => null, 'american.html' => null ) === $render_roots( $arabic_site, array( 'site_language' => 'en' ) )['front'], 'An explicit site language is the imported language.' );
$assert( array( 'index.html' => null, 'contact.html' => null ) === $render_roots( array_slice( $arabic_site, 0, 2 ) )['front'], 'A single-language site leaves every lang to the option.' );
$GLOBALS['ssi_options']['WPLANG'] = 'ar';
$assert( array( 'contact.html' => null, 'english.html' => 'en' ) === $render_roots( array_slice( $arabic_site, 1, 2 ) )['front'], 'A batch without an entry page uses the site language it was imported into.' );

// A browser lays an Arabic page without dir out left to right; core would mirror it.
$with_dir  = static fn( string $lang, string $dir ): array => array( $page( 'index.html', array( 'root_attributes' => array( 'lang' => $lang, 'dir' => $dir ) ), true ) );
$direction = static function ( array $pages, string $site, bool $admin = false ) use ( $render_roots, $reset_runtime ): string {
	$reset_runtime();
	$GLOBALS['ssi_options']['WPLANG'] = $site;
	$GLOBALS['ssi_is_admin']          = $admin;
	$GLOBALS['wp_locale']             = (object) array( 'text_direction' => 'ar' === $site ? 'rtl' : 'ltr' );
	$render_roots( $pages, array(), 2 );
	$GLOBALS['ssi_is_admin'] = false;
	return $GLOBALS['wp_locale']->text_direction;
};
foreach ( array(
	'an Arabic source without dir'                => array( $arabic_site, 'ar', false, 'ltr' ),
	'an Arabic source with dir=rtl'               => array( $with_dir( 'ar', 'RTL' ), 'ar', false, 'rtl' ),
	'an English source on an Arabic site'         => array( $with_dir( 'en', '' ), 'ar', false, 'ltr' ),
	'an Arabic source without dir, in wp-admin'   => array( $arabic_site, 'ar', true, 'rtl' ),
	'a Dutch source'                              => array( $with_dir( 'nl', '' ), 'nl_NL', false, 'ltr' ),
) as $case => list( $pages, $site, $admin, $expected ) ) {
	$assert( $expected === $direction( $pages, $site, $admin ), 'Text direction of ' . $case . ' must be ' . $expected . '.' );
}

echo "site language ownership smoke passed\n";
