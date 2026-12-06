<?php
/**
 * Stocker - Admin route value object.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One Stocker admin module: its views, capability and submenu position.
 *
 * The constructor never throws; the registry skips routes whose `errors()` is not empty.
 *
 * @api
 *
 * @since 1.0.0
 */
final class AdminRoute {

	public const KEY_PATTERN = '/^[a-z0-9_-]{1,40}$/';

	/**
	 * Views keyed by view key.
	 *
	 * @var array<string, array{label: string, menu: bool, nav_anchor: string|null}>
	 */
	public readonly array $views;

	/**
	 * Validation error codes.
	 *
	 * @var list<string>
	 */
	private array $errors;

	/**
	 * Constructor.
	 *
	 * @param string       $module       Unique module key (`[a-z0-9_-]`, ≤ 40).
	 * @param string       $label        Translated module label.
	 * @param string       $capability   Capability required for every view.
	 * @param array<mixed> $views        View key => `array{ label: string, menu?: bool, nav_anchor?: string|null }`.
	 * @param string       $default_view One of the view keys.
	 * @param int|float    $position     Submenu order among modules.
	 */
	public function __construct(
		public readonly string $module,
		public readonly string $label,
		public readonly string $capability,
		array $views,
		public readonly string $default_view,
		public readonly int|float $position = 50
	) {
		$errors     = array();
		$normalized = array();

		if ( 1 !== preg_match( self::KEY_PATTERN, $module ) ) {
			$errors[] = 'module';
		}

		if ( '' === trim( $label ) ) {
			$errors[] = 'label';
		}

		if ( '' === trim( $capability ) ) {
			$errors[] = 'capability';
		}

		foreach ( $views as $key => $view ) {
			$menu       = is_array( $view ) ? ( $view['menu'] ?? false ) : null;
			$anchor     = is_array( $view ) ? ( $view['nav_anchor'] ?? null ) : null;
			$view_label = is_array( $view ) && isset( $view['label'] ) && is_string( $view['label'] ) ? trim( $view['label'] ) : '';

			if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) || '' === $view_label || ! is_bool( $menu ) || ( null !== $anchor && ! is_string( $anchor ) ) ) {
				$errors[] = 'views';
				continue;
			}

			$normalized[ $key ] = array(
				'label'      => $view_label,
				'menu'       => $menu,
				'nav_anchor' => $anchor,
			);
		}

		if ( array() === $normalized ) {
			$errors[] = 'views';
		}

		foreach ( $normalized as $view ) {
			if ( null !== $view['nav_anchor'] && ! isset( $normalized[ $view['nav_anchor'] ] ) ) {
				$errors[] = 'nav_anchor';
			}
		}

		if ( ! isset( $normalized[ $default_view ] ) ) {
			$errors[] = 'default_view';
		}

		$this->views  = $normalized;
		$this->errors = array_values( array_unique( $errors ) );
	}

	/**
	 * Validation error codes; empty when valid.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Whether the route can be registered.
	 *
	 * @since 1.0.0
	 */
	public function is_valid(): bool {
		return array() === $this->errors;
	}

	/**
	 * Whether the view exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $view View key.
	 */
	public function has_view( string $view ): bool {
		return isset( $this->views[ $view ] );
	}

	/**
	 * View whose navigation entry is highlighted for a view.
	 *
	 * @since 1.0.0
	 *
	 * @param string $view View key.
	 */
	public function nav_anchor( string $view ): string {
		if ( ! isset( $this->views[ $view ] ) ) {
			return $this->default_view;
		}

		return $this->views[ $view ]['nav_anchor'] ?? $view;
	}

	/**
	 * Views flagged for the WordPress submenu.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string>
	 */
	public function menu_views(): array {
		$keys = array();

		foreach ( $this->views as $key => $view ) {
			if ( $view['menu'] ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * Boot payload representation.
	 *
	 * @since 1.0.0
	 *
	 * @return array{module: string, label: string, defaultView: string, position: int|float, views: array<string, array{label: string, menu: bool, navAnchor: string|null}>}
	 */
	public function to_payload(): array {
		$views = array();

		foreach ( $this->views as $key => $view ) {
			$views[ $key ] = array(
				'label'     => $view['label'],
				'menu'      => $view['menu'],
				'navAnchor' => $view['nav_anchor'],
			);
		}

		return array(
			'module'      => $this->module,
			'label'       => $this->label,
			'defaultView' => $this->default_view,
			'position'    => $this->position,
			'views'       => $views,
		);
	}
}
