<?php
/**
 * One product photo from the files a source serves of it.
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

	/** @var array<string,list<int>|null> Samples by content hash and shape. */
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

	/**
	 * What a picture shows, small enough to keep for every picture of a listing.
	 *
	 * @return array{width:int,height:int,bytes:int,sample:list<int>}|null Null when this server cannot read the picture.
	 */
	public static function look( string $bytes ): ?array {
		$size   = self::size( $bytes );
		$sample = null === $size ? null : self::sample( $bytes );
		return null === $size || null === $sample ? null : array(
			'width'  => $size[0],
			'height' => $size[1],
			'bytes'  => strlen( $bytes ),
			'sample' => $sample,
		);
	}

	/**
	 * The files a listing shows of this photo cut to another shape, around its
	 * center: one per size.
	 *
	 * @param string $photo Bytes of the whole photo.
	 * @param array<string,array{width:int,height:int,bytes:int,sample:list<int>}> $looks Pictures the listing shows, by target path.
	 * @return list<string> Target paths, narrowest first.
	 */
	public static function crops( string $photo, array $looks ): array {
		$own   = self::size( $photo );
		$crops = array();
		foreach ( null === $own ? array() : $looks as $target_path => $look ) {
			// A pixel of rounding is no other shape.
			if ( $look['width'] > $own[0] || $look['height'] > $own[1] || abs( $look['width'] * $own[1] / $own[0] - $look['height'] ) <= 1 ) {
				continue;
			}
			$sample = self::sample( $photo, $look['width'] / $look['height'] );
			if ( null === $sample || ! self::same_sample( $sample, $look['sample'] ) ) {
				continue;
			}
			$key = sprintf( '%06d-%06d', $look['width'], $look['height'] );
			// Two files of one size: the lighter one.
			if ( ! isset( $crops[ $key ] ) || $look['bytes'] < $looks[ $crops[ $key ] ]['bytes'] ) {
				$crops[ $key ] = $target_path;
			}
		}
		ksort( $crops );
		return array_values( $crops );
	}

	/** @return array{0:int,1:int}|null Pixel size of a raster image. */
	private static function size( string $bytes ): ?array {
		$size = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Captured bytes that are no raster image have no size.
		return is_array( $size ) && $size[0] > 0 && $size[1] > 0 ? array( $size[0], $size[1] ) : null;
	}

	private static function same_picture( string $one, string $two ): bool {
		$one = self::sample( $one );
		$two = self::sample( $two );
		return null !== $one && null !== $two && self::same_sample( $one, $two );
	}

	/**
	 * @param list<int> $one Channel values.
	 * @param list<int> $two Channel values.
	 */
	private static function same_sample( array $one, array $two ): bool {
		$total = 0;
		foreach ( $one as $index => $value ) {
			$difference = abs( $value - ( $two[ $index ] ?? PHP_INT_MAX ) );
			$total     += $difference;
			// Other pictures leave here, mostly within a few channels.
			if ( $difference > self::MAX_DIFFERENCE ) {
				return false;
			}
		}
		return $one && $total / count( $one ) <= self::MEAN_DIFFERENCE;
	}

	/**
	 * Channel values of the picture at the compared size; null when this server cannot read the format.
	 *
	 * @param float|null $ratio Width by height of the part around the center to compare, or the whole picture.
	 * @return list<int>|null
	 */
	private static function sample( string $bytes, ?float $ratio = null ): ?array {
		$hash = hash( 'sha256', $bytes ) . ( null === $ratio ? '' : sprintf( ' %.3F', $ratio ) );
		if ( ! array_key_exists( $hash, self::$samples ) ) {
			self::$samples[ $hash ] = self::imagick_sample( $bytes, $ratio ) ?? self::gd_sample( $bytes, $ratio );
		}
		return self::$samples[ $hash ];
	}

	/** @return array{0:int,1:int,2:int,3:int} Width, height, left and top of the largest part of this ratio around the center. */
	private static function part( int $width, int $height, ?float $ratio ): array {
		$ratio     ??= $width / $height;
		$part_width  = max( 1, min( $width, (int) round( $height * $ratio ) ) );
		$part_height = max( 1, min( $height, (int) round( $width / $ratio ) ) );
		return array( $part_width, $part_height, intdiv( $width - $part_width, 2 ), intdiv( $height - $part_height, 2 ) );
	}

	/** @return list<int>|null */
	private static function imagick_sample( string $bytes, ?float $ratio ): ?array {
		if ( ! class_exists( 'Imagick' ) ) {
			return null;
		}
		try {
			$image = new Imagick();
			$image->readImageBlob( $bytes );
			$image->setImageBackgroundColor( 'white' );
			$image = $image->mergeImageLayers( Imagick::LAYERMETHOD_FLATTEN );
			$image->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			$image->cropImage( ...self::part( $image->getImageWidth(), $image->getImageHeight(), $ratio ) );
			$image->resizeImage( self::SAMPLE, self::SAMPLE, Imagick::FILTER_BOX, 1 );
			return array_map( 'intval', $image->exportImagePixels( 0, 0, self::SAMPLE, self::SAMPLE, 'RGB', Imagick::PIXEL_CHAR ) );
		} catch ( Exception ) {
			return null;
		}
	}

	/** @return list<int>|null */
	private static function gd_sample( string $bytes, ?float $ratio ): ?array {
		$image = function_exists( 'imagecreatefromstring' ) ? @imagecreatefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A format this server cannot read has no sample.
		if ( false === $image ) {
			return null;
		}
		$small = imagecreatetruecolor( self::SAMPLE, self::SAMPLE );
		imagefill( $small, 0, 0, (int) imagecolorallocate( $small, 255, 255, 255 ) );
		list( $width, $height, $left, $top ) = self::part( imagesx( $image ), imagesy( $image ), $ratio );
		imagecopyresampled( $small, $image, 0, 0, $left, $top, self::SAMPLE, self::SAMPLE, $width, $height );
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
