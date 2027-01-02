<?php
/**
 * Write journal and rollback for site plan persistence.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}


/** Journals pre-write state and rolls failed or deferred materialization receipts back. */
final class Static_Site_Importer_Persistence_Journal {
	/** Journal a post before any insert/update so failed theme writes restore it exactly enough for SSI ownership. */
	public static function journal_post( array &$state, array $page ): void {
		$id = (int) ( $page['planned_existing_id'] ?? 0 );
		if ( isset( $state['rollback']['posts'][ $id ] ) ) {
			return; }
		$post = 0 < $id && function_exists( 'get_post' ) ? get_post( $id, ARRAY_A ) : null;
		if ( $post ) {
			$state['rollback']['posts'][ $id ] = array(
				'existing'                                => true,
				'post'                                    => $post,
				'provenance'                              => get_post_meta( $id, '_static_site_importer_provenance', true ),
				'reconciliation_identity'                 => get_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::RECONCILIATION_META_KEY, true ),
				'producer_reconciliation_identity'        => get_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY, true ),
				'producer_reconciliation_identity_exists' => metadata_exists( 'post', $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY ),
				'source_routes'                           => get_post_meta( $id, Static_Site_Importer_Source_Route::META_KEY, false ),
				'thumbnail'                               => get_post_meta( $id, '_thumbnail_id', false ),
				'page_template'                           => get_post_meta( $id, '_wp_page_template', false ),
				'css_section'                             => get_post_meta( $id, '_static_site_importer_css_section', false ),
				'walled_script'                           => get_post_meta( $id, '_static_site_importer_walled_script', false ),
				'taxonomy_memberships'                    => get_post_meta( $id, '_static_site_importer_taxonomy_memberships', true ),
				'taxonomy_memberships_exists'             => metadata_exists( 'post', $id, '_static_site_importer_taxonomy_memberships' ),
			);
			return;
		}
		$state['rollback']['posts'][ 'new:' . (string) $page['source_path'] ] = array(
			'existing'    => false,
			'source_path' => (string) $page['source_path'],
		);
	}

	/**
	 * Journal original file bytes before atomic replacement.
	 *
	 * @param array<string,mixed> $state Materialization state.
	 * @param string              $path  File path.
	 */
	public static function journal_file( array &$state, string $path ): void {
		if ( isset( $state['rollback']['files'][ $path ] ) ) {
			return; }
		$content                             = is_file( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Captures pre-write importer destination bytes for rollback.
		$state['rollback']['files'][ $path ] = false !== $content ? array(
			'exists'  => true,
			'content' => $content,
		) : array( 'exists' => false );
	}

	/** Snapshot all runtime state this materializer can mutate before activation. */
	public static function journal_runtime( array &$state ): void {
		/*
		 * Core's site-logo deletion hook can remove the restored theme's custom
		 * logo. Restore its option after the global logo option during rollback.
		 */
		$stylesheet = (string) get_option( 'stylesheet', '' );
		if ( '' !== $stylesheet ) {
			self::journal_option( $state, 'theme_mods_' . $stylesheet );
		}
		foreach ( Static_Site_Importer_Entity_Materializer_Registry::filter( 'journal_site_options', array( 'stylesheet', 'template', 'show_on_front', 'page_on_front', 'use_smilies', 'blogname', 'blogdescription', 'site_icon', 'site_logo', 'WPLANG' ) ) as $option ) {
			self::journal_option( $state, $option );
		}
	}

	/** Snapshot one option's pre-import value once, for rollback. */
	public static function journal_option( array &$state, string $option ): void {
		if ( isset( $state['rollback']['options'][ $option ] ) ) {
			return;
		}
		$missing                                 = '__static_site_importer_missing_' . $option . '__';
		$value                                   = get_option( $option, $missing );
		$state['rollback']['options'][ $option ] = array(
			'exists' => $value !== $missing,
			'value'  => $value,
		);
	}

	/** Add a late file mutation to a deferred materialization receipt. */
	public static function journal_receipt_file( array &$receipt, string $path ): void {
		if ( isset( $receipt['transaction'] ) && is_object( $receipt['transaction'] ) && is_array( $receipt['transaction']->state ?? null ) ) {
			self::journal_file( $receipt['transaction']->state, $path );
		}
	}

	/** Add a late post mutation to a deferred materialization receipt. */
	public static function journal_receipt_post( array &$receipt, int $id ): void {
		if ( $id <= 0 || ! isset( $receipt['transaction'] ) || ! is_object( $receipt['transaction'] ) || ! is_array( $receipt['transaction']->state ?? null ) ) {
			return;
		}
		if ( isset( $receipt['transaction']->state['rollback']['posts'][ $id ] ) ) {
			return;
		}
		$post = function_exists( 'get_post' ) ? get_post( $id, ARRAY_A ) : null;
		if ( $post ) {
			$receipt['transaction']->state['rollback']['posts'][ $id ] = array(
				'existing'                                => true,
				'post'                                    => $post,
				'provenance'                              => get_post_meta( $id, '_static_site_importer_provenance', true ),
				'reconciliation_identity'                 => get_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::RECONCILIATION_META_KEY, true ),
				'producer_reconciliation_identity'        => get_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY, true ),
				'producer_reconciliation_identity_exists' => metadata_exists( 'post', $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY ),
			);
			$receipt['transaction']->state['applied']['posts'][]       = array( 'id' => $id );
		}
	}

	/** Commit a deferred receipt after every durable projection has completed. */
	public static function commit_receipt( array &$receipt ): void {
		unset( $receipt['transaction'] );
	}

	/** Roll back a deferred receipt, including late files and options, in reverse journal order. */
	public static function rollback_receipt( array &$receipt, string $reason ): array {
		if ( ! isset( $receipt['transaction'] ) || ! is_object( $receipt['transaction'] ) || ! is_array( $receipt['transaction']->state ?? null ) ) {
			return $receipt;
		}
		$state                   = $receipt['transaction']->state;
		$state['diagnostics'][]  = array( 'reason_code' => $reason );
		$state['failure_reason'] = $reason;
		self::rollback( $state );
		$result                        = Static_Site_Importer_Site_Plan_Receipt::receipt( 'partial', $state );
		$receipt['transaction']->state = $state;
		$result['transaction']         = $receipt['transaction'];
		return $result;
	}

	/** Revert importer-owned runtime state, writes, and posts on a failed receipt. */
	public static function rollback( array &$state ): void {
		if ( isset( $state['rollback']['global_styles_section'] ) ) {
			require_once __DIR__ . '/class-static-site-importer-existing-theme-styles.php';
			$section = $state['rollback']['global_styles_section'];
			Static_Site_Importer_Existing_Theme_Styles::save( $section['id'], (string) ( $section['previous'] ?? '' ), (int) $section['post_id'] );
		}
		if ( ! empty( $state['rollback']['done'] ) ) {
			return; }
		$state['rollback']['done'] = true;
		foreach ( array_reverse( $state['rollback']['comments'] ?? array(), true ) as $comment_id => $before ) {
			try {
				if ( null === $before['comment'] ) {
					$result = wp_delete_comment( $comment_id, true );
				} else {
					$result = wp_update_comment( (array) wp_slash( $before['comment'] ), true );
					update_comment_meta( $comment_id, '_static_site_importer_avatar_url', wp_slash( $before['avatar'] ) );
				}
				if ( is_wp_error( $result ) || false === $result ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_comment_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'comment', (string) $comment_id, $error );
			}
		}
		self::restore_runtime( $state );
		foreach ( array_reverse( $state['rollback']['files'] ?? array(), true ) as $path => $before ) {
			if ( ! is_array( $before ) ) {
				continue; }
			try {
				if ( ! empty( $before['exists'] ) && is_string( $before['content'] ?? null ) ) {
					self::restore_file( $path, $before['content'] );
				} elseif ( is_file( $path ) && ! wp_delete_file( $path ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_file_delete_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'file', (string) $path, $error );
			}
		}
		$runtime_directories = array_values( $state['rollback']['existing_theme_runtime_directories'] ?? array() );
		usort( $runtime_directories, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $runtime_directories as $directory ) {
			if ( is_dir( $directory ) ) {
				rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Only empty directories created by this runtime transaction.
			}
		}
		foreach ( array_reverse( $state['applied']['attachments'] ?? array() ) as $attachment_id ) {
			try {
				if ( function_exists( 'wp_delete_attachment' ) && ! wp_delete_attachment( (int) $attachment_id, true ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_attachment_delete_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'post', (string) $attachment_id, $error );
			}
		}
		$state['applied']['attachments'] = array();
		foreach ( array_reverse( $state['rollback']['term_memberships'] ?? array(), true ) as $membership ) {
			try {
				$restored = wp_set_object_terms( (int) $membership['post_id'], array_map( 'intval', $membership['term_ids'] ), (string) $membership['taxonomy'], false );
				if ( is_wp_error( $restored ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_taxonomy_membership_restore_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'taxonomy_membership', (string) $membership['post_id'], $error );
			}
		}
		foreach ( $state['rollback']['route_seo'] ?? array() as $post_id => $fields ) {
			try {
				foreach ( $fields as $key => $values ) {
					delete_post_meta( (int) $post_id, $key );
					foreach ( $values as $value ) {
						add_post_meta( (int) $post_id, $key, wp_slash( $value ) );
					}
					if ( get_post_meta( (int) $post_id, $key, false ) !== $values ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_route_seo_restore_failed' );
					}
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'route_seo', (string) $post_id, $error );
			}
		}
		foreach ( $state['rollback']['route_language'] ?? array() as $post_id => $before ) {
			try {
				$key = Static_Site_Importer_Site_Language::ROUTE_META_KEY;
				if ( ! empty( $before['exists'] ) ) {
					update_post_meta( (int) $post_id, $key, wp_slash( (string) $before['value'] ) );
					if ( get_post_meta( (int) $post_id, $key, true ) !== $before['value'] ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_route_language_restore_failed' );
					}
				} else {
					delete_post_meta( (int) $post_id, $key );
					if ( metadata_exists( 'post', (int) $post_id, $key ) ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_route_language_delete_failed' );
					}
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'route_language', (string) $post_id, $error );
			}
		}
		foreach ( $state['rollback']['taxonomy_post_meta'] ?? array() as $post_id => $before ) {
			try {
				$key = '_static_site_importer_taxonomy_memberships';
				if ( ! empty( $before['exists'] ) ) {
					update_post_meta( (int) $post_id, $key, wp_slash( $before['value'] ) );
					if ( ! metadata_exists( 'post', (int) $post_id, $key ) || get_post_meta( (int) $post_id, $key, true ) !== $before['value'] ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_taxonomy_post_meta_restore_failed' );
					}
				} else {
					delete_post_meta( (int) $post_id, $key );
					if ( metadata_exists( 'post', (int) $post_id, $key ) ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_taxonomy_post_meta_delete_failed' );
					}
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'taxonomy_post_meta', (string) $post_id, $error );
			}
		}
		foreach ( array_reverse( $state['rollback']['terms'] ?? array(), true ) as $term ) {
			try {
				$deleted = wp_delete_term( (int) $term['term_id'], (string) $term['taxonomy'] );
				if ( is_wp_error( $deleted ) || false === $deleted ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_taxonomy_term_delete_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'taxonomy_term', (string) $term['term_id'], $error );
			}
		}
		// Provider pages the import retitled in the site language.
		foreach ( $state['rollback']['post_titles'] ?? array() as $id => $title ) {
			$restored = wp_update_post(
				wp_slash(
					array(
						'ID'         => $id,
						'post_title' => $title,
					)
				),
				true
			);
			if ( is_wp_error( $restored ) ) {
				// ssi-error-class: operational
				self::record_rollback_failure( $state, 'post_title', (string) $id, new RuntimeException( 'materialization_rollback_post_title_failed' ) );
			}
		}
		foreach ( array_reverse( $state['applied']['posts'] ?? array() ) as $applied ) {
			$id     = (int) ( $applied['id'] ?? 0 );
			$before = $state['rollback']['posts'][ $id ] ?? $state['rollback']['posts'][ 'new:' . (string) ( $applied['source_path'] ?? '' ) ] ?? null;
			if ( ! is_array( $before ) || $id <= 0 ) {
				continue; }
			try {
				if ( ! empty( $before['existing'] ) ) {
					wp_update_post( (array) wp_slash( $before['post'] ) );
					if ( ! Static_Site_Importer_Site_Plan_Persistence::write_post_meta( $id, '_static_site_importer_provenance', (string) $before['provenance'] ) || ! Static_Site_Importer_Site_Plan_Persistence::write_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::RECONCILIATION_META_KEY, (string) $before['reconciliation_identity'] ) ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_post_meta_restore_failed' );
					}
					if ( ! empty( $before['producer_reconciliation_identity_exists'] ) ) {
						if ( ! Static_Site_Importer_Site_Plan_Persistence::write_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY, (string) $before['producer_reconciliation_identity'] ) ) {
							// ssi-error-class: operational
							throw new RuntimeException( 'materialization_rollback_post_meta_restore_failed' );
						}
					} else {
						delete_post_meta( $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY );
						if ( metadata_exists( 'post', $id, Static_Site_Importer_Site_Plan_Persistence::PRODUCER_RECONCILIATION_META_KEY ) ) {
							// ssi-error-class: operational
							throw new RuntimeException( 'materialization_rollback_post_meta_delete_failed' );
						}
					}
					$taxonomy_key = '_static_site_importer_taxonomy_memberships';
					if ( ! empty( $before['taxonomy_memberships_exists'] ) ) {
						update_post_meta( $id, $taxonomy_key, wp_slash( $before['taxonomy_memberships'] ) );
						if ( get_post_meta( $id, $taxonomy_key, true ) !== $before['taxonomy_memberships'] ) {
							// ssi-error-class: operational
							throw new RuntimeException( 'materialization_rollback_taxonomy_post_meta_restore_failed' );
						}
					} else {
						delete_post_meta( $id, $taxonomy_key );
						if ( metadata_exists( 'post', $id, $taxonomy_key ) ) {
							// ssi-error-class: operational
							throw new RuntimeException( 'materialization_rollback_taxonomy_post_meta_delete_failed' );
						}
					}
					foreach ( array(
						'source_routes' => Static_Site_Importer_Source_Route::META_KEY,
						'thumbnail'     => '_thumbnail_id',
						'page_template' => '_wp_page_template',
						'css_section'   => '_static_site_importer_css_section',
						'walled_script' => '_static_site_importer_walled_script',
					) as $snapshot => $meta_key ) {
						if ( ! array_key_exists( $snapshot, $before ) ) {
							continue;
						}
						delete_post_meta( $id, $meta_key );
						foreach ( is_array( $before[ $snapshot ] ) ? $before[ $snapshot ] : array() as $value ) {
							if ( ! Static_Site_Importer_Site_Plan_Persistence::add_post_meta_value( $id, $meta_key, (string) $value ) ) {
								// ssi-error-class: operational
								throw new RuntimeException( 'materialization_rollback_route_meta_restore_failed' );
							}
						}
					}
				} elseif ( function_exists( 'wp_delete_post' ) && ! wp_delete_post( $id, true ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_post_delete_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'post', (string) $id, $error );
			}
		}
		$state['applied']['files'] = array();
		if ( ! empty( $state['rollback']['users'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $state['rollback']['users'] as $user_id ) {
				try {
					if ( ! wp_delete_user( $user_id ) ) {
						// ssi-error-class: operational
						throw new RuntimeException( 'materialization_rollback_user_delete_failed' );
					}
				} catch ( Throwable $error ) {
					self::record_rollback_failure( $state, 'user', (string) $user_id, $error );
				}
			}
		}
		if ( isset( $state['rollback']['theme_runtime_registration'] ) ) {
			Static_Site_Importer_Generated_Runtime_Package::restore_registration( $state['rollback']['theme_runtime_registration'] );
		}
		$state['applied']['posts'] = array();
		$state['diagnostics'][]    = array( 'reason_code' => 'materialization_rolled_back' );
	}

	/** Restore options and the prior active theme before deleting generated theme files. */
	public static function restore_runtime( array &$state ): void {
		$options    = $state['rollback']['options'] ?? array();
		$stylesheet = $options['stylesheet']['value'] ?? null;
		$template   = $options['template']['value'] ?? null;
		if ( ! empty( $options['stylesheet']['exists'] ) && ! empty( $options['template']['exists'] ) && is_string( $stylesheet ) && '' !== $stylesheet && is_string( $template ) && '' !== $template && function_exists( 'switch_theme' ) ) {
			try {
				switch_theme( $stylesheet );
				if ( ! Static_Site_Importer_Site_Plan_Persistence::active_theme_matches( $stylesheet, $template ) ) {
					// ssi-error-class: operational
					throw new RuntimeException( 'materialization_rollback_theme_restore_failed' );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'theme', $stylesheet, $error );
			}
		}
		foreach ( array_reverse( $options, true ) as $option => $before ) {
			try {
				if ( ! empty( $before['exists'] ) ) {
					update_option( $option, $before['value'] );
				} elseif ( function_exists( 'delete_option' ) ) {
					delete_option( $option );
				}
			} catch ( Throwable $error ) {
				self::record_rollback_failure( $state, 'option', (string) $option, $error );
			}
		}
		if ( isset( $options['category_base'] ) || isset( $options['tag_base'] ) || isset( $options['permalink_structure'] ) || isset( $options['static_site_importer_post_routes'] ) || isset( $options['static_site_importer_date_archive_routes'] ) || isset( $options['static_site_importer_term_archive_routes'] ) ) {
			delete_option( 'rewrite_rules' );
		}
	}

	/** Retain bounded failure evidence without replaying the immutable journal on retry. */
	public static function record_rollback_failure( array &$state, string $kind, string $target, Throwable $error ): void {
		$state['rollback']['partial'] = true;
		if ( count( $state['rollback']['failures'] ?? array() ) < 32 ) {
			$state['rollback']['failures'][] = array(
				'kind'   => $kind,
				'target' => $target,
				'code'   => $error->getMessage(),
			);
		}
		$state['diagnostics'][] = array(
			'reason_code' => 'materialization_rollback_' . $kind . '_failed',
			'target'      => $target,
		);
	}

	/** Restore a journaled file through the WordPress filesystem abstraction. */
	public static function restore_file( string $path, string $content ): void {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) || ! is_callable( array( $wp_filesystem, 'put_contents' ) ) || ! call_user_func( array( $wp_filesystem, 'put_contents' ), $path, $content, 0644 ) ) {
			// ssi-error-class: operational
			throw new RuntimeException( 'materialization_rollback_file_restore_failed' );
		}
	}
}
