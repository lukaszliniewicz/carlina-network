<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The file to store in place of a picture: a copy of a JPEG, PNG or WebP with its position and other
 * metadata removed, turned upright when its orientation needs it (see IARF_Media_Image_Normaliser).
 * Anything else is stored as it is. A copy is deleted when this object goes out of scope, so keep the
 * object in a variable for as long as its path is in use.
 */
final class IARF_Media_Picture_Copy {
	private string $path;
	private string $copy;

	private function __construct( string $path, string $copy ) {
		$this->path = $path;
		$this->copy = $copy;
	}

	/**
	 * @return self|WP_Error
	 */
	public static function prepare( string $source ): self|WP_Error {
		$mime = IARF_Media_Image_Normaliser::picture_mime( $source );
		if ( null === $mime ) {
			return new self( $source, '' );
		}
		$directory = IARF_Media_Storage_Manager::prepare_work_dir( 'picture-copies' );
		if ( is_wp_error( $directory ) ) {
			return $directory;
		}
		$extension = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ][ $mime ];
		$destination = trailingslashit( (string) $directory ) . bin2hex( random_bytes( 16 ) ) . '.' . $extension;
		$picture = IARF_Media_Image_Normaliser::normalise( $source, $destination );
		if ( is_wp_error( $picture ) ) {
			return $picture;
		}
		if ( ! is_array( $picture ) ) {
			return new self( $source, '' );
		}
		return new self( (string) $picture['path'], (string) $picture['path'] );
	}

	public function path(): string {
		return $this->path;
	}

	public function __destruct() {
		if ( '' !== $this->copy && is_file( $this->copy ) ) {
			wp_delete_file( $this->copy );
		}
	}
}
