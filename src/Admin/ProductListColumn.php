<?php
/**
 * Stocker - Products list: "Can make" column, counting filter and the Apply recipe bulk action.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;
use Stocker\Integration\Logger;
use Stocker\Recipes\CompositionQuery;
use Stocker\Recipes\CountingFilterTooLarge;
use Stocker\Stock\CanMakeService;
use Throwable;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Can make" column and a "Counting" filter to WooCommerce's Products list, and offers the "Apply recipe
 * from…" bulk action (its dialog is `client/product-list/`).
 *
 * The column reads every listed product in one batched read on the list query (`the_posts`), so the page costs the
 * same number of queries against the plugin's tables for 1 or 100 rows. A variable product shows the range over its
 * counting variations (R16); a product that does not count shows a dash.
 *
 * @phpstan-import-type Row from CanMakeService
 *
 * @since 1.1.0
 */
final class ProductListColumn implements Registrable {

	public const COLUMN = 'stocker_can_make';

	public const FILTER = 'stocker_counting';

	public const FILTER_COUNTING = 'items';

	public const FILTER_CANT_MAKE = 'cant_make';

	public const FILTER_NOT_COUNTED = 'not_counted';

	/**
	 * The Stocker mark (the admin menu icon) inline, for the column header.
	 */
	private const MARK = '<svg class="stocker-mark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="M4.5 2.5h11v7h-11zm3 7a2.5 2.5 0 015 0zm2.2-.1 1.9-2.6.6.4-1.5 2.2zM2 11h16v7H2zm6 2.5v1.5h4v-1.5z"/></svg>';

	public const BULK_ACTION = 'stocker_apply_recipe';

	public const SCRIPT_HANDLE = 'stocker-product-list';

	/**
	 * "Can make" rows by product ID, read for the listed products.
	 *
	 * @var array<int, array<string, mixed>>
	 *
	 * @phpstan-var array<int, Row>
	 */
	private array $rows = array();

	/**
	 * Constructor.
	 *
	 * @param CanMakeService   $can_make "Can make" read model.
	 * @param CompositionQuery $query    Resolves the products that count their stock.
	 * @param BuildAssets      $build    Build assets.
	 */
	public function __construct(
		private readonly CanMakeService $can_make,
		private readonly CompositionQuery $query,
		private readonly BuildAssets $build
	) {
	}

	/**
	 * Hooks the list.
	 *
	 * @since 1.1.0
	 */
	public function register(): void {
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prefetch' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'render_filter' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'apply_filter' ) );
		add_filter( 'bulk_actions-edit-product', array( $this, 'add_bulk_action' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the "Can make" column after the stock column.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public function add_column( mixed $columns ): mixed {
		if ( ! is_array( $columns ) || ! $this->allowed() ) {
			return $columns;
		}

		// Column headers are printed as markup by WP_List_Table; the mark says the column is Stocker's (design v2 D3).
		$label  = self::MARK . '<span>' . esc_html__( 'Can make', 'kishkin-stocker' ) . '</span>';
		$result = array();
		$added  = false;

		foreach ( $columns as $key => $value ) {
			$result[ $key ] = $value;

			if ( 'is_in_stock' === $key ) {
				$result[ self::COLUMN ] = $label;
				$added                  = true;
			}
		}

		if ( ! $added ) {
			$result[ self::COLUMN ] = $label;
		}

		return $result;
	}

	/**
	 * Reads "Can make" once for the products the list shows.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $posts Listed posts.
	 * @param mixed $query The query that found them.
	 * @return mixed
	 */
	public function prefetch( mixed $posts, mixed $query ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || ! $this->is_list_query( $query ) || ! $this->allowed() ) {
			return $posts;
		}

		$ids = array();

		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$ids[] = $post->ID;
			}
		}

		try {
			foreach ( array_chunk( $ids, CanMakeService::MAX_IDS ) as $chunk ) {
				$this->rows += $this->can_make->for_products( $chunk );
			}
		} catch ( Throwable $e ) {
			Logger::error( 'Could not read "Can make" for the Products list', $e );
		}

		return $posts;
	}

	/**
	 * Prints one cell: the number coloured like WooCommerce's stock status, "Limited by <material>" under it, a range
	 * for a variable product, a dash when it does not count.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $column  Column key.
	 * @param mixed $post_id Product ID.
	 */
	public function render_column( mixed $column, mixed $post_id ): void {
		if ( self::COLUMN !== $column || ! is_int( $post_id ) || ! $this->allowed() ) {
			return;
		}

		$product   = wc_get_product( $post_id );
		$threshold = $product instanceof \WC_Product ? (int) wc_get_low_stock_amount( $product ) : 0;

		echo $this->cell( $this->rows[ $post_id ] ?? null, $threshold ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- cell() escapes every part it prints.
	}

	/**
	 * The markup of one cell.
	 *
	 * @param array|null $row       "Can make" row, null when it was not read.
	 * @param int        $threshold Low stock threshold: at or under it the number is amber.
	 *
	 * @phpstan-param Row|null $row
	 */
	public function cell( ?array $row, int $threshold = 0 ): string {
		if ( null === $row || null === $row['can_make'] ) {
			return '<span class="na">&ndash;</span>';
		}

		$low    = isset( $row['range'] ) ? $row['range']['min'] : $row['can_make'];
		$number = isset( $row['range'] ) && $row['range']['max'] !== $row['range']['min'] && 0 < $row['range']['max']
			? sprintf(
				/* translators: 1: fewest units a variation can make, 2: most. */
				__( '%1$d–%2$d', 'kishkin-stocker' ),
				$row['range']['min'],
				$row['range']['max']
			)
			: (string) $row['can_make'];

		// A variable product (owner rule): red only when no variation can be made, amber when some cannot, neutral
		// otherwise, because one range is never "low" as a whole.
		if ( isset( $row['range'] ) ) {
			if ( 0 >= $row['range']['max'] ) {
				$tone = 'is-out';
			} elseif ( 0 >= $row['range']['min'] ) {
				$tone = 'is-low';
			} else {
				$tone = 'is-neutral';
			}
		} elseif ( 0 >= $low ) {
			$tone = 'is-out';
		} elseif ( $low <= $threshold ) {
			$tone = 'is-low';
		} else {
			$tone = 'is-ok';
		}

		$html  = sprintf( '<strong class="stocker-can-make %1$s">%2$s</strong>', esc_attr( $tone ), esc_html( $number ) );
		$limit = $row['limited_by'];
		$name  = $limit['name'] ?? null;

		if ( null === $limit || null === $name || '' === $name ) {
			return $html;
		}

		$link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=stocker&module=stock&view=item&id=' . $limit['item_id'] ) ),
			esc_html( $name )
		);

		return $html . sprintf(
			'<span class="stocker-can-make__limit">%s</span>',
			/* translators: %s: the material that limits how many can be made, as a link. */
			sprintf( esc_html__( 'Limited by %s', 'kishkin-stocker' ), $link )
		);
	}

	/**
	 * Prints the "Counting" filter next to the other list filters.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $post_type Post type of the list.
	 * @param mixed $which     Position of the filter bar.
	 */
	public function render_filter( mixed $post_type, mixed $which = 'top' ): void {
		if ( 'product' !== $post_type || 'top' !== $which || ! $this->allowed() ) {
			return;
		}

		$current = $this->requested_filter();

		printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select name="%1$s" id="%1$s">', esc_attr( self::FILTER ), esc_html__( 'Filter by Stocker counting', 'kishkin-stocker' ) );

		foreach (
			array(
				''                       => __( 'Stocker: all products', 'kishkin-stocker' ),
				self::FILTER_COUNTING    => __( 'Counted by Stocker', 'kishkin-stocker' ),
				self::FILTER_NOT_COUNTED => __( 'Not counted', 'kishkin-stocker' ),
				self::FILTER_CANT_MAKE   => __( 'Can’t make any now', 'kishkin-stocker' ),
			) as $value => $label
		) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns escaped markup.
		}

		echo '</select>';
	}

	/**
	 * Restricts the list to the products that count their stock, or can't make any now.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $query The list query.
	 */
	public function apply_filter( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! $this->is_list_query( $query ) || ! $this->allowed() ) {
			return;
		}

		$filter = $this->requested_filter();

		if ( '' === $filter ) {
			return;
		}

		try {
			$ids = $this->query->counting_parent_ids();

			if ( self::FILTER_CANT_MAKE === $filter ) {
				$ids = $this->cant_make( $ids );
			}
		} catch ( CountingFilterTooLarge $e ) {
			add_action(
				'admin_notices',
				static function (): void {
					printf(
						'<div class="notice notice-warning"><p>%s</p></div>',
						esc_html__( 'Too many products count their stock to filter them here. Narrow the list by category or search first.', 'kishkin-stocker' )
					);
				}
			);
			return;
		} catch ( Throwable $e ) {
			Logger::error( 'Could not filter the Products list by counting', $e );
			return;
		}//end try

		if ( self::FILTER_NOT_COUNTED === $filter ) {
			if ( array() !== $ids ) {
				$query->set( 'post__not_in', $ids );
			}
			return;
		}

		// An empty `post__in` would mean "no restriction".
		$query->set( 'post__in', array() === $ids ? array( 0 ) : $ids );
	}

	/**
	 * Adds the "Apply recipe from…" bulk action; the dialog opens in the browser (`client/product-list/`).
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $actions Bulk actions.
	 * @return mixed
	 */
	public function add_bulk_action( mixed $actions ): mixed {
		if ( ! is_array( $actions ) || ! $this->allowed() ) {
			return $actions;
		}

		$actions[ self::BULK_ACTION ] = __( 'Apply recipe from…', 'kishkin-stocker' );

		return $actions;
	}

	/**
	 * Loads the dialog script on the Products list.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $hook_suffix Admin page hook suffix.
	 */
	public function enqueue( mixed $hook_suffix ): void {
		$screen = get_current_screen();

		if ( 'edit.php' !== $hook_suffix || null === $screen || 'edit-product' !== $screen->id || ! $this->allowed() ) {
			return;
		}

		$asset = $this->build->asset( 'product-list' );

		wp_enqueue_script( self::SCRIPT_HANDLE, $this->build->url( 'product-list.js' ), $asset['dependencies'], $asset['version'], true );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.stockerProductList = ' . $this->build->inline_json( array( 'action' => self::BULK_ACTION ) ) . ';',
			'before'
		);
		wp_enqueue_style( self::SCRIPT_HANDLE, $this->build->url( 'product-list.css' ), array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'kishkin-stocker' );
	}

	/**
	 * The products among the given ones that can't make a single unit now.
	 *
	 * @param array $ids Product IDs that count their stock.
	 * @return array
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return list<int>
	 */
	private function cant_make( array $ids ): array {
		$found = array();

		foreach ( array_chunk( $ids, CanMakeService::MAX_IDS ) as $chunk ) {
			foreach ( $this->can_make->for_products( $chunk ) as $id => $row ) {
				if ( 0 === $row['can_make'] ) {
					$found[] = $id;
				}
			}
		}

		return $found;
	}

	/**
	 * The filter asked for in the URL, `''` when none or unknown.
	 */
	private function requested_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like WordPress's own list filters; the value is checked against a fixed list.
		$value = isset( $_GET[ self::FILTER ] ) && is_string( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';

		return in_array( $value, array( self::FILTER_COUNTING, self::FILTER_NOT_COUNTED, self::FILTER_CANT_MAKE ), true ) ? $value : '';
	}

	/**
	 * Whether the query is the Products list screen's main query.
	 *
	 * @param WP_Query $query Query.
	 */
	private function is_list_query( WP_Query $query ): bool {
		global $pagenow;

		return is_admin() && 'edit.php' === $pagenow && $query->is_main_query() && 'product' === $query->get( 'post_type' );
	}

	/**
	 * Whether the current user may see the Stocker additions.
	 */
	private function allowed(): bool {
		return current_user_can( 'manage_woocommerce' );
	}
}
