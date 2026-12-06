<?php
/**
 * Stocker - CSV export download.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Export;

use Stocker\Contracts\Registrable;
use Stocker\Csv\CsvWriter;
use Stocker\Integration\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Streams a CSV export from `admin-post.php?action=stocker_export&type=…&_wpnonce=…`.
 *
 * @since 1.0.0
 */
final class ExportController implements Registrable {

	public const ACTION = 'stocker_export';

	public const NONCE = 'stocker_export';

	/**
	 * Constructor.
	 *
	 * @param CsvExporter $exporter Exports.
	 */
	public function __construct( private readonly CsvExporter $exporter ) {
	}

	/**
	 * Hooks the logged-in admin-post action only (logged-out requests never reach it, W26).
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Sends the download and ends the request. A failure after the headers were sent is logged; the file is cut short.
	 *
	 * @since 1.0.0
	 */
	public function handle(): void {
		// Capability, nonce, type and filters first: authorize() returns or wp_die()s before anything is printed.
		$request = $this->authorize();
		$type    = $request['type'];

		// A large export streams many pages before it finishes; PHP's default max_execution_time could cut it off mid-file.
		wc_set_time_limit( 0 );
		nocache_headers();

		foreach ( $this->headers( $type ) as $name => $value ) {
			header( $name . ': ' . $value );
		}

		$stream = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the download; WP_Filesystem cannot stream.

		if ( false !== $stream ) {
			try {
				$this->exporter->export( $type, $request['filters'], new CsvWriter( $stream ) );
			} catch ( Throwable $e ) {
				Logger::error( sprintf( 'Could not export %s as CSV', $type ), $e );
			}

			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the output stream opened above.
		}

		exit;
	}

	/**
	 * Refuses the request before any output, in this order: capability (403), nonce through `check_admin_referer()`
	 * (403, W28), type (400). Then reads the History filters.
	 *
	 * @since 1.0.0
	 *
	 * @return array{type: string, filters: array<string, string>}
	 */
	public function authorize(): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export stock data.', 'kishkin-stocker' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE );

		$type = sanitize_key( $this->query( 'type' ) );

		if ( ! in_array( $type, CsvExporter::TYPES, true ) ) {
			wp_die( esc_html__( 'Unknown export.', 'kishkin-stocker' ), '', array( 'response' => 400 ) );
		}

		return array(
			'type'    => $type,
			'filters' => $this->filters(),
		);
	}

	/**
	 * Download headers.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Export type.
	 * @return array<string, string>
	 */
	public function headers( string $type ): array {
		return array(
			'Content-Type'           => 'text/csv; charset=utf-8',
			'Content-Disposition'    => sprintf( 'attachment; filename="stocker-%s-%s.csv"', $type, wp_date( 'Y-m-d' ) ),
			'X-Content-Type-Options' => 'nosniff',
		);
	}

	/**
	 * History filters from the query string, as sent by the History screen; `MovementQuery` validates them.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	private function filters(): array {
		$filters = array();

		foreach ( CsvExporter::HISTORY_FILTERS as $key ) {
			$value = $this->query( $key );

			if ( '' !== $value ) {
				$filters[ $key ] = $value;
			}
		}

		return $filters;
	}

	/**
	 * Sanitized query string value; empty when missing or not a string.
	 *
	 * @param string $key Query arg.
	 */
	private function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- authorize() verifies the nonce before any export runs; the value is sanitized below. Verified in docs/learnings/2026-09-19-phpcs-strict-suppression-audit.md §3.
		$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : null;

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}
}
