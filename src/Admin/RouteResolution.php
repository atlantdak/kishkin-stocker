<?php
/**
 * Stocker - Resolved admin route.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Result of resolving admin request arguments to a route.
 *
 * @since 1.0.0
 */
final class RouteResolution {

	public const STATUS_OK = 'ok';

	public const STATUS_UNKNOWN_MODULE = 'unknown_module';

	public const STATUS_DENIED = 'denied';

	/**
	 * Constructor.
	 *
	 * @param string          $status    One of the STATUS_* constants.
	 * @param AdminRoute|null $route     Route; null for an unknown module.
	 * @param string          $module    Requested (sanitized) module key.
	 * @param string          $view      Resolved view key; empty for an unknown module.
	 * @param int|string|null $id        Positive ID, `new`, or null.
	 * @param string          $tab       Sanitized tab key; empty when absent.
	 * @param bool            $canonical Whether the requested URL is already canonical.
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?AdminRoute $route,
		public readonly string $module,
		public readonly string $view,
		public readonly int|string|null $id,
		public readonly string $tab,
		public readonly bool $canonical
	) {
	}

	/**
	 * Whether the route resolved and is accessible.
	 *
	 * @since 1.0.0
	 */
	public function is_ok(): bool {
		return self::STATUS_OK === $this->status;
	}

	/**
	 * Whether the user lacks the route capability.
	 *
	 * @since 1.0.0
	 */
	public function is_denied(): bool {
		return self::STATUS_DENIED === $this->status;
	}

	/**
	 * Screen title for the document title and headings rendered by PHP.
	 *
	 * @since 1.0.0
	 */
	public function title(): string {
		if ( self::STATUS_DENIED === $this->status ) {
			return __( 'No access', 'kishkin-stocker' );
		}

		if ( null === $this->route ) {
			return __( 'Page not found', 'kishkin-stocker' );
		}

		return $this->route->views[ $this->view ]['label'] ?? $this->route->label;
	}

	/**
	 * Boot payload representation.
	 *
	 * @since 1.0.0
	 *
	 * @return array{status: string, module: string, view: string, id: int|string|null, tab: string, canonical: bool, title: string}
	 */
	public function to_payload(): array {
		return array(
			'status'    => $this->status,
			'module'    => $this->module,
			'view'      => $this->view,
			'id'        => $this->id,
			'tab'       => $this->tab,
			'canonical' => $this->canonical,
			'title'     => $this->title(),
		);
	}
}
