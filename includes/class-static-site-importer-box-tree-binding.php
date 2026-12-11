<?php
/**
 * Keeps capture box-tree evidence bound across importer rewrites.
 *
 * A capture box-tree sidecar (`box-tree/**.json`) binds its geometry to one
 * document by `source_path` and the SHA-256 of the document bytes the capture
 * saw (`source_hash`). Blocks Engine loads a sidecar only when that digest
 * matches the document it receives. The importer must rewrite documents
 * before compilation (inert client-script policy, capture-selected images),
 * so a rewriting step reports each document it changed and this class moves
 * the sidecar binding from the bytes it verified to the bytes it hands on.
 * Capture node ids are attributes the rewrites keep, so the evidence still
 * names the same elements.
 *
 * @package StaticSiteImporter
 */

defined( 'ABSPATH' ) || exit;

/** Rebinds verified capture box-tree sidecars to the documents SSI rewrote. */
final class Static_Site_Importer_Box_Tree_Binding {

	/**
	 * Move each sidecar bound to a rewritten document onto its new bytes.
	 *
	 * Only a sidecar whose `source_hash` names the exact bytes the rewriting
	 * step read is rebound; a stale or foreign binding stays as it is, so
	 * Blocks Engine still refuses it.
	 *
	 * @param array<int,mixed>                       $files    Artifact files after the rewrite.
	 * @param array<string,array{0:string,1:string}> $rewrites Source path => array( SHA-256 before, SHA-256 after ).
	 * @param object|null                            $reader   Payload reader for reference-backed sidecars.
	 * @return array<int,mixed> Files with rebound sidecars.
	 */
	public static function carry( array $files, array $rewrites, ?object $reader = null ): array {
		$rewrites = array_filter( $rewrites, static fn( array $hashes ): bool => $hashes[0] !== $hashes[1] );
		if ( array() === $rewrites ) {
			return $files;
		}
		if ( ! class_exists( 'Static_Site_Importer_Content_Policy' ) ) {
			require_once __DIR__ . '/class-static-site-importer-content-policy.php';
		}
		foreach ( $files as $index => $file ) {
			if ( ! is_array( $file ) || ! \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::isSidecarPath( (string) ( $file['path'] ?? '' ) ) ) {
				continue;
			}
			$bytes = Static_Site_Importer_Content_Policy::file_bytes( $file, $reader, true );
			if ( ! is_string( $bytes ) || strlen( $bytes ) > \Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::MAX_BYTES ) {
				continue;
			}
			$tree   = json_decode( $bytes, true );
			$source = is_array( $tree ) && is_string( $tree['source_path'] ?? null ) ? $tree['source_path'] : '';
			$hash   = is_array( $tree ) && is_string( $tree['source_hash'] ?? null ) ? strtolower( $tree['source_hash'] ) : '';
			if ( ! isset( $rewrites[ $source ] ) || ! hash_equals( $rewrites[ $source ][0], $hash ) ) {
				continue;
			}
			// Replace the digest in place: the rest of the evidence keeps its bytes.
			$rebound = preg_replace(
				'/("source_hash"\s*:\s*")' . preg_quote( $tree['source_hash'], '/' ) . '"/',
				'${1}' . $rewrites[ $source ][1] . '"',
				$bytes
			);
			if ( ! is_string( $rebound ) || $rebound === $bytes ) {
				continue;
			}
			$files[ $index ] = self::with_content( $file, $rebound );
		}
		return $files;
	}

	/**
	 * A sidecar carrying rebound bytes as its only payload.
	 *
	 * @param array<string,mixed> $file    Sidecar file.
	 * @param string              $content Rebound bytes.
	 * @return array<string,mixed>
	 */
	private static function with_content( array $file, string $content ): array {
		unset( $file['payload_reference'], $file['content_base64'], $file['encoding'], $file['binary'] );
		if ( is_array( $file['payload'] ?? null ) ) {
			unset( $file['payload'] );
		}
		$file['content'] = $content;
		if ( array_key_exists( 'bytes', $file ) ) {
			$file['bytes'] = strlen( $content );
		}
		foreach ( array( 'sha256', 'hash' ) as $digest ) {
			if ( is_string( $file[ $digest ] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $file[ $digest ] ) ) {
				$file[ $digest ] = hash( 'sha256', $content );
			}
		}
		return $file;
	}
}
