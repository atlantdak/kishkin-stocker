<?php
/**
 * Stocker - CSV writer.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Csv;

defined( 'ABSPATH' ) || exit;

/**
 * Writes spreadsheet-safe CSV rows to a stream.
 *
 * Text starting with `=`, `+`, `-`, `@`, tab or CR gets a leading `'` so spreadsheets don't run it as a formula
 * (WooCommerce's `WC_CSV_Exporter::escape_data()` rule); integers and plain decimals stay numbers.
 *
 * @since 1.0.0
 */
final class CsvWriter {

	public const FORMULA_TRIGGERS = array( '=', '+', '-', '@', "\t", "\r" );

	private const DECIMAL = '/^-?\d+(?:\.\d+)?$/';

	/**
	 * Constructor.
	 *
	 * @param mixed $stream Writable stream.
	 *
	 * @phpstan-param resource $stream
	 */
	public function __construct( private readonly mixed $stream ) {
	}

	/**
	 * Writes the UTF-8 byte order mark, so spreadsheet apps read the file as UTF-8.
	 *
	 * @since 1.0.0
	 */
	public function bom(): void {
		fwrite( $this->stream, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streams the download; WP_Filesystem cannot stream.
	}

	/**
	 * Writes one row.
	 *
	 * @since 1.0.0
	 *
	 * @param array $cells Cells.
	 *
	 * @phpstan-param list<string|int|null> $cells
	 */
	public function row( array $cells ): void {
		fputcsv( $this->stream, array_map( array( self::class, 'cell' ), $cells ), ',', '"', '' );
	}

	/**
	 * One cell's text.
	 *
	 * @since 1.0.0
	 *
	 * @param string|int|null $value Value.
	 */
	public static function cell( string|int|null $value ): string {
		if ( null === $value ) {
			return '';
		}

		if ( is_int( $value ) || 1 === preg_match( self::DECIMAL, $value ) ) {
			return (string) $value;
		}

		return in_array( mb_substr( $value, 0, 1 ), self::FORMULA_TRIGGERS, true ) ? "'" . $value : $value;
	}
}
