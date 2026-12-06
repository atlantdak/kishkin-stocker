<?php
/**
 * Stocker - Service container.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker;

use LogicException;

defined( 'ABSPATH' ) || exit;

/**
 * Lazy service container with shared instances and constructor injection through factories.
 *
 * Service IDs are class or interface names.
 *
 * @since 1.0.0
 */
final class Container {

	/**
	 * Service factories keyed by service ID.
	 *
	 * @var array<string, callable(Container): object>
	 */
	private array $factories = array();

	/**
	 * Created instances keyed by service ID.
	 *
	 * @var array<string, object>
	 */
	private array $instances = array();

	/**
	 * Registers a factory for a service.
	 *
	 * @since 1.0.0
	 *
	 * @param string                     $id      Service ID: a class or interface name.
	 * @param callable(Container):object $factory Factory receiving this container.
	 *
	 * @phpstan-param class-string $id
	 *
	 * @throws LogicException When the ID is not a class or interface name.
	 */
	public function set( string $id, callable $factory ): void {
		if ( ! class_exists( $id ) && ! interface_exists( $id ) ) {
			throw new LogicException( 'Service ID must be a class or interface name: ' . esc_html( $id ) );
		}

		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Whether a service is registered.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Service ID: a class or interface name.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Returns the shared instance of a service.
	 *
	 * @since 1.0.0
	 *
	 * @template T of object
	 * @param string $id Service ID: a class or interface name.
	 * @return object
	 *
	 * @phpstan-param class-string<T> $id
	 * @phpstan-return T
	 *
	 * @throws LogicException When the ID is not a class or interface name, the service is not registered, or the factory returned the wrong type.
	 */
	public function get( string $id ): object {
		if ( ! class_exists( $id ) && ! interface_exists( $id ) ) {
			throw new LogicException( 'Service ID must be a class or interface name: ' . esc_html( $id ) );
		}

		if ( isset( $this->instances[ $id ] ) ) {
			$instance = $this->instances[ $id ];

			if ( ! $instance instanceof $id ) {
				throw new LogicException( 'Service factory returned a wrong type: ' . esc_html( $id ) );
			}

			return $instance;
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new LogicException( 'Service is not registered: ' . esc_html( $id ) );
		}

		$instance = ( $this->factories[ $id ] )( $this );

		if ( ! $instance instanceof $id ) {
			throw new LogicException( 'Service factory returned a wrong type: ' . esc_html( $id ) );
		}

		$this->instances[ $id ] = $instance;

		return $instance;
	}
}
