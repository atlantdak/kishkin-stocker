<?php
/**
 * Stocker - CSV reader.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Csv;

use Stocker\Domain\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * Parses an uploaded CSV file: optional UTF-8 BOM, `,` or `;` delimiter (spreadsheets in Russian and Ukrainian
 * locales save `;`), header names case-insensitive, `'` formula escapes from `CsvWriter` removed.
 *
 * @since 1.0.0
 */
final class CsvReader {

	/**
	 * Parses the whole file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $contents File contents (UTF-8).
	 * @param int    $max_rows Most data rows accepted.
	 * @return array{columns: list<string>, rows: array<int, array<string, string>>} Rows keyed by spreadsheet row number.
	 *
	 * @throws ValidationException When the file is empty (`file: empty`) or has too many rows (`file: too_many_rows`).
	 */
	public static function parse( string $contents, int $max_rows ): array {
		if ( str_starts_with( $contents, "\xEF\xBB\xBF" ) ) {
			$contents = substr( $contents, 3 );
		}

		$first_line = strtok( $contents, "\r\n" );
		$delimiter  = false !== $first_line && substr_count( $first_line, ';' ) > substr_count( $first_line, ',' ) ? ';' : ',';
		$stream     = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory parsing buffer.

		if ( false === $stream ) {
			throw new ValidationException( array( 'file' => 'empty' ) );
		}

		fwrite( $stream, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory parsing buffer.
		rewind( $stream );

		try {
			$header = fgetcsv( $stream, 0, $delimiter, '"', '' );

			if ( false === $header || array( null ) === $header ) {
				throw new ValidationException( array( 'file' => 'empty' ) );
			}

			$columns = array_map( static fn ( ?string $name ): string => strtolower( trim( (string) $name ) ), $header );
			$rows    = array();
			$number  = 1;
			$record  = fgetcsv( $stream, 0, $delimiter, '"', '' );

			while ( false !== $record ) {
				++$number;
				$row = array();

				foreach ( $columns as $index => $column ) {
					if ( '' !== $column ) {
						$row[ $column ] = self::unescape( trim( (string) ( $record[ $index ] ?? '' ) ) );
					}
				}

				if ( '' !== implode( '', $row ) ) {
					if ( count( $rows ) >= $max_rows ) {
						throw new ValidationException( array( 'file' => 'too_many_rows' ) );
					}

					$rows[ $number ] = $row;
				}

				$record = fgetcsv( $stream, 0, $delimiter, '"', '' );
			}//end while

			return array(
				'columns' => $columns,
				'rows'    => $rows,
			);
		} finally {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory parsing buffer.
		}//end try
	}

	/**
	 * Decimal comma → dot when unambiguous (`12,5`, `-0,25`); anything else unchanged.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Cell.
	 */
	public static function decimal( string $value ): string {
		return 1 === preg_match( '/^-?\d+,\d{1,4}$/', $value ) ? str_replace( ',', '.', $value ) : $value;
	}

	/**
	 * Removes the `'` that `CsvWriter` puts before a formula trigger character.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Cell.
	 */
	public static function unescape( string $value ): string {
		return strlen( $value ) > 1 && "'" === $value[0] && in_array( $value[1], CsvWriter::FORMULA_TRIGGERS, true ) ? substr( $value, 1 ) : $value;
	}
}
