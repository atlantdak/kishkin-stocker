<?php
/**
 * Stocker - Build asset metadata and URLs.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `@wordpress/scripts` build metadata and URLs.
 *
 * @since 1.0.0
 */
final class BuildAssets {

	/**
	 * Build asset metadata written by `@wordpress/scripts`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Entry name.
	 * @return array{dependencies: array<int, string>, version: string}
	 *
	 * @phpstan-return array{dependencies: list<non-empty-string>, version: string}
	 */
	public function asset( string $name ): array {
		$file  = STOCKER_DIR . 'build/' . $name . '.asset.php';
		$asset = is_readable( $file ) ? require $file : array();

		$dependencies = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] )
			? $this->non_empty_strings( $asset['dependencies'] )
			: array();

		$version = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : STOCKER_VERSION;

		return array(
			'dependencies' => $dependencies,
			'version'      => $version,
		);
	}

	/**
	 * Non-empty string values from a mixed list, reindexed.
	 *
	 * @param array<mixed> $values Raw values.
	 *
	 * @phpstan-return list<non-empty-string>
	 */
	private function non_empty_strings( array $values ): array {
		$strings = array();

		foreach ( $values as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$strings[] = $value;
			}
		}

		return $strings;
	}

	/**
	 * Build file URL.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file File inside `build/`.
	 *
	 * @phpstan-return non-empty-string
	 */
	public function url( string $file ): string {
		$url = plugins_url( 'build/' . $file, STOCKER_FILE );

		return '' !== $url ? $url : '#';
	}

	/**
	 * JSON safe for an inline script: JSON_HEX_TAG and JSON_HEX_AMP turn `<`, `>` and `&` into `\u` escapes, and PHP
	 * escapes U+2028/U+2029 because JSON_UNESCAPED_LINE_TERMINATORS is not set.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Data.
	 */
	public function inline_json( array $data ): string {
		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );

		return false === $json ? '{}' : $json;
	}
}
