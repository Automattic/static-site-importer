<?php
/**
 * Binds uploaded media to an already prepared site plan.
 *
 * @package StaticSiteImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetPublications;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CompiledAssets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EntityMarkup;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

/**
 * Replaces theme URLs with attachment URLs and IDs in the prepared values that
 * reference an uploaded asset, and leaves every other prepared value alone.
 *
 * Those values are document and runtime entity markup, bound post fields,
 * menus, document links and scripts, theme writes, and the resolution record.
 */
final class Static_Site_Importer_Attachment_Binding {
	/** @var array<string,mixed> Canonical plan. */
	private array $plan;
	private string $theme_uri;
	/** @var array<string,array{id:int,url:string}> Uploaded attachments by asset token. */
	private array $attachments;
	/** @var array<string,string> Canonical token => destination URL, attachments included. */
	private array $references;
	/** @var array<string,string> Theme URL => canonical token it was prepared from. */
	private array $theme_urls;
	/** @var array<string,true> Source paths of documents that reference an uploaded asset. */
	private array $documents = array();
	/** @var array<string,BlockMarkupIndex> Block positions of bound documents by source path. */
	private array $indexes = array();

	/**
	 * @param array<string,mixed>                    $plan        Canonical plan.
	 * @param string                                 $theme_uri   Theme URI the plan was prepared against.
	 * @param array<string,array{id:int,url:string}> $resolutions Uploaded attachments by asset token.
	 */
	public function __construct( array $plan, string $theme_uri, array $resolutions ) {
		$this->plan        = $plan;
		$this->theme_uri   = $theme_uri;
		$this->attachments = WordPressSitePlanResolver::normalizeAttachments( $resolutions, $plan['assets'] );
		$this->references  = WordPressSitePlanResolver::references( $plan['reference_tokens'], $theme_uri, $this->attachments );
		$this->theme_urls  = array_flip( WordPressSitePlanResolver::references( $plan['reference_tokens'], $theme_uri ) );
		foreach ( array( 'pages', 'template_parts', 'templates', 'synced_patterns' ) as $group ) {
			foreach ( $plan[ $group ] ?? array() as $document ) {
				if ( isset( $document['source_path'] ) && $this->references_upload( (string) $document['canonical_block_markup'] ) ) {
					$this->documents[ (string) $document['source_path'] ] = true;
				}
			}
		}
	}

	/** Whether a document holds an uploaded asset. */
	private function binds_document( string $source_path ): bool {
		return isset( $this->documents[ $source_path ] );
	}

	/**
	 * Bind the resolved projection the plan was prepared into.
	 *
	 * @param array<string,mixed> $resolved Resolved projection without runtime entity bindings.
	 * @return array<string,mixed>
	 */
	public function resolved( array $resolved ): array {
		foreach ( array( 'pages', 'template_parts', 'templates', 'synced_patterns' ) as $group ) {
			foreach ( $resolved[ $group ] ?? array() as $index => $document ) {
				// A classic theme clears its page blocks; they stay cleared.
				if ( '' !== $document['resolved_block_markup'] && $this->references_upload( (string) $document['canonical_block_markup'] ) ) {
					$resolved[ $group ][ $index ]['resolved_block_markup'] = $this->markup( $document['canonical_block_markup'] );
				}
				foreach ( array( 'links', 'scripts' ) as $kind ) {
					$declarations = $document['document_metadata'][ $kind ] ?? null;
					foreach ( is_array( $declarations ) ? $declarations : array() as $position => $declaration ) {
						if ( is_string( $declaration['asset_reference'] ?? null ) && $this->references_upload( $declaration['asset_reference'] ) ) {
							$resolved[ $group ][ $index ]['document_metadata'][ $kind ][ $position ]['resolved_url'] = strtr( $declaration['asset_reference'], $this->references );
						}
					}
				}
			}
		}
		foreach ( $this->plan['pages'] as $index => $page ) {
			foreach ( $page['metadata']['post_meta'] ?? array() as $key => $value ) {
				if ( is_string( $value ) && $this->references_upload( $value ) ) {
					$resolved['pages'][ $index ]['metadata']['post_meta'][ $key ] = strtr( $value, $this->references );
				}
			}
		}
		foreach ( $resolved['menus'] ?? array() as $index => $menu ) {
			if ( is_string( $menu['block_markup'] ?? null ) && $this->references_upload( $menu['block_markup'] ) ) {
				$resolved['menus'][ $index ]['resolved_block_markup'] = strtr( $menu['block_markup'], $this->references );
			}
		}
		foreach ( $resolved['runtime_declarations'] as $index => $declaration ) {
			$entities = is_array( $declaration['payload']['entities'] ?? null ) ? $this->entities( $declaration['payload']['entities'] ) : null;
			if ( null !== $entities && $entities !== $declaration['payload']['entities'] ) {
				$declaration['payload']['entities'] = $entities;
				unset( $declaration['payload_hash'], $declaration['content_hash'] );
				$resolved['runtime_declarations'][ $index ] = RuntimeDeclarations::normalizeList( array( $declaration ), false )[0];
			}
		}
		foreach ( $resolved['runtime_entity_resolution'] ?? array() as $index => $resolution ) {
			$resolved['runtime_entity_resolution'][ $index ]['entities'] = $this->entities( $resolution['entities'] );
		}
		return $this->writes( $resolved );
	}

	/**
	 * Bind provider fragments that were prepared against theme URLs.
	 *
	 * @param array<int|string,mixed> $bindings Runtime entity bindings.
	 * @return array<int|string,mixed>
	 */
	public function entity_bindings( array $bindings ): array {
		foreach ( $bindings as $index => $binding ) {
			foreach ( array( 'search_block_markup', 'replacement_block_markup', 'archive_replacement_block_markup' ) as $key ) {
				if ( is_string( $binding[ $key ] ?? null ) ) {
					$bindings[ $index ][ $key ] = $this->fragment( $binding[ $key ], (string) ( $binding['source_path'] ?? '' ) );
				}
			}
			// The resolved fragment is the materialized block; its proof hash follows it.
			if ( '' !== (string) ( $binding['materialized_block_hash'] ?? '' ) ) {
				$bindings[ $index ]['materialized_block_hash'] = hash( 'sha256', (string) $bindings[ $index ]['replacement_block_markup'] );
			}
		}
		return $bindings;
	}

	/** Bind a previously admitted projection without rebuilding its block fallbacks. */
	public function bind_admitted_markup( string $markup, bool $portable = false ): string {
		$canonical = $portable ? $markup : strtr( $markup, $this->theme_urls );
		return $this->references_upload( $canonical ) ? WordPressSitePlanResolver::resolveMarkup( $canonical, $this->references, $this->attachments, $portable ) : $markup;
	}

	/** Bind attachment URLs and IDs in block markup that holds tokens or theme URLs. */
	private function markup( string $markup ): string {
		return WordPressSitePlanResolver::resolveMarkup( strtr( $markup, $this->theme_urls ), $this->references, $this->attachments );
	}

	/**
	 * Bind a fragment of a document. A fragment of a bound document follows its
	 * serialization even when the fragment holds no uploaded asset itself.
	 */
	private function fragment( string $markup, string $source_path = '' ): string {
		return $this->binds_document( $source_path ) || $this->references_upload( strtr( $markup, $this->theme_urls ) ) ? $this->markup( $markup ) : $markup;
	}

	private function references_upload( string $content ): bool {
		if ( ! str_contains( $content, WordPressSitePlan::TOKEN_PREFIX ) ) {
			return false;
		}
		preg_match_all( '/' . preg_quote( WordPressSitePlan::TOKEN_PREFIX, '/' ) . '([^{}]+)\}\}/', $content, $matches );
		return array() !== array_intersect_key( array_flip( $matches[1] ), $this->attachments );
	}

	/**
	 * Bind entity markup and move each block anchor to its place in the bound document.
	 *
	 * @param array<int|string,mixed> $entities Resolved runtime entities.
	 * @return array<int|string,mixed>
	 */
	private function entities( array $entities ): array {
		foreach ( $entities as $index => $entity ) {
			if ( ! is_array( $entity['bindings'] ?? null ) ) {
				continue;
			}
			$entity = EntityMarkup::map( $entity, fn( string $markup ): string => $this->fragment( $markup ) );
			foreach ( $entity['bindings'] as $position => $binding ) {
				if ( is_array( $binding ) && isset( $binding['position']['block_index'], $binding['search_block_markup'], $binding['source_path'] ) && $this->binds_document( (string) $binding['source_path'] ) ) {
					$entity['bindings'][ $position ] = $this->anchor( $binding );
				}
			}
			$entities[ $index ] = $entity;
		}
		return $entities;
	}

	/**
	 * Move one anchor to its block in the bound document. Attachment IDs change
	 * block lengths but never the number or order of blocks.
	 *
	 * @param array<string,mixed> $binding Resolved block binding.
	 * @return array<string,mixed>
	 */
	private function anchor( array $binding ): array {
		$source_path = (string) $binding['source_path'];
		if ( ! isset( $this->indexes[ $source_path ] ) ) {
			$documents                     = array_column( array_merge( $this->plan['pages'], $this->plan['template_parts'], $this->plan['synced_patterns'] ?? array(), $this->plan['templates'] ), 'canonical_block_markup', 'source_path' );
			$this->indexes[ $source_path ] = new BlockMarkupIndex( $this->markup( (string) $documents[ $source_path ] ) );
		}
		$index  = $this->indexes[ $source_path ];
		$range  = $index->ranges()[ $binding['position']['block_index'] ] ?? null;
		$search = $this->markup( $binding['search_block_markup'] );
		if ( null === $range || substr( $index->markup, $range['offset'], $range['length'] ) !== $search ) {
			// ssi-error-class: integrity
			throw new InvalidArgumentException( 'WordPress site plan runtime binding resolved anchor is detached from its source document.' );
		}
		$binding['search_block_markup'] = $search;
		$binding['occurrence']          = HtmlTagScanner::occurrenceAtOffset( $index->markup, $search, $range['offset'] );
		$binding['position']            = array_replace( $binding['position'], $range );
		return $binding;
	}

	/**
	 * Drop the theme writes that became attachments and bind the writes that
	 * reference them. Importer additions follow the resolved payload they extend.
	 *
	 * @param array<string,mixed> $resolved Resolved projection with bound documents.
	 * @return array<string,mixed>
	 */
	private function writes( array $resolved ): array {
		$uploaded = array();
		foreach ( $this->plan['assets'] as $asset ) {
			if ( isset( $this->attachments[ $asset['token'] ] ) ) {
				$uploaded[ $asset['target_path'] ] = true;
			}
		}
		$remaining = static fn( array $write ): bool => ! isset( $uploaded[ $write['target_path'] ] );
		// The plan was validated with these writes present; prove what may still need them.
		$canonical_writes = array_filter( $this->plan['writes'], $remaining );
		$by_target        = array_column( $canonical_writes, null, 'target_path' );
		AssetPublications::assertDeclarations( $resolved['runtime_declarations'], $this->plan['assets'], $by_target );
		CompiledAssets::assertFontMaterialization( $this->plan['theme'], $this->plan['assets'], $by_target );

		$tokens             = $this->plan['reference_tokens'];
		$resolved['writes'] = array_values( array_filter( $resolved['writes'], $remaining ) );
		foreach ( $resolved['writes'] as $index => $write ) {
			$canonical = $write['canonical_payload'] ?? null;
			if ( ! is_string( $canonical ) || ! $this->references_upload( $canonical ) ) {
				continue;
			}
			$target   = (string) $write['target_path'];
			$prepared = (string) $write['payload']['data'];
			if ( 'functions.php' === $target || str_starts_with( $target, 'templates/' ) || str_starts_with( $target, 'parts/' ) ) {
				// Theme bootstrap and template files keep their tokens and gain attachment IDs.
				$data = WordPressSitePlanResolver::resolveWritePayload( $prepared, $tokens, $this->theme_uri, $target, $this->attachments );
			} else {
				$length = strlen( WordPressSitePlanResolver::resolveWritePayload( $canonical, $tokens, $this->theme_uri, $target ) );
				$data   = WordPressSitePlanResolver::resolveWritePayload( $canonical, $tokens, $this->theme_uri, $target, $this->attachments ) . substr( $prepared, $length );
			}
			$resolved['writes'][ $index ]['payload']['data'] = $data;
			$resolved['writes'][ $index ]['payload_hash']    = hash( 'sha256', $data );
		}
		$resolved['resolution']['asset_publication_references'] = WordPressSitePlanResolver::publicationReferences( $resolved['runtime_declarations'], $tokens, $canonical_writes, $this->theme_uri, $this->attachments );
		$resolved['resolution']['attachment_resolutions']       = $this->attachments;
		return $resolved;
	}
}
