<?php
/**
 * Stocker - Add-on script dependency safety check.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which scripts add-ons enqueued during an enqueue action may become dependencies of a Stocker renderer
 * script (the admin app, the product panel).
 *
 * Internal: shared by `AdminAssets` and `ProductEditor`, not part of the extension contract.
 *
 * @since 1.0.0
 */
final class AddonScripts {

	/**
	 * Problem type: a script in the chain depends, directly or transitively, on the renderer.
	 */
	private const PROBLEM_RENDERER = 'renderer';

	/**
	 * Problem type: a script in the chain is not registered.
	 */
	private const PROBLEM_UNREGISTERED = 'unregistered';

	/**
	 * Handles enqueued during $action that are safe as dependencies of $renderer_handle: every dependency, transitively,
	 * is registered and none of them (the handle itself included) depends, directly or transitively, on the renderer.
	 *
	 * Checking the full chain — not just each handle's own `deps` — matters because
	 * `WP_Dependencies::all_deps()` aborts an entire branch the moment any handle in it is missing a dependency
	 * (`wp-includes/class-wp-dependencies.php`): a broken add-on left in the renderer's dependency list would drop
	 * the renderer itself from every Stocker screen, not just fail to load its own bundle. Anything unsafe is
	 * reported and dequeued here instead, so one broken add-on cannot take the whole shell down.
	 *
	 * @since 1.0.0
	 *
	 * @param array<mixed> $handles         Handles enqueued during the action.
	 * @param string       $renderer_handle Script handle of the renderer the handles would become dependencies of.
	 * @param string       $action          Name of the action the handles were enqueued on, reported as the source of the
	 *                                      notice.
	 * @param string       $since           Plugin version that introduced the action, reported with the notice.
	 *
	 * @phpstan-return list<non-empty-string>
	 */
	public function safe_handles( array $handles, string $renderer_handle, string $action, string $since = '1.0.0' ): array {
		$safe = array();

		foreach ( $handles as $handle ) {
			if ( ! is_string( $handle ) || '' === $handle ) {
				continue;
			}

			$problem = $this->dependency_problem( $handle, $renderer_handle, array() );

			if ( null !== $problem ) {
				if ( self::PROBLEM_UNREGISTERED === $problem['type'] ) {
					$message = sprintf(
						/* translators: 1: add-on script handle, 2: unregistered script handle it depends on, 3: renderer script handle. */
						__( 'Add-on script "%1$s" depends on unregistered script "%2$s". It was dequeued and excluded from "%3$s" dependencies.', 'kishkin-stocker' ),
						$handle,
						$problem['handle'],
						$renderer_handle
					);
				} else {
					$message = sprintf(
						/* translators: 1: add-on script handle, 2: renderer script handle. */
						__( 'Add-on script "%1$s" depends directly or indirectly on the Stocker renderer "%2$s". It was dequeued and excluded from "%2$s" dependencies.', 'kishkin-stocker' ),
						$handle,
						$renderer_handle
					);
				}

				_doing_it_wrong( esc_html( $action ), esc_html( $message ), esc_html( $since ) );
				wp_dequeue_script( $handle );
				continue;
			}//end if

			$safe[] = $handle;
		}//end foreach

		return $safe;
	}

	/**
	 * First problem found by walking $handle and its dependencies, transitively: a handle that is not registered,
	 * or one that is, or depends on, the renderer. Returns null when the whole chain is safe, otherwise the problem type
	 * and the handle it was found on.
	 *
	 * @param string              $handle          Handle to check, then walk the dependencies of.
	 * @param string              $renderer_handle Script handle of the renderer.
	 * @param array<string, true> $seen            Handles already visited on this chain, to stop at a dependency cycle.
	 *
	 * @phpstan-return array{type: self::PROBLEM_*, handle: string}|null
	 */
	private function dependency_problem( string $handle, string $renderer_handle, array $seen ): ?array {
		if ( isset( $seen[ $handle ] ) ) {
			// Cycle already accounted for by whichever call first visited $handle.
			return null;
		}

		$seen[ $handle ] = true;

		if ( $renderer_handle === $handle ) {
			return array(
				'type'   => self::PROBLEM_RENDERER,
				'handle' => $handle,
			);
		}

		$registered = wp_scripts()->registered[ $handle ] ?? null;

		if ( null === $registered ) {
			return array(
				'type'   => self::PROBLEM_UNREGISTERED,
				'handle' => $handle,
			);
		}

		foreach ( $registered->deps as $dependency ) {
			$problem = $this->dependency_problem( $dependency, $renderer_handle, $seen );

			if ( null !== $problem ) {
				return $problem;
			}
		}

		return null;
	}
}
