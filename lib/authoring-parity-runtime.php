<?php
/**
 * Token-scoped authoring probe endpoint staged only in disposable runtimes.
 *
 * @package Static_Site_Importer
 */

/**
 * Collect the probe's output, including buffers opened by WordPress or plugins.
 *
 * @param int $level Buffer depth before the probe started.
 * @return string Captured output.
 */
function ssi_authoring_buffered_output( $level ) {
	$output = '';
	while ( ob_get_level() > $level ) {
		$captured = ob_get_clean();
		if ( false === $captured ) {
			break;
		}
		$output = $captured . $output;
	}
	return $output;
}

// This script owns its request scope; it is not loaded into the theme scope.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
// Start before WordPress loads: a bootstrap warning can precede the probe.
$buffer_level = ob_get_level();
ob_start();
require_once __DIR__ . '/wp-load.php';
header( 'Cache-Control: no-store' );
// The unguessable per-run token authorizes this disposable endpoint.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! hash_equals( 'SSI_AUTHORING_TOKEN', sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) ) ) ) {
	ssi_authoring_buffered_output( $buffer_level );
	http_response_code( 403 );
	exit;
}
if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
	ssi_authoring_buffered_output( $buffer_level );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html><body></body></html>';
	exit;
}
header( 'Content-Type: application/json' );
$input = json_decode( (string) file_get_contents( 'php://input' ), true );
$input = is_array( $input ) ? $input : array();
/**
 * Reject a failed WordPress operation.
 *
 * @param mixed $value Operation result.
 * @return mixed Successful result.
 * @throws Exception When WordPress rejects the operation.
 */
function ssi_authoring_check( $value ) {
	if ( is_wp_error( $value ) ) {
		throw new Exception( esc_html( $value->get_error_message() ) );
	}
	return $value;
}
/**
 * Decode a WordPress display title to the text a browser renders.
 *
 * Titles and term names carry entities (`&#038;`, `&amp;`); headings expose
 * decoded `textContent`, so compare decoded text.
 *
 * @param string $title Encoded title.
 * @return string Rendered text.
 */
function ssi_authoring_text( $title ) {
	return html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}
/**
 * Describe an imported or authored post.
 *
 * @param WP_Post $post Post to describe.
 * @return array Probe navigation target.
 */
function ssi_authoring_item( $post ) {
	return array(
		'id'    => $post->ID,
		'type'  => $post->post_type,
		'url'   => get_permalink( $post ),
		'title' => ssi_authoring_text( get_the_title( $post ) ),
	);
}
try {
	switch ( $input['operation'] ?? '' ) {
		case 'list':
			// Pages WooCommerce serves by ID (woocommerce_*_page_id): their
			// role travels with the item so the probe records them as not
			// applicable rather than comparing an ordinary page.
			$woo_pages = array();
			if ( function_exists( 'wc_get_page_id' ) ) {
				foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $woo_page ) {
					$woo_id = (int) wc_get_page_id( $woo_page );
					if ( $woo_id > 0 ) {
						$woo_pages[ $woo_id ] = $woo_page;
					}
				}
			}
			// The static front page is served by page ID (page_on_front), through
			// front-page.html or page.html alike. A newly authored page cannot
			// enter that lifecycle, so the probe does not use it as a baseline.
			$front_page = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
			$posts      = array();
			foreach ( get_posts(
				array(
					'post_type'   => get_post_types( array( 'public' => true ) ),
					'post_status' => 'publish',
					'numberposts' => -1,
					'orderby'     => 'ID',
					'order'       => 'ASC',
				)
			) as $post ) {
				if ( 'attachment' !== $post->post_type ) {
					$item = ssi_authoring_item( $post );
					if ( isset( $woo_pages[ $post->ID ] ) ) {
						$item['woocommerce_page'] = $woo_pages[ $post->ID ];
					}
					if ( $front_page > 0 && $front_page === $post->ID ) {
						$item['front_page'] = true;
					}
					// What a listing can quote from the post: its excerpt or opening text.
					if ( 'post' === $post->post_type ) {
						$item['texts'] = array_values(
							array_filter(
								array(
									ssi_authoring_text( wp_strip_all_tags( $post->post_excerpt ) ),
									mb_substr( ssi_authoring_text( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ), 0, 2000 ),
								)
							)
						);
					}
					$posts[] = $item;
				}
			}
			$terms = array();
			foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
				foreach ( ssi_authoring_check(
					get_terms(
						array(
							'taxonomy'   => $tax->name,
							'hide_empty' => true,
						)
					)
				) as $term ) {
					$url = get_term_link( $term );
					if ( ! is_wp_error( $url ) ) {
						$terms[] = array(
							'id'       => $term->term_id,
							'taxonomy' => $tax->name,
							'type'     => $tax->object_type[0],
							'url'      => $url,
							'title'    => ssi_authoring_text( $term->name ),
						);
					}
				}
			}
			$result = array(
				'posts' => $posts,
				'terms' => $terms,
			);
			break;
		case 'listing_inventory':
			$posts   = array();
			$authors = array();
			foreach ( get_posts( array( 'numberposts' => -1 ) ) as $post ) {
				if ( ! get_post_meta( $post->ID, '_static_site_importer_provenance', true ) ) {
					continue;
				}
				$posts[] = ssi_authoring_item( $post );
				$author  = (int) $post->post_author;
				if ( $author && ! isset( $authors[ $author ] ) ) {
					$authors[ $author ] = array(
						'id'  => $author,
						'url' => get_author_posts_url( $author ),
					);
				}
			}
			$archives = array( 'author' => array_values( $authors ) );
			foreach ( array( 'category', 'post_tag' ) as $tax ) {
				$archives[ $tax ] = array();
				if ( ! $posts ) {
					continue;
				}
				$terms = ssi_authoring_check(
					get_terms(
						array(
							'taxonomy'   => $tax,
							'object_ids' => array_column( $posts, 'id' ),
						)
					)
				);
				foreach ( $terms as $term ) {
					$archives[ $tax ][] = array(
						'id'  => $term->term_id,
						'url' => ssi_authoring_check( get_term_link( $term ) ),
					);
				}
			}
			// Archives of past periods, at WordPress's and the source's routes: a post published now belongs in none of them.
			$past_dates = array();
			$today      = array_map( 'intval', explode( '-', current_time( 'Y-m-d' ) ) );
			foreach ( $posts as $item ) {
				$date  = array_pad( array_map( 'intval', explode( '-', (string) get_post_time( 'Y-m-d', false, $item['id'] ) ) ), 3, 0 );
				$links = array( get_year_link( $date[0] ), get_month_link( $date[0], $date[1] ), get_day_link( $date[0], $date[1], $date[2] ) );
				foreach ( $links as $depth => $link ) {
					if ( array_slice( $today, 0, $depth + 1 ) !== array_slice( $date, 0, $depth + 1 ) ) {
						$past_dates[] = $link;
					}
				}
			}
			foreach ( (array) get_option( 'static_site_importer_date_archive_routes', array() ) as $route => $query ) {
				if ( array_values( $query ) !== array_slice( $today, 0, count( $query ) ) ) {
					$past_dates[] = home_url( $route );
				}
			}
			$result = array(
				'posts'      => $posts,
				'archives'   => $archives,
				'past_dates' => array_values( array_unique( $past_dates ) ),
			);
			break;
		case 'create':
			$sibling = $input['sibling'] ?? array();
			$listing = $input['listing'] ?? null;
			$source  = isset( $sibling['id'] ) && ! isset( $sibling['taxonomy'] ) ? get_post( (int) $sibling['id'] ) : null;
			// This endpoint runs logged out; an entry written in the editor has its writer as author.
			$administrators = get_users(
				array(
					'role'   => 'administrator',
					'number' => 1,
					'fields' => 'ID',
				)
			);

			$id = ssi_authoring_check(
				wp_insert_post(
					array(
						'post_type'      => is_array( $listing ) ? 'post' : ( $source ? $source->post_type : $sibling['type'] ),
						'post_status'    => 'publish',
						'post_title'     => is_array( $listing ) ? 'Listing probe ' . wp_generate_uuid4() : 'Authoring parity probe',
						'post_author'    => (int) ( $listing['author'] ?? current( $administrators ) ),
						'post_content'   => '<!-- wp:paragraph --><p>Probe body.</p><!-- /wp:paragraph -->',
						'comment_status' => $source ? $source->comment_status : 'closed',
						'meta_input'     => array( '_ssi_authoring_probe' => 'SSI_AUTHORING_TOKEN' ),
					),
					true
				)
			);
			if ( is_array( $listing ) ) {
				foreach ( array( 'category', 'post_tag' ) as $tax ) {
					if ( isset( $listing[ $tax ] ) ) {
						ssi_authoring_check( wp_set_object_terms( $id, array( (int) $listing[ $tax ] ), $tax ) );
					}
				}
				$post = get_post( $id );
				if ( ! $post || 'publish' !== $post->post_status ) {
					throw new Exception( 'Listing probe was not published' );
				}
				$result = ssi_authoring_item( $post );
			} elseif ( $source ) {
				foreach ( get_object_taxonomies( $source->post_type ) as $tax ) {
					ssi_authoring_check( wp_set_object_terms( $id, ssi_authoring_check( wp_get_object_terms( $source->ID, $tax, array( 'fields' => 'ids' ) ) ), $tax ) );
				}
				$result = ssi_authoring_item( get_post( $id ) );
			} else {
				$tax  = $sibling['taxonomy'];
				$term = ssi_authoring_check( wp_insert_term( 'Authoring parity probe ' . wp_generate_uuid4(), $tax, array( 'slug' => 'ssi-authoring-SSI_AUTHORING_TOKEN' ) ) );
				// Persist immediately so a browser failure cannot orphan the term.
				update_option( 'ssi_authoring_terms_SSI_AUTHORING_TOKEN', array( array( $term['term_id'], $tax ) ), false );
				ssi_authoring_check( wp_set_object_terms( $id, array( (int) $term['term_id'] ), $tax ) );
				$probe_term = get_term( $term['term_id'], $tax );
				if ( ! $probe_term instanceof WP_Term ) {
					throw new Exception( 'Probe term is unavailable' );
				}
				$result = array(
					'url'   => ssi_authoring_check( get_term_link( (int) $term['term_id'], $tax ) ),
					'title' => ssi_authoring_text( $probe_term->name ),
				);
			}
			break;
		case 'record':
			if ( ! isset( $input['evidence'] ) || ! is_array( $input['evidence'] ) ) {
				throw new Exception( 'Authoring parity evidence must be an array' );
			}
			update_option( 'ssi_authoring_evidence_SSI_AUTHORING_TOKEN', $input['evidence'], false );
			if ( get_option( 'ssi_authoring_evidence_SSI_AUTHORING_TOKEN', null ) !== $input['evidence'] ) {
				throw new Exception( 'Cannot record authoring parity evidence' );
			}
			$result = true;
			break;
		case 'clean':
			if ( ! function_exists( 'ssi_authoring_cleanup' ) ) {
				throw new Exception( 'Probe observer is unavailable' );
			}
			ssi_authoring_cleanup();
			$result = true;
			break;
		default:
			$result = true;
	}
} catch ( Throwable $error ) {
	http_response_code( 500 );
	$result = array( 'error' => $error->getMessage() );
}
$output  = ssi_authoring_buffered_output( $buffer_level );
$warning = trim( html_entity_decode( strip_tags( $output ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Preserve the PHP diagnostic text without the display_errors markup.
if ( '' !== $warning ) {
	$result = ( is_array( $result ) ? $result : array( 'result' => $result ) ) + array( 'warning' => $warning );
}
echo wp_json_encode( $result, JSON_INVALID_UTF8_SUBSTITUTE );
