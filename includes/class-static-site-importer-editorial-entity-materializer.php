<?php
/**
 * Editorial entity materialization for site plan persistence.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Materializes the plan's authors, comments and taxonomy terms, and resolves term references. */
final class Static_Site_Importer_Editorial_Entity_Materializer {
	/** Persist captured comments in parent-first order, scoped to their source post. */
	public static function materialize_comment_entities( array &$state ) {
		$pending = $state['plan']['comment_entities'] ?? array();
		$mapping = array();
		$reports = array();
		while ( $pending ) {
			$progress = false;
			foreach ( $pending as $key => $entity ) {
				if ( ! is_array( $entity ) || ! is_string( $entity['source_path'] ?? null ) || ! is_string( $entity['source_id'] ?? null ) || '' === $entity['source_id'] || ! is_string( $entity['author_name'] ?? null ) || ! is_string( $entity['content'] ?? null ) || ! is_string( $entity['date'] ?? null ) || false === strtotime( $entity['date'] ) ) {
					return new WP_Error( 'comment_entity_contract_invalid' );
				}
				$path    = $entity['source_path'];
				$post_id = (int) ( $state['source_ids'][ $path ] ?? 0 );
				if ( $post_id <= 0 ) {
					return new WP_Error( 'comment_post_not_materialized' );
				}
				if ( isset( $mapping[ $path ][ $entity['source_id'] ] ) ) {
					return new WP_Error( 'comment_entity_contract_invalid' );
				}
				$parent = $entity['parent_source_id'] ?? '';
				if ( '' !== $parent && ! isset( $mapping[ $path ][ $parent ] ) ) {
					continue;
				}
				$identity             = hash( 'sha256', Static_Site_Importer_Site_Plan_Persistence::source_origin_url( $state ) . "\n" . $path . "\n" . $entity['source_id'] );
				$existing             = get_comments(
					array(
						'post_id'    => $post_id,
						'status'     => 'all',
						'meta_key'   => '_static_site_importer_source_comment',
						'meta_value' => $identity,
						'number'     => 1,
					)
				);
				$comment_id           = is_array( $existing ) && isset( $existing[0] ) && $existing[0] instanceof WP_Comment ? (int) $existing[0]->comment_ID : 0;
				$data                 = array(
					'comment_post_ID'      => $post_id,
					'comment_parent'       => $mapping[ $path ][ $parent ] ?? 0,
					'comment_author'       => sanitize_text_field( wp_strip_all_tags( $entity['author_name'] ) ),
					'comment_author_url'   => esc_url_raw( (string) ( $entity['author_url'] ?? '' ) ),
					'comment_author_email' => '',
					'comment_date_gmt'     => gmdate( 'Y-m-d H:i:s', (int) strtotime( $entity['date'] ) ),
					'comment_content'      => wp_kses_post( $entity['content'] ),
					'comment_approved'     => 1,
					'comment_type'         => 'comment',
					'user_id'              => 0,
				);
				$data['comment_date'] = get_date_from_gmt( $data['comment_date_gmt'] );
				if ( $comment_id ) {
					$state['rollback']['comments'][ $comment_id ] ??= array(
						'comment' => get_comment( $comment_id, ARRAY_A ),
						'avatar'  => get_comment_meta( $comment_id, '_static_site_importer_avatar_url', true ),
					);
					$result = wp_update_comment( wp_slash( array_merge( $data, array( 'comment_ID' => $comment_id ) ) ), true );
				} else {
					$result = wp_insert_comment( $data );
					if ( $result ) {
						$comment_id                                   = (int) $result;
						$state['rollback']['comments'][ $comment_id ] = array( 'comment' => null );
					}
				}
				if ( is_wp_error( $result ) || false === $result || $comment_id <= 0 ) {
					return new WP_Error( 'comment_write_failed' );
				}
				$meta = array(
					'_static_site_importer_source_comment' => $identity,
					'_static_site_importer_avatar_url'     => esc_url_raw( (string) ( $entity['avatar_url'] ?? '' ) ),
				);
				foreach ( $meta as $meta_key => $value ) {
					update_comment_meta( $comment_id, $meta_key, wp_slash( $value ) );
					if ( get_comment_meta( $comment_id, $meta_key, true ) !== $value ) {
						return new WP_Error( 'comment_metadata_write_failed' );
					}
				}
				$mapping[ $path ][ $entity['source_id'] ] = $comment_id;
				$reports[]                                = array(
					'comment_id'  => $comment_id,
					'source_path' => $path,
					'source_id'   => $entity['source_id'],
				);
				unset( $pending[ $key ] );
				$progress = true;
			}
			if ( ! $progress ) {
				return new WP_Error( 'comment_parent_unresolved' );
			}
		}
		return $reports;
	}

	/** An author is proven by a captured archive, or by bylines alone when the source has none. */
	private static function author_evidence_valid( array $entity ) {
		if ( ! array_key_exists( 'archive', $entity ) ) {
			return array(
				'membership' => true,
				'name'       => true,
			) === ( $entity['evidence'] ?? null );
		}
		return array(
			'membership' => true,
			'name'       => true,
			'archive'    => true,
		) === ( $entity['evidence'] ?? null ) && ( $entity['archive']['source_route'] ?? '' ) === '/author/' . $entity['slug'];
	}

	/**
	 * Materialize only proven authors; never adopt an unmarked destination user.
	 *
	 * Author attribution is editorial metadata, never a reason to refuse an
	 * import: an entity that breaks the contract is skipped, and a membership
	 * whose page did not materialize as a post or page (a provider claimed it,
	 * or it became another post type) or that another author already owns is
	 * dropped. Each is reported as a diagnostic.
	 */
	public static function materialize_author_entities( array &$state ) {
		$mapping  = array();
		$entities = $state['plan']['author_entities'] ?? array();
		if ( empty( $entities ) ) {
			return $mapping;
		}
		$posts   = array();
		$skipped = array();
		$owners  = array();
		foreach ( $state['ordered_pages'] as $page ) {
			// A byline proves its author on pages as well as posts.
			if ( in_array( $page['post_type'] ?? '', array( 'post', 'page' ), true ) && empty( $page['skip_materialization'] ) ) {
				$posts[ $page['source_path'] ] = true;
				continue;
			}
			$skipped[ (string) ( $page['source_path'] ?? '' ) ] = ! empty( $page['provider_owned'] ) ? 'provider_owned' : ( ! empty( $page['skip_materialization'] ) ? 'skip_materialization' : 'post_type_' . sanitize_key( (string) ( $page['post_type'] ?? '' ) ) );
		}
		$allow = apply_filters( 'import_allow_create_users', true );
		foreach ( $entities as $entity ) {
			if ( ! is_array( $entity ) || 'author' !== ( $entity['kind'] ?? '' ) || ! is_string( $entity['slug'] ?? null ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,49}$/', $entity['slug'] ) || ! is_string( $entity['name'] ?? null ) || '' === trim( $entity['name'] ) || ! is_array( $entity['membership_source_paths'] ?? null ) || ! self::author_evidence_valid( $entity ) ) {
				$state['diagnostics'][] = array(
					'reason_code' => 'author_entity_contract_invalid',
					'slug'        => is_array( $entity ) && is_string( $entity['slug'] ?? null ) ? $entity['slug'] : '',
				);
				continue;
			}
			$members = array();
			foreach ( $entity['membership_source_paths'] as $path ) {
				if ( is_string( $path ) && isset( $owners[ $path ] ) ) {
					if ( $owners[ $path ] !== $entity['slug'] ) {
						$state['diagnostics'][] = array(
							'reason_code' => 'author_membership_duplicate',
							'slug'        => $entity['slug'],
							'source_path' => $path,
							'owner_slug'  => $owners[ $path ],
						);
					}
					continue;
				}
				if ( ! is_string( $path ) || ! isset( $posts[ $path ] ) ) {
					$state['diagnostics'][] = array(
						'reason_code' => 'author_membership_unmaterialized',
						'slug'        => $entity['slug'],
						'source_path' => is_string( $path ) ? $path : '',
						'reason'      => is_string( $path ) ? ( $skipped[ $path ] ?? 'not_in_plan' ) : 'invalid_path',
					);
					continue;
				}
				$owners[ $path ] = $entity['slug'];
				$members[]       = $path;
			}
			// A byline-only author with no surviving byline proves nothing; an
			// archive author still owns its native archive route.
			if ( array() === $members && ! array_key_exists( 'archive', $entity ) ) {
				continue;
			}
			$identity = hash( 'sha256', Static_Site_Importer_Site_Plan_Persistence::source_origin_url( $state ) . "\n" . $entity['slug'] );
			$user_id  = (int) get_current_user_id();
			$status   = 'creation_disabled';
			if ( $allow ) {
				$marked = get_users(
					array(
						'meta_key'   => '_static_site_importer_source_author',
						'meta_value' => $identity,
						'number'     => 1,
						'fields'     => 'ID',
					)
				);
				if ( $marked ) {
					$user_id = (int) $marked[0];
					$status  = 'reused';
				} else {
					$inserted = wp_insert_user(
						array(
							'user_login'    => sanitize_user( $entity['slug'], true ),
							'user_nicename' => $entity['slug'],
							'display_name'  => $entity['name'],
							'user_pass'     => wp_generate_password(),
							'user_email'    => '',
						)
					);
					if ( is_wp_error( $inserted ) ) {
						$status = $inserted->get_error_code();
					} else {
						$user_id                      = (int) $inserted;
						$state['rollback']['users'][] = $user_id;
						if ( ! add_user_meta( $user_id, '_static_site_importer_source_author', $identity, true ) ) {
							return new WP_Error( 'author_ownership_metadata_write_failed' );
						}
						$status = 'created';
					}
				}
			}
			if ( ! in_array( $status, array( 'created', 'reused' ), true ) ) {
				$state['diagnostics'][] = array(
					'reason_code' => 'author_user_fallback',
					'slug'        => $entity['slug'],
					'reason'      => $status,
					'user_id'     => $user_id,
				);
			}
			foreach ( $members as $path ) {
				$mapping[ $path ] = $user_id;
			}
			$archive_source = $entity['archive']['source_path'] ?? null;
			if ( is_string( $archive_source ) && '' !== $archive_source ) {
				self::record_archive_route( $state, 'native_author_archive', $archive_source, get_author_posts_url( $user_id ) );
			}
			$state['applied']['author_entities'][] = array(
				'slug'                    => $entity['slug'],
				'user_id'                 => $user_id,
				'status'                  => $status,
				'membership_source_paths' => $members,
			);
		}
		return $mapping;
	}

	/** Apply the producer-proven term set while preserving destination-owned terms. */
	public static function materialize_taxonomy_entities( array &$state ) {
		$term_ids_by_source = array();
		$reports            = array();
		// Resolve the producer's immediate parent slugs before inserting any child.
		$pending = $state['plan']['taxonomy_entities'] ?? array();
		$ordered = array();
		$seen    = array();
		while ( $pending ) {
			$progress = false;
			foreach ( $pending as $key => $entity ) {
				if ( isset( $entity['parent'] ) && ! isset( $seen[ ( $entity['taxonomy'] ?? '' ) . ':' . $entity['parent'] ] ) ) {
					continue;
				}
				$ordered[] = $entity;
				$seen[ ( $entity['taxonomy'] ?? '' ) . ':' . ( $entity['slug'] ?? '' ) ] = true;
				unset( $pending[ $key ] );
				$progress = true;
			}
			if ( ! $progress ) {
				return new WP_Error( 'taxonomy_parent_unresolved' );
			}
		}
		$resolved_terms = array();
		foreach ( $ordered as $entity ) {
			$has_archive = is_array( $entity ) && array_key_exists( 'archive', $entity );
			$evidence    = array(
				'membership' => true,
				'name'       => true,
			);
			if ( $has_archive ) {
				$evidence['archive'] = true;
			}
			if ( ! is_array( $entity ) || 'taxonomy_term' !== ( $entity['kind'] ?? '' ) || ! in_array( $entity['taxonomy'] ?? '', array( 'category', 'post_tag' ), true ) || ( $entity['evidence'] ?? null ) !== $evidence || ! is_string( $entity['slug'] ?? null ) || ! RouteSlug::isPublicTermSlug( $entity['slug'] ) || ! is_string( $entity['name'] ?? null ) || '' === trim( $entity['name'] ) || ! is_array( $entity['membership_source_paths'] ?? null ) || ( $has_archive && ( ! is_array( $entity['archive'] ) || ! is_string( $entity['archive']['source_route'] ?? null ) ) ) ) {
				return new WP_Error( 'taxonomy_entity_contract_invalid' );
			}
			$taxonomy = $entity['taxonomy'];
			if ( ! taxonomy_exists( $taxonomy ) ) {
				return new WP_Error( 'taxonomy_unavailable' );
			}
			$parent   = isset( $entity['parent'] ) ? (int) $resolved_terms[ $taxonomy . ':' . $entity['parent'] ] : 0;
			$existing = term_exists( $entity['slug'], $taxonomy );
			$created  = false;
			if ( ! $existing ) {
				$inserted = wp_insert_term(
					$entity['name'],
					$taxonomy,
					array(
						'slug'   => $entity['slug'],
						'parent' => $parent,
					)
				);
				if ( is_wp_error( $inserted ) ) {
					return $inserted;
				}
				$term_id = (int) $inserted['term_id'];
				$created = true;
				if ( $term_id > 0 ) {
					$state['rollback']['terms'][ $taxonomy . ':' . $term_id ] = array(
						'term_id'  => $term_id,
						'taxonomy' => $taxonomy,
					);
				}
			} else {
				$term_id = (int) $existing['term_id'];
			}
			if ( $term_id <= 0 || is_wp_error( get_term( $term_id, $taxonomy ) ) ) {
				return new WP_Error( 'taxonomy_term_resolution_failed' );
			}
			$resolved_terms[ $taxonomy . ':' . $entity['slug'] ] = $term_id;
			if ( isset( $entity['parent'] ) && ! $created && (int) get_term( $term_id, $taxonomy )->parent !== $parent ) {
				$state['diagnostics'][] = array(
					'reason_code'     => 'taxonomy_existing_parent_mismatch',
					'term_id'         => $term_id,
					'expected_parent' => $parent,
				);
			}
			foreach ( $entity['membership_source_paths'] as $source_path ) {
				if ( ! is_string( $source_path ) || ! isset( $state['source_ids'][ $source_path ] ) || 'post' !== get_post_type( (int) $state['source_ids'][ $source_path ] ) ) {
					return new WP_Error( 'taxonomy_member_not_materialized' );
				}
				$term_ids_by_source[ $source_path ][ $taxonomy ][] = $term_id;
			}
			$archive_source = $entity['archive']['source_path'] ?? null;
			if ( is_string( $archive_source ) && '' !== $archive_source ) {
				self::record_archive_route( $state, 'native_taxonomy_archive', $archive_source, get_term_link( $term_id, $taxonomy ) );
			}
			$reports[] = array(
				'term_id'                 => $term_id,
				'taxonomy'                => $taxonomy,
				'slug'                    => $entity['slug'],
				'archive_route'           => $entity['archive']['source_route'] ?? '',
				'membership_source_paths' => $entity['membership_source_paths'],
				'post_ids'                => array_map( static fn( string $path ): int => (int) $state['source_ids'][ $path ], $entity['membership_source_paths'] ),
				'created'                 => $created,
			);
		}

		foreach ( $state['ordered_pages'] as $page ) {
			$source_path = (string) ( $page['source_path'] ?? '' );
			$post_id     = (int) ( $state['source_ids'][ $source_path ] ?? 0 );
			if ( $post_id <= 0 || 'post' !== get_post_type( $post_id ) ) {
				continue;
			}
			$meta_key   = '_static_site_importer_taxonomy_memberships';
			$previous   = get_post_meta( $post_id, $meta_key, true );
			$previous   = is_array( $previous ) ? $previous : array();
			$desired    = $term_ids_by_source[ $source_path ] ?? array();
			$taxonomies = array_unique( array_merge( array_keys( $previous ), array_keys( $desired ) ) );
			$next_owned = array();
			foreach ( $taxonomies as $taxonomy ) {
				if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
					continue;
				}
				$current = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $current ) ) {
					return $current;
				}
				$current     = array_values( array_unique( array_map( 'intval', $current ) ) );
				$old_owned   = array_values( array_unique( array_map( 'intval', is_array( $previous[ $taxonomy ] ?? null ) ? $previous[ $taxonomy ] : array() ) ) );
				$desired_ids = array_values( array_unique( array_map( 'intval', $desired[ $taxonomy ] ?? array() ) ) );
				$new_owned   = array_values( array_unique( array_merge( array_intersect( $desired_ids, $old_owned ), array_diff( $desired_ids, $current ) ) ) );
				$preserved   = array_values( array_diff( $current, $old_owned ) );
				// The default is a placeholder unless the producer explicitly assigns it.
				$default_category = (int) get_option( 'default_category' );
				if ( 'category' === $taxonomy && array() !== $desired_ids && ! in_array( $default_category, $desired_ids, true ) ) {
					$preserved = array_values( array_diff( $preserved, array( $default_category ) ) );
				}
				$next = array_values( array_unique( array_merge( $preserved, $desired_ids ) ) );
				if ( $next !== $current ) {
					$key = $post_id . ':' . $taxonomy;
					$state['rollback']['term_memberships'][ $key ] ??= array(
						'post_id'  => $post_id,
						'taxonomy' => $taxonomy,
						'term_ids' => $current,
					);
					$result = wp_set_object_terms( $post_id, $next, $taxonomy, false );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				if ( array() !== $new_owned ) {
					$next_owned[ $taxonomy ] = $new_owned;
				}
			}
			if ( $previous !== $next_owned ) {
				$state['rollback']['taxonomy_post_meta'][ $post_id ] ??= array(
					'exists' => metadata_exists( 'post', $post_id, $meta_key ),
					'value'  => $previous,
				);
				update_post_meta( $post_id, $meta_key, wp_slash( $next_owned ) );
				if ( ! metadata_exists( 'post', $post_id, $meta_key ) || get_post_meta( $post_id, $meta_key, true ) !== $next_owned ) {
					return new WP_Error( 'taxonomy_ownership_metadata_write_failed' );
				}
			}
		}
		return $reports;
	}

	/** Keep the path (including any trailing slash) exactly as core serves it. */
	private static function record_archive_route( array &$state, string $reason, string $source_path, $link ): void {
		$path = is_string( $link ) ? wp_parse_url( $link, PHP_URL_PATH ) : null;
		if ( is_string( $path ) && '' !== $path ) {
			$state['native_archive_routes'][ $reason ][ $source_path ] = $path;
		}
	}

	/** Resolve quoted JSON term references after destination term IDs exist. */
	public static function resolve_term_references( array &$state ): ?WP_Error {
		$refs = array();
		foreach ( $state['applied']['taxonomy_entities'] as $entity ) {
			$refs[ '"{{wordpress-site-plan:term:' . $entity['taxonomy'] . ':' . $entity['slug'] . '}}"' ] = (string) (int) $entity['term_id'];
		}
		$rewrite = static function ( string $markup ) use ( $refs ) {
			$markup = strtr( $markup, $refs );
			return str_contains( $markup, '{{wordpress-site-plan:term:' )
				? new WP_Error( 'taxonomy_term_reference_unresolved', 'A term reference could not be resolved to a materialized taxonomy term ID.' )
				: $markup;
		};
		foreach ( $state['ordered_pages'] as $page ) {
			if ( ! empty( $page['skip_materialization'] ) && empty( $page['provider_owned'] ) ) {
				continue;
			}
			$content = Static_Site_Importer_Site_Plan_Persistence::served_document( $state, $page );
			if ( ! is_string( $content ) ) {
				return new WP_Error( 'taxonomy_term_reference_read_failed' );
			}
			$markup = $rewrite( $content );
			if ( is_wp_error( $markup ) ) {
				return $markup;
			}
			if ( $markup !== $content ) {
				$result = Static_Site_Importer_Site_Plan_Persistence::write_served_document( $state, $page, $markup, 'taxonomy_term_reference_write_failed' );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		foreach ( $state['resolved']['writes'] ?? array() as $index => $write ) {
			if ( 'utf8' !== ( $write['payload']['encoding'] ?? null ) ) {
				continue;
			}
			$path   = $state['theme_dir'] . '/' . $write['target_path'];
			$source = $state['composed_theme_writes'][ $path ] ?? $write['payload']['data'];
			$markup = $rewrite( $source );
			if ( is_wp_error( $markup ) ) {
				return $markup;
			}
			if ( $markup === $source ) {
				continue;
			}
			$state['resolved']['writes'][ $index ]['payload']['data'] = $markup;
			$state['resolved']['writes'][ $index ]['payload_hash']    = hash( 'sha256', $markup );
			if ( isset( $state['composed_theme_writes'][ $path ] ) ) {
				$state['composed_theme_writes'][ $path ] = $markup;
			}
		}
		foreach ( array( 'pages', 'templates', 'template_parts', 'synced_patterns' ) as $group ) {
			foreach ( $state['resolved'][ $group ] ?? array() as $index => $document ) {
				foreach ( array( 'resolved_block_markup', 'materialized_block_markup' ) as $field ) {
					if ( ! is_string( $document[ $field ] ?? null ) ) {
						continue;
					}
					$markup = $rewrite( $document[ $field ] );
					if ( is_wp_error( $markup ) ) {
						return $markup;
					}
					$state['resolved'][ $group ][ $index ][ $field ] = $markup;
				}
			}
		}
		return null;
	}
}
