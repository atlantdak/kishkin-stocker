<?php
/**
 * Stocker - CSV import report.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Import;

defined( 'ABSPATH' ) || exit;

/**
 * What an import would change (dry run) or changed, and the row errors that block it.
 *
 * @since 1.0.0
 */
final class ImportReport {

	public const MAX_ERRORS = 50;

	/**
	 * New records.
	 *
	 * @var int
	 */
	public int $created = 0;

	/**
	 * Changed records.
	 *
	 * @var int
	 */
	public int $updated = 0;

	/**
	 * Records already matching the file.
	 *
	 * @var int
	 */
	public int $unchanged = 0;

	/**
	 * Records or products written by the apply, also when it stopped.
	 *
	 * @var int
	 */
	public int $applied = 0;

	/**
	 * Whether a database failure stopped the apply after `$applied` writes.
	 *
	 * @var bool
	 */
	public bool $failed = false;

	/**
	 * First errors.
	 *
	 * @var list<array{row: int, field: string, code: string}>
	 */
	private array $errors = array();

	/**
	 * All errors.
	 *
	 * @var int
	 */
	private int $error_count = 0;

	/**
	 * Constructor.
	 *
	 * @param string $type    `items` or `compositions`.
	 * @param bool   $dry_run Whether nothing is written.
	 * @param int    $rows    Data rows in the file.
	 */
	public function __construct(
		public readonly string $type,
		public readonly bool $dry_run,
		public readonly int $rows
	) {
	}

	/**
	 * Records a row error; only the first MAX_ERRORS are listed.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $row   Spreadsheet row number (header = 1).
	 * @param string $field Column.
	 * @param string $code  Error code.
	 */
	public function error( int $row, string $field, string $code ): void {
		++$this->error_count;

		if ( count( $this->errors ) < self::MAX_ERRORS ) {
			$this->errors[] = array(
				'row'   => $row,
				'field' => $field,
				'code'  => $code,
			);
		}
	}

	/**
	 * Whether any row has an error.
	 *
	 * @since 1.0.0
	 */
	public function has_errors(): bool {
		return $this->error_count > 0;
	}

	/**
	 * REST response.
	 *
	 * @since 1.0.0
	 *
	 * @return array{type: string, dry_run: bool, rows: int, created: int, updated: int, unchanged: int, errors: list<array{row: int, field: string, code: string}>, error_count: int, applied: int, failed: bool}
	 */
	public function to_array(): array {
		return array(
			'type'        => $this->type,
			'dry_run'     => $this->dry_run,
			'rows'        => $this->rows,
			'created'     => $this->created,
			'updated'     => $this->updated,
			'unchanged'   => $this->unchanged,
			'errors'      => $this->errors,
			'error_count' => $this->error_count,
			'applied'     => $this->applied,
			'failed'      => $this->failed,
		);
	}
}
