<?php
/**
 * Stocker - REST additional fields (`register_rest_field()`) for Stocker's own objects.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Integration\Logger;
use Throwable;
use WeakMap;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the fields add-ons register with `register_rest_field()` on Stocker's REST objects.
 *
 * WordPress core's `add_additional_fields_to_object()` calls every `get_callback` without isolation, and
 * `update_additional_fields_for_object()` skips a field whose request value is `null`, so Stocker runs its
 * own loops over core's registry (the `$wp_rest_additional_fields` global that
 * `WP_REST_Controller::get_additional_fields()` reads).
 *
 * A registered field whose name does not match {@see self::NAME_PATTERN} (the add-on prefix rule), or equals
 * a key of the object's own response, is ignored with one `_doing_it_wrong()` per field and request.
 *
 * @api
 * @since 1.0.0
 */
final class AdditionalFields {

	/**
	 * Allowed field names: a lowercase prefix, an underscore, then the rest (`cm_cost`, `e2e_note`).
	 *
	 * The `D` modifier makes `$` match only at the very end, so a trailing newline is rejected like in the JS rule
	 * (`client/shared/slot-rules.js`).
	 */
	public const NAME_PATTERN = '/^[a-z][a-z0-9]*_[a-z0-9_]+$/D';

	/**
	 * Field names already reported per request.
	 *
	 * @var WeakMap<WP_REST_Request, array<string, true>>
	 */
	private WeakMap $reported;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->reported = new WeakMap();
	}

	/**
	 * Adds every registered, requested field. A throwing `get_callback` is logged (Logger, source
	 * `stocker`) and its field is set to null.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data        Response array of one object.
	 * @param WP_REST_Request      $request     Request.
	 * @param string               $object_type Object type the fields are registered for.
	 * @param array<string, mixed> $schema      The object's own schema (without additional fields); its property
	 *                                          names are reserved.
	 * @param array                $reserved    Further response keys that fields must not reuse.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $reserved
	 */
	public function read( array $data, WP_REST_Request $request, string $object_type, array $schema, array $reserved = array() ): array {
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? array_keys( $schema['properties'] ) : array();
		$fields     = $this->usable( $object_type, array_merge( $reserved, $properties, array_keys( $data ) ), $request );
		$requested  = $this->requested_fields( $request );
		$context    = $request['context'];

		foreach ( $fields as $name => $field ) {
			if ( null === $field['get_callback'] ) {
				continue;
			}

			$contexts = $field['schema']['context'] ?? null;

			if ( is_string( $context ) && is_array( $contexts ) && array() !== $contexts && ! in_array( $context, $contexts, true ) ) {
				continue;
			}

			if ( null !== $requested && ! rest_is_field_included( $name, $requested ) ) {
				continue;
			}

			try {
				$data[ $name ] = call_user_func( $field['get_callback'], $data, $name, $request, $object_type );
			} catch ( Throwable $e ) {
				Logger::error( sprintf( 'REST field %1$s of %2$s failed to read', $name, $object_type ), $e );
				$data[ $name ] = null;
			}
		}//end foreach

		return $data;
	}

	/**
	 * Runs update callbacks for fields present in the request (`array_key_exists()` on `get_params()`, so
	 * null is passed through). Stops at the first `WP_Error` and returns it; a throwing callback is logged
	 * and returned as `WP_Error` 500 `stocker_addon_field_failed`.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data        Serialized object the callbacks receive.
	 * @param WP_REST_Request      $request     Request.
	 * @param string               $object_type Object type the fields are registered for.
	 * @param array                $reserved    Further response keys that fields must not reuse.
	 * @return true|WP_Error
	 *
	 * @phpstan-param list<string> $reserved
	 */
	public function update( array $data, WP_REST_Request $request, string $object_type, array $reserved = array() ): bool|WP_Error {
		$params = $request->get_params();

		foreach ( $this->usable( $object_type, array_merge( $reserved, array_keys( $data ) ), $request ) as $name => $field ) {
			if ( null === $field['update_callback'] || ! array_key_exists( $name, $params ) ) {
				continue;
			}

			try {
				$result = call_user_func( $field['update_callback'], $params[ $name ], $data, $name, $request, $object_type );
			} catch ( Throwable $e ) {
				$this->log_keeping_db_error( sprintf( 'REST field %1$s of %2$s failed to update', $name, $object_type ), $e );

				return new WP_Error(
					'stocker_addon_field_failed',
					__( 'An add-on could not save one of its fields. Nothing was saved.', 'kishkin-stocker' ),
					array( 'status' => 500 )
				);
			}

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}//end foreach

		return true;
	}

	/**
	 * Logs a failed update callback without losing the `$wpdb->last_error` it left behind.
	 *
	 * The items controller reads `$wpdb->last_error` after the callbacks to spot a deadlock, and a database-backed
	 * log handler (WooCommerce's default one) runs a query that clears it, so the value is put back after logging.
	 *
	 * @param string    $what  What failed.
	 * @param Throwable $error The caught failure.
	 */
	private function log_keeping_db_error( string $what, Throwable $error ): void {
		global $wpdb;

		$last_error = $wpdb->last_error;

		Logger::error( $what, $error );

		$wpdb->last_error = $last_error;
	}

	/**
	 * Endpoint args for the registered, writable fields (schema + `arg_options` via
	 * `rest_get_endpoint_args_for_schema()`), merged into the create/update args.
	 *
	 * @since 1.0.0
	 *
	 * @param string $object_type Object type the fields are registered for.
	 * @param string $method      `WP_REST_Server::CREATABLE` or `WP_REST_Server::EDITABLE`.
	 * @param array  $reserved    Response keys that fields must not reuse.
	 * @return array<string, array<string, mixed>>
	 *
	 * @phpstan-param list<string> $reserved
	 */
	public function args( string $object_type, string $method, array $reserved = array() ): array {
		$properties = array();

		foreach ( $this->usable( $object_type, $reserved, null ) as $name => $field ) {
			if ( null !== $field['update_callback'] && null !== $field['schema'] ) {
				$properties[ $name ] = $field['schema'];
			}
		}

		return rest_get_endpoint_args_for_schema( array( 'properties' => $properties ), $method );
	}

	/**
	 * Adds the schema of every usable registered field to an object schema (core's
	 * `add_additional_fields_schema()` would also publish ignored fields and let one replace a property
	 * of Stocker's own schema).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $own         The object's own schema (with `properties`).
	 * @param string               $object_type Object type the fields are registered for.
	 * @param array                $reserved    Response keys that fields must not reuse.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $reserved
	 */
	public function schema( array $own, string $object_type, array $reserved = array() ): array {
		$properties = isset( $own['properties'] ) && is_array( $own['properties'] ) ? $own['properties'] : array();

		foreach ( $this->usable( $object_type, array_merge( $reserved, array_keys( $properties ) ), null ) as $name => $field ) {
			if ( null !== $field['schema'] ) {
				$properties[ $name ] = $field['schema'];
			}
		}

		$own['properties'] = $properties;

		return $own;
	}

	/**
	 * Registered fields of an object type that pass the name guard.
	 *
	 * @param string               $object_type Object type.
	 * @param array<int, string>   $reserved    Keys fields must not reuse.
	 * @param WP_REST_Request|null $request     Request to report ignored fields for; null reports nothing.
	 * @return array<string, array{get_callback: callable|null, update_callback: callable|null, schema: array<string, mixed>|null}>
	 */
	private function usable( string $object_type, array $reserved, ?WP_REST_Request $request ): array {
		global $wp_rest_additional_fields;

		$registered = is_array( $wp_rest_additional_fields ) && isset( $wp_rest_additional_fields[ $object_type ] ) && is_array( $wp_rest_additional_fields[ $object_type ] )
			? $wp_rest_additional_fields[ $object_type ]
			: array();
		$usable     = array();

		foreach ( $registered as $name => $options ) {
			$name = (string) $name;

			if ( 1 !== preg_match( self::NAME_PATTERN, $name ) || in_array( $name, $reserved, true ) ) {
				if ( null !== $request ) {
					$this->report( $request, $object_type, $name );
				}

				continue;
			}

			$options = is_array( $options ) ? $options : array();
			$get     = $options['get_callback'] ?? null;
			$update  = $options['update_callback'] ?? null;
			$schema  = $options['schema'] ?? null;

			$usable[ $name ] = array(
				'get_callback'    => is_callable( $get ) ? $get : null,
				'update_callback' => is_callable( $update ) ? $update : null,
				'schema'          => is_array( $schema ) ? $schema : null,
			);
		}//end foreach

		return $usable;
	}

	/**
	 * Reports an ignored field once per request.
	 *
	 * @param WP_REST_Request $request     Request.
	 * @param string          $object_type Object type.
	 * @param string          $name        Field name.
	 */
	private function report( WP_REST_Request $request, string $object_type, string $name ): void {
		$seen = $this->reported[ $request ] ?? array();
		$key  = $object_type . ':' . $name;

		if ( isset( $seen[ $key ] ) ) {
			return;
		}

		$seen[ $key ]               = true;
		$this->reported[ $request ] = $seen;

		_doing_it_wrong(
			'register_rest_field',
			sprintf(
				/* translators: 1: field name, 2: REST object type. */
				esc_html__( 'The REST field "%1$s" on "%2$s" was ignored: its name must start with a lowercase add-on prefix followed by an underscore (for example "cm_cost") and must not reuse a key of the object.', 'kishkin-stocker' ),
				esc_html( $name ),
				esc_html( $object_type )
			),
			'1.0.0'
		);
	}

	/**
	 * Fields the request asks for through `_fields`, or null when it does not narrow the response.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return list<string>|null
	 */
	private function requested_fields( WP_REST_Request $request ): ?array {
		$raw = $request['_fields'];

		if ( ! is_string( $raw ) && ! is_array( $raw ) ) {
			return null;
		}

		$fields = array_values( array_map( 'trim', array_map( 'strval', wp_parse_list( $raw ) ) ) );

		return array() === $fields ? null : $fields;
	}
}
