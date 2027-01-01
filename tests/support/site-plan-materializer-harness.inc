<?php
/**
 * Standalone WordPress stubs and assertions for site-plan materialization tests.
 *
 * @package StaticSiteImporter
 */


$autoload = require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
$producer_source = getenv( 'BLOCKS_ENGINE_PHP_TRANSFORMER_ROOT' );
if ( is_string( $producer_source ) && is_file( $producer_source . '/src/WordPressSitePlan/WordPressSitePlan.php' ) ) {
	$autoload->setPsr4( 'Automattic\\BlocksEngine\\PhpTransformer\\', $producer_source . '/src/', true );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function do_action( $hook, ...$args ) {}
function wp_defer_term_counting( $defer = null ) {
	static $deferred = false;
	if ( null !== $defer ) {
		$deferred = $defer;
	}
	return $deferred;
}
function wp_defer_comment_counting( $defer = null ) {
	static $deferred = false;
	if ( null !== $defer ) {
		$deferred = $defer;
	}
	return $deferred;
}

define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['ssi_plan_root']                    = sys_get_temp_dir() . '/ssi-plan-' . bin2hex( random_bytes( 4 ) );
$GLOBALS['ssi_plan_posts']                   = array();
$GLOBALS['ssi_plan_terms']                   = array();
$GLOBALS['ssi_plan_term_memberships']        = array();
$GLOBALS['ssi_plan_rewrite_rules']           = array();
$GLOBALS['ssi_plan_meta']                    = array();
$GLOBALS['ssi_plan_options']                 = array(
	'show_on_front' => 'posts',
	'page_on_front' => 0,
	'blogname'      => 'Before',
	'use_smilies'   => true,
);
$GLOBALS['ssi_plan_fail_after']              = 0;
$GLOBALS['ssi_plan_insert_calls']            = 0;
$GLOBALS['ssi_plan_meta_write_failure']      = null;
$GLOBALS['ssi_plan_meta_write_counts']       = array();
$GLOBALS['ssi_plan_post_status_transitions'] = array();
$GLOBALS['ssi_plan_user_id']                 = 1;
$GLOBALS['ssi_plan_font_requests']           = array();
$GLOBALS['ssi_plan_woo_cleanup_failures']    = false;
$GLOBALS['ssi_plan_theme_templates']         = array();
mkdir( $GLOBALS['ssi_plan_root'], 0777, true );

class WP_Error {
	private string $code;
	private string $message;
	private mixed $data;
	public function __construct( string $code, string $message = '', mixed $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data; }
	public function get_error_code(): string {
		return $this->code; }
	public function get_error_message(): string {
		return $this->message; }
	public function get_error_data(): mixed {
		return $this->data; }
}
class WP_Post {
	public int $ID;
	public string $post_name;
	public string $post_type;
	public string $post_status;
	public string $post_content;
	public string $post_title;
	public string $guid;
	public int $menu_order;
	public function __construct( int $id ) {
		$this->post_title   = (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_title'] ?? '' );
		$this->menu_order   = (int) ( $GLOBALS['ssi_plan_posts'][ $id ]['menu_order'] ?? 0 );
		$this->guid         = (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['guid'] ?? '' );
		$this->ID           = $id;
		$this->post_name    = (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_name'] ?? '' );
		$this->post_type    = (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_type'] ?? '' );
		$this->post_status  = (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_status'] ?? '' );
		$this->post_content = stripslashes( (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_content'] ?? '' ) ); }
}
function apply_filters( string $hook, $value, ...$args ) {
	if ( 'static_site_importer_url_resolved_ips' === $hook ) {
		return array( '1.1.1.1' ); }
	if ( 'static_site_importer_url_transport' === $hook ) {
		return ssi_fixture_url_transport( 'ssi_font_fixture_response' ); }
	$filters = $GLOBALS['ssi_plan_filters'][ $hook ] ?? array();
	ksort( $filters );
	foreach ( $filters as $callbacks ) {
		foreach ( $callbacks as $row ) {
			$value = $row['callback']( ...array_slice( array( $value, ...$args ), 0, $row['accepted_args'] ) );
		}
	}
	return $value;
}
function get_page_uri( WP_Post|int $post ): string {
	$id = $post instanceof WP_Post ? $post->ID : $post;
	return (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_name'] ?? '' ); }
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }
function get_current_user_id(): int {
	return (int) ( $GLOBALS['ssi_plan_user_id'] ?? 1 ); }
function get_userdata( $user_id ) {
	$id = (int) $user_id;
	return $id > 0 ? (object) array( 'ID' => $id ) : false; }
function sanitize_key( string $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_-]/', '', $value ) ); }
// Low-level plan persistence fixtures stand in for a previously finalized import.
function ssi_plan_mark_theme_owned( string $slug ): void {
	$dir = get_theme_root() . '/' . $slug;
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/static-site-importer-manifest.json', wp_json_encode( array( 'schema' => 'static-site-importer/source-of-truth-manifest/v1' ) ) );
}
function get_theme_root(): string {
	return $GLOBALS['ssi_plan_root']; }
function get_theme_root_uri(): string {
	return 'https://example.test/wp-content/themes'; }
function trailingslashit( string $path ): string {
	return rtrim( $path, '/' ) . '/'; }
function wp_json_encode( $value, int $options = 0 ) {
	if ( ! empty( $GLOBALS['ssi_plan_count_aggregate_encodes'] ) && ( is_array( $value ) || is_object( $value ) ) ) {
		$GLOBALS['ssi_plan_json_array_calls'] = (int) ( $GLOBALS['ssi_plan_json_array_calls'] ?? 0 ) + 1;
	}
	return json_encode( $value, $options ); }
function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }
function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function wp_mkdir_p( string $path ): bool {
	return is_dir( $path ) || mkdir( $path, 0777, true ); }
function WP_Filesystem(): bool {
	$GLOBALS['wp_filesystem'] = new class {
		public function put_contents( string $path, string $content, int $mode ): bool {
			unset( $mode );
			return false !== file_put_contents( $path, $content ); }
	};
	return true; }
function wp_delete_file( string $path ): bool {
	if ( isset( $GLOBALS['ssi_plan_rollback_events'] ) ) {
		$GLOBALS['ssi_plan_rollback_events'][] = 'file:' . basename( $path );
	}
	return ! ( $GLOBALS['ssi_plan_rollback_fail_file'] ?? false ) && unlink( $path ); }
function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component ); }
require_once __DIR__ . '/url-fetcher-transport.inc';

function ssi_font_fixture_response( string $url, array $args ) {
	$GLOBALS['ssi_plan_font_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( 'https://fonts.googleapis.com/css2?family=Inter-like:wght@400;700' === $url ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => "@font-face{font-family:'Inter-like';font-style:normal;font-weight:100 900;font-stretch:75% 125%;src:url(https://fonts.example.test/inter.woff2) format('woff2');unicode-range:U+0000-00FF}",
		);
	}
	if ( 'https://fonts.example.test/inter.woff2' === $url ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => $GLOBALS['ssi_plan_binary_font'],
		);
	}
	if ( str_starts_with( $url, 'https://fonts.googleapis.com/' ) ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => "@font-face{font-family:'Example Font';font-style:normal;font-weight:400;src:url(https://fonts.gstatic.com/s/example/font.woff2) format('woff2')}",
		);
	}
	if ( 'https://fonts.gstatic.com/s/example/font.woff2' === $url ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => 'font-payload',
		);
	}
	return new WP_Error( 'unexpected_request' );
}
function wp_remote_retrieve_response_code( $response ): int {
	return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ): string {
	return (string) ( $response['body'] ?? '' ); }
function get_option( string $key, mixed $default = false ): mixed {
	$value = $GLOBALS['ssi_plan_options'][ $key ] ?? $default;
	foreach ( $GLOBALS['ssi_plan_filters'][ 'option_' . $key ] ?? array() as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$value = ( $entry['callback'] )( $value );
		}
	}
	return $value; }
function esc_html( string $value ): string {
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false ); }
function sanitize_option( string $key, mixed $value ): mixed {
	// Core semantics: blogname/blogdescription are escaped on write, page_on_front is cast to a positive int.
	if ( 'blogname' === $key || 'blogdescription' === $key ) {
		return esc_html( (string) $value );
	}
	return 'page_on_front' === $key ? absint( $value ) : $value; }
function absint( mixed $value ): int {
	return abs( (int) $value ); }
function update_option( string $key, $value ): bool {
	if ( isset( $GLOBALS['ssi_plan_rollback_events'] ) ) {
		$GLOBALS['ssi_plan_rollback_events'][] = 'option:' . $key;
	}
	$value = sanitize_option( $key, $value ); // Core semantics: values are sanitized before they are stored.
	if ( array_key_exists( $key, $GLOBALS['ssi_plan_options'] ) && $GLOBALS['ssi_plan_options'][ $key ] === $value ) {
		return false; // Core semantics: unchanged value writes no row and returns false.
	}
	$GLOBALS['ssi_plan_options'][ $key ] = $value;
	return true;
}
function delete_option( string $key ): bool {
	unset( $GLOBALS['ssi_plan_options'][ $key ] );
	if ( 'rewrite_rules' === $key ) $GLOBALS['ssi_plan_rewrite_rules'] = array();
	return true;
}
function switch_theme( string $slug ): void {
	if ( isset( $GLOBALS['ssi_plan_rollback_events'] ) ) {
		$GLOBALS['ssi_plan_rollback_events'][] = 'theme:' . $slug;
	}
	$GLOBALS['ssi_plan_options']['stylesheet'] = $slug;
	$GLOBALS['ssi_plan_options']['template']   = $GLOBALS['ssi_plan_theme_templates'][ $slug ] ?? $slug; }
function get_stylesheet(): string {
	return (string) ( $GLOBALS['ssi_plan_options']['stylesheet'] ?? '' ); }
function get_template(): string {
	return (string) ( $GLOBALS['ssi_plan_options']['template'] ?? '' ); }
function get_stylesheet_directory(): string {
	$slug = get_stylesheet();
	return '' === $slug ? get_theme_root() : get_theme_root() . '/' . $slug; }
function get_stylesheet_directory_uri(): string {
	$slug = get_stylesheet();
	return '' === $slug ? 'https://example.test/wp-content/themes' : 'https://example.test/wp-content/themes/' . $slug; }
function convert_smilies( string $content, string $which = 'content' ): string {
	return ( $GLOBALS['ssi_plan_options']['use_smilies'] ?? true ) ? 'smilied-' . $which : $content; }
require_once __DIR__ . '/plain-text-sanitizer.inc';
function update_post_meta( int $id, string $key, mixed $value ): void {
	$GLOBALS['ssi_plan_meta_write_counts'][ $key ] = (int) ( $GLOBALS['ssi_plan_meta_write_counts'][ $key ] ?? 0 ) + 1;
	$failure                                       = $GLOBALS['ssi_plan_meta_write_failure'] ?? null;
	if ( is_array( $failure ) && $key === ( $failure['key'] ?? '' ) && $GLOBALS['ssi_plan_meta_write_counts'][ $key ] === ( $failure['occurrence'] ?? 0 ) ) {
		return;
	}
	// Core update_metadata() unslashes values before persistence.
	$GLOBALS['ssi_plan_meta'][ $id ][ $key ] = wp_unslash( $value ); }
function get_post_meta( int $id, string $key = '', bool $single = true ): mixed {
	if ( '' === $key ) {
		return array_map( static fn( $value ) => array( $value ), $GLOBALS['ssi_plan_meta'][ $id ] ?? array() );
	}
	$filtered = apply_filters( 'get_post_metadata', null, $id, $key, $single, 'post' );
	if ( null !== $filtered ) {
		return $single ? $filtered[0] : $filtered;
	}
	$stored = $GLOBALS['ssi_plan_meta'][ $id ][ $key ] ?? ( $single ? '' : array() );
	// Source routes are written with add_post_meta(), one row per route.
	return $single && '_static_site_importer_source_route' === $key && is_array( $stored ) ? (string) ( $stored[0] ?? '' ) : $stored; }
function get_post_stati(): array {
	return array( 'publish', 'draft', 'private', 'trash' );
}
function add_post_meta( int $id, string $key, string $value ): void {
	$GLOBALS['ssi_plan_meta'][ $id ][ $key ][] = stripslashes( $value );
}
function metadata_exists( string $meta_type, int $id, string $key ): bool {
	return 'post' === $meta_type && array_key_exists( $key, $GLOBALS['ssi_plan_meta'][ $id ] ?? array() ); }
function delete_post_meta( int $id, string $key ): void {
	unset( $GLOBALS['ssi_plan_meta'][ $id ][ $key ] ); }
function get_posts( array $args ): array {
	if ( ! isset( $args['meta_key'] ) ) {
		$ids = array_keys( array_filter( $GLOBALS['ssi_plan_posts'], static fn( $post ) => ( $post['post_type'] ?? '' ) === ( $args['post_type'] ?? '' ) && ( ! isset( $args['post_parent'] ) || $args['post_parent'] === ( $post['post_parent'] ?? 0 ) ) ) );
		return 'ids' === ( $args['fields'] ?? '' ) ? $ids : array_map( static fn( $id ) => new WP_Post( $id ), $ids );
	}
	foreach ( $GLOBALS['ssi_plan_meta'] as $id => $meta ) {
		if ( isset( $meta[ $args['meta_key'] ] ) && ( ! isset( $args['meta_value'] ) || $meta[ $args['meta_key'] ] === $args['meta_value'] ) ) {
			$matches[] = 'ids' === ( $args['fields'] ?? '' ) ? $id : new WP_Post( $id ); }
	}
	return $matches ?? array();
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id(): int {
		return 0;
	}
}
function get_page_by_path( string $slug, $output, string|array $type ) {
	foreach ( $GLOBALS['ssi_plan_posts'] as $id => $post ) {
		if ( $post['post_name'] === $slug && in_array( $post['post_type'], (array) $type, true ) ) {
			return new WP_Post( $id ); }
	}
	return null;
}
function get_post( int $id, $output = OBJECT ) {
	if ( ! isset( $GLOBALS['ssi_plan_posts'][ $id ] ) ) {
		return null;
	}
	return ARRAY_A === $output ? wp_unslash( array_merge( array( 'ID' => $id ), $GLOBALS['ssi_plan_posts'][ $id ] ) ) : new WP_Post( $id );
}
function wp_insert_post( array $post, bool $wp_error ) {
	++$GLOBALS['ssi_plan_insert_calls'];
	if ( $GLOBALS['ssi_plan_fail_after'] && count( $GLOBALS['ssi_plan_posts'] ) >= $GLOBALS['ssi_plan_fail_after'] ) {
		return new WP_Error( 'simulated_post_failure' ); }
	$id                               = ! empty( $post['ID'] ) ? (int) $post['ID'] : count( $GLOBALS['ssi_plan_posts'] ) + 1;
	$GLOBALS['ssi_plan_posts'][ $id ] = $post;
	return $id;
}
function wp_update_post( array $post, bool $wp_error = false ) {
	unset( $wp_error );
	$id = (int) ( $post['ID'] ?? 0 );
	if ( $id <= 0 || ! isset( $GLOBALS['ssi_plan_posts'][ $id ] ) ) {
		return new WP_Error( 'missing_post' );
	}
	if ( isset( $post['post_status'] ) ) {
		$GLOBALS['ssi_plan_post_status_transitions'][] = array(
			'id'     => $id,
			'before' => $GLOBALS['ssi_plan_posts'][ $id ]['post_status'] ?? '',
			'after'  => $post['post_status'],
		);
	}
	$GLOBALS['ssi_plan_posts'][ $id ] = array_merge( $GLOBALS['ssi_plan_posts'][ $id ], $post );
	return $id;
}
function wp_make_link_relative( $link ) {
	return preg_replace( '|^(https?:)?//[^/]+(/?.*)|i', '$2', (string) $link );
}

function get_permalink( int|WP_Post $post ): string {
	$id        = $post instanceof WP_Post ? $post->ID : $post;
	$data      = $GLOBALS['ssi_plan_posts'][ $id ] ?? array();
	$structure = (string) ( $GLOBALS['ssi_plan_permalink_structure'] ?? 'pretty' );
	if ( 'page' === ( $GLOBALS['ssi_plan_options']['show_on_front'] ?? '' ) && $id === (int) ( $GLOBALS['ssi_plan_options']['page_on_front'] ?? 0 ) ) {
		return home_url( '/' );
	}
	if ( 'plain' === $structure ) {
		return 'post' === ( $data['post_type'] ?? '' ) ? home_url( '/?p=' . $id ) : home_url( '/?page_id=' . $id );
	}
	if ( 'post' === ( $data['post_type'] ?? '' ) ) {
		if ( 'postname' === $structure ) {
			return 'https://example.test/' . (string) ( $data['post_name'] ?? '' ) . '/';
		}
		return 'https://example.test/2024/03/' . (string) ( $data['post_name'] ?? '' ) . '/';
	}
	return 'https://example.test/' . (string) ( $data['post_name'] ?? '' ) . '/';
}
function home_url( string $path = '/' ): string {
	return 'https://example.test' . $path; }
function get_post_status( int $id ) {
	return isset( $GLOBALS['ssi_plan_posts'][ $id ] ) ? (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_status'] ?? '' ) : false; }
function get_post_field( string $field, int $id ): string {
	return stripslashes( (string) ( $GLOBALS['ssi_plan_posts'][ $id ][ $field ] ?? '' ) ); }
function sanitize_title( string $value ): string {
	return trim( (string) preg_replace( '/-+/', '-', preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ) ), '-' ); }
function wp_kses_post( string $value ): string {
	return $value; }
function post_type_exists( string $type ): bool {
	return in_array( $type, array( 'product', 'wp_navigation', 'wp_block' ), true ); }
function taxonomy_exists( string $taxonomy ): bool {
	return in_array( $taxonomy, array( 'product_cat', 'category', 'post_tag' ), true ); }
function term_exists( string $term, string $taxonomy ) {
	return $GLOBALS['ssi_plan_terms'][ $taxonomy . ':' . $term ] ?? null; }
function wp_insert_term( string $term, string $taxonomy, array $args = array() ) {
	$id   = 9000 + count( $GLOBALS['ssi_plan_terms'] ) + 1;
	$slug = $args['slug'] ?? sanitize_title( $term );
	$GLOBALS['ssi_plan_terms'][ $taxonomy . ':' . $slug ] = array( 'term_id' => $id, 'name' => $term, 'slug' => $slug, 'taxonomy' => $taxonomy );
	return array( 'term_id' => $id ); }
function wp_set_object_terms( int $object_id, array $terms, string $taxonomy ) {
	$GLOBALS['ssi_plan_term_memberships'][ $object_id ][ $taxonomy ] = array_values( array_unique( array_map( 'intval', $terms ) ) );
	return $GLOBALS['ssi_plan_term_memberships'][ $object_id ][ $taxonomy ]; }
function wp_get_object_terms( int $object_id, string $taxonomy, array $args = array() ) {
	unset( $args );
	return $GLOBALS['ssi_plan_term_memberships'][ $object_id ][ $taxonomy ] ?? array(); }
function get_post_type( int $id ): string {
	return (string) ( $GLOBALS['ssi_plan_posts'][ $id ]['post_type'] ?? '' ); }
function wp_delete_post( int $id, bool $force_delete ) {
	unset( $force_delete );
	if ( isset( $GLOBALS['ssi_plan_rollback_events'] ) ) {
		$GLOBALS['ssi_plan_rollback_events'][] = 'post:' . $id;
	}
	if ( ! empty( $GLOBALS['ssi_plan_woo_cleanup_failures'] ) && 9000 <= $id ) {
		return false; }
	if ( ! isset( $GLOBALS['ssi_plan_posts'][ $id ] ) ) {
		return false; }
	$post = $GLOBALS['ssi_plan_posts'][ $id ];
	unset( $GLOBALS['ssi_plan_posts'][ $id ], $GLOBALS['ssi_plan_meta'][ $id ] );
	return $post;
}
function get_term( int $id, string $taxonomy ) {
	foreach ( $GLOBALS['ssi_plan_terms'] as $term ) if ( $term['term_id'] === $id && $term['taxonomy'] === $taxonomy ) return (object) $term;
	return null; }
function wp_delete_term( int $id, string $taxonomy ) {
	foreach ( $GLOBALS['ssi_plan_terms'] as $key => $term ) if ( $term['term_id'] === $id && $term['taxonomy'] === $taxonomy ) unset( $GLOBALS['ssi_plan_terms'][ $key ] );
	return empty( $GLOBALS['ssi_plan_woo_cleanup_failures'] ); }
function get_term_link( int $id, string $taxonomy ) {
	$base = 'post_tag' === $taxonomy ? 'tag' : 'category';
	$base = trim( (string) get_option( $base . '_base' ), '/' ) ?: $base;
	foreach ( $GLOBALS['ssi_plan_terms'] as $term ) if ( $term['term_id'] === $id && $term['taxonomy'] === $taxonomy ) return home_url( '/' . $base . '/' . $term['slug'] . '/' );
	return new WP_Error( 'missing_term' ); }
if ( ! class_exists( 'WP_Rewrite' ) ) {
	class WP_Rewrite {}
}
class SSI_Plan_Test_Rewrite extends WP_Rewrite {
	public function set_category_base( $category_base ) { update_option( 'category_base', ltrim( (string) $category_base, '/' ) ); }
	public function set_tag_base( $tag_base ) { update_option( 'tag_base', ltrim( (string) $tag_base, '/' ) ); }
	public function get_extra_permastruct( $taxonomy ) { return ( 'post_tag' === $taxonomy ? (string) get_option( 'tag_base', 'tag' ) : (string) get_option( 'category_base', 'category' ) ) . '/%' . ( 'post_tag' === $taxonomy ? 'post_tag' : 'category' ) . '%'; }
	public function get_author_permastruct() { return 'author/%author%'; }
	public function get_search_permastruct() { return '?s=%search%'; }
	public function using_permalinks() { return true; }
}
$GLOBALS['wp_rewrite'] = new SSI_Plan_Test_Rewrite();
function create_initial_taxonomies(): void {}
function add_rewrite_rule( string $regex, string $query, string $after = 'bottom' ): void {
	unset( $after );
	$GLOBALS['ssi_plan_rewrite_rules'][ $regex ] = $query;
}
function flush_rewrite_rules( bool $hard = true ): void {
	unset( $hard );
	update_option( 'rewrite_rules', $GLOBALS['ssi_plan_rewrite_rules'] );
}
class WC_Product_Simple {
	private array $data = array();
	public function __construct( private int $id = 0 ) {}
	/**
	 * Metadata queued by WooCommerce until save.
	 *
	 * @var array<string,mixed>
	 */
	private array $meta = array();
	/**
	 * Queue importer-owned metadata for the product data store.
	 *
	 * @param string $key Metadata key.
	 * @param mixed  $value Metadata value.
	 */
	public function update_meta_data( string $key, mixed $value ): void {
		$this->meta[ $key ] = $value; }
	public function set_name( string $value ): void {
		$this->data['post_title'] = $value; }
	public function set_slug( string $value ): void {
		$this->data['post_name'] = $value; }
	public function set_status( string $value ): void {
		$this->data['post_status'] = $value; }
	public function set_description( string $value ): void {
		$this->data['post_content'] = $value; }
	public function set_short_description( string $value ): void {
		$this->data['post_excerpt'] = $value; }
	public function set_regular_price( string $value ): void {
		$this->meta['_regular_price'] = $value; }
	public function set_sku( string $value ): void {
		$this->meta['_sku'] = $value; }
	public function set_sale_price( string $value ): void {
		unset( $value ); }
	public function set_stock_status( string $value ): void {
		unset( $value ); }
	public function set_manage_stock( bool $value ): void {
		unset( $value ); }
	public function set_stock_quantity( int $value ): void {
		unset( $value ); }
	public function save(): int {
		$id                               = $this->id ?: 9000 + count( array_filter( $GLOBALS['ssi_plan_posts'], static fn( array $post ): bool => 'product' === ( $post['post_type'] ?? '' ) ) );
		$this->data['post_type']          = 'product';
		$GLOBALS['ssi_plan_posts'][ $id ] = $this->data + ( $GLOBALS['ssi_plan_posts'][ $id ] ?? array() );
		foreach ( $this->meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return $id; }
}
class WP_Post_Type {
	public string $name;
	public bool $public;
	public object $cap;
	public function __construct( string $name, bool $public = true ) {
		$this->name   = $name;
		$this->public = $public;
		$this->cap    = (object) array(
			'create_posts'  => 'page' === $name ? 'edit_pages' : 'edit_posts',
			'publish_posts' => 'page' === $name ? 'publish_pages' : 'publish_posts',
		);
	}
}
function get_post_type_object( string $post_type ): ?object {
	$registered = array_merge( array( 'page', 'post' ), $GLOBALS['ssi_plan_extra_post_types'] ?? array() );
	return in_array( $post_type, $registered, true ) ? new WP_Post_Type( $post_type ) : null;
}
function is_protected_meta( string $key, string $type = '' ): bool {
	return apply_filters( 'is_protected_meta', str_starts_with( $key, '_' ), $key, $type );
}
function wp_parse_args( $args, array $defaults = array() ): array {
	return array_merge( $defaults, is_array( $args ) ? $args : array() );
}

require_once __DIR__ . '/wordpress-block-registry.inc';

// WordPress registers core navigation before admitting plans with shared menus.
WP_Block_Type_Registry::get_instance()->register( 'core/navigation' );

require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-font-materializer.php';
require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-viewport-metadata.php';
require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-artifact-diagnostics-adapter.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-site-plan-preparation.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-site-plan-persistence.php';
require dirname( __DIR__, 2 ) . '/includes/integrations/woocommerce/class-static-site-importer-woo-product-seeder.php';
require_once dirname( __DIR__, 2 ) . '/includes/integrations/jetpack/module.php';
require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-plugin-materializer.php';
require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-dependency-manager.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-entity-materializer-registry.php';
require_once dirname( __DIR__, 2 ) . '/includes/integrations/woocommerce/module.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-form-fallback-contract.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-build-provenance.php';
require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-theme-generator.php';
require dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-diagnostic-contract.php';

$assert            = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

/**
 * Record callbacks in WordPress action order.
 *
 * @param string   $hook     Action name.
 * @param callable $callback Action callback.
 * @param int      $priority Action priority.
 */
function add_action( string $hook, $callback, int $priority = 10 ): void {
	$GLOBALS['ssi_plan_hooks'][ $hook ][ $priority ][] = $callback;
}
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['ssi_plan_filters'][ $hook ][ $priority ][] = array( 'callback' => $callback, 'accepted_args' => $accepted_args ); }
function doing_filter( string $hook ): bool {
	unset( $hook );
	return false; }
function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
	$registered = $GLOBALS['ssi_plan_filters'][ $hook ][ $priority ] ?? array();
	foreach ( $registered as $index => $entry ) {
		if ( ( $entry['callback'] ?? null ) === $callback ) {
			unset( $GLOBALS['ssi_plan_filters'][ $hook ][ $priority ][ $index ] );
			return true;
		}
	}
	return false;
}
