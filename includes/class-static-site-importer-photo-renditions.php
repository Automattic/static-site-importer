<?php
/**
 * One product photo from the files a source page serves of it.
 *
 * @package StaticSiteImporter
 */
defined( 'ABSPATH' ) || exit;

/**
 * A source serves one photo in several sizes, often without a srcset: one file
 * per device, and a small one in its product data. Their names and addresses
 * are no evidence. The pixels are: at one small size they are the same picture.
 */
final class Static_Site_Importer_Photo_Renditions {
	/** Side of the picture two files are compared at. */
	private const SAMPLE = 16;

	/** Mean and largest channel difference recompressing or sharpening one picture leaves at that size. */
	private const MEAN_DIFFERENCE = 2.0;
	private const MAX_DIFFERENCE  = 24;

	/** @var array<string,list<int>|null> Samples by content hash. */
	private static array $samples = array();

	/**
	 * The largest file the page shows of this photo, with every shown size of it.
	 *
	 * @param array{bytes:string,mime_type:string,target_path:string,theme_dir:string,record:array|null,renditions?:array<string,string>} $image Resolved product image (`bytes`, `target_path`, ...).
	 * @param list<array{bytes:string,mime_type:string,target_path:string,theme_dir:string,record:array|null,renditions?:array<string,string>}> $shown Images the product's page shows, in the same shape.
	 * @return array{bytes:string,mime_type:string,target_path:string,theme_dir:string,record:array|null,renditions?:array<string,string>} The image, or the larger one, with its `renditions`.
	 */
	public static function largest( array $image, array $shown ): array {
		$own = self::size( $image['bytes'] );
		if ( null === $own ) {
			return $image;
		}
		$family = array();
		foreach ( $shown as $candidate ) {
			$size = self::size( $candidate['bytes'] );
			$same = null !== $size && $candidate['target_path'] === $image['target_path'];
			// Photos of one size are a gallery's different photos, not one photo's sizes.
			if ( null === $size || ( ! $same && ( $size[0] === $own[0] || ! wp_image_matches_ratio( $own[0], $own[1], $size[0], $size[1] ) || ! self::same_picture( $image['bytes'], $candidate['bytes'] ) ) ) ) {
				continue;
			}
			// Two files of one size: the lighter one.
			if ( ! isset( $family[ $size[0] ] ) || strlen( $candidate['bytes'] ) < strlen( $family[ $size[0] ]['bytes'] ) ) {
				$family[ $size[0] ] = $candidate;
			}
		}
		if ( ! $family ) {
			return $image;
		}
		ksort( $family );
		$largest = max( array_keys( $family ) );
		$photo   = $largest > $own[0] ? $family[ $largest ] : $image;
		if ( count( $family ) > 1 ) {
			$photo['renditions'] = array_column( $family, 'bytes', 'target_path' );
		}
		return $photo;
	}

	/** @return array{0:int,1:int}|null Pixel size of a raster image. */
	private static function size( string $bytes ): ?array {
		$size = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Captured bytes that are no raster image have no size.
		return is_array( $size ) && $size[0] > 0 && $size[1] > 0 ? array( $size[0], $size[1] ) : null;
	}

	private static function same_picture( string $one, string $two ): bool {
		$one = self::sample( $one );
		$two = self::sample( $two );
		if ( null === $one || null === $two ) {
			return false;
		}
		$differences = array_map( static fn( int $a, int $b ): int => abs( $a - $b ), $one, $two );
		return $differences && max( $differences ) <= self::MAX_DIFFERENCE && array_sum( $differences ) / count( $differences ) <= self::MEAN_DIFFERENCE;
	}

	/** @return list<int>|null Channel values of the picture at the compared size; null when this server cannot read the format. */
	private static function sample( string $bytes ): ?array {
		$hash = hash( 'sha256', $bytes );
		if ( ! array_key_exists( $hash, self::$samples ) ) {
			self::$samples[ $hash ] = self::imagick_sample( $bytes ) ?? self::gd_sample( $bytes );
		}
		return self::$samples[ $hash ];
	}

	/** @return list<int>|null */
	private static function imagick_sample( string $bytes ): ?array {
		if ( ! class_exists( 'Imagick' ) ) {
			return null;
		}
		try {
			$image = new Imagick();
			$image->readImageBlob( $bytes );
			$image->setImageBackgroundColor( 'white' );
			$image = $image->mergeImageLayers( Imagick::LAYERMETHOD_FLATTEN );
			$image->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			$image->resizeImage( self::SAMPLE, self::SAMPLE, Imagick::FILTER_BOX, 1 );
			return array_map( 'intval', $image->exportImagePixels( 0, 0, self::SAMPLE, self::SAMPLE, 'RGB', Imagick::PIXEL_CHAR ) );
		} catch ( Exception ) {
			return null;
		}
	}

	/** @return list<int>|null */
	private static function gd_sample( string $bytes ): ?array {
		$image = function_exists( 'imagecreatefromstring' ) ? @imagecreatefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A format this server cannot read has no sample.
		if ( false === $image ) {
			return null;
		}
		$small = imagecreatetruecolor( self::SAMPLE, self::SAMPLE );
		imagefill( $small, 0, 0, (int) imagecolorallocate( $small, 255, 255, 255 ) );
		imagecopyresampled( $small, $image, 0, 0, 0, 0, self::SAMPLE, self::SAMPLE, imagesx( $image ), imagesy( $image ) );
		$values = array();
		for ( $y = 0; $y < self::SAMPLE; $y++ ) {
			for ( $x = 0; $x < self::SAMPLE; $x++ ) {
				$color = (int) imagecolorat( $small, $x, $y );
				array_push( $values, ( $color >> 16 ) & 255, ( $color >> 8 ) & 255, $color & 255 );
			}
		}
		return $values;
	}
}
