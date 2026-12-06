<?php
/**
 * Stocker - Product editor panel.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use InvalidArgumentException;
use Stocker\Contracts\Registrable;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItem;
use Stocker\Domain\Unit;
use Stocker\Domain\ValidationException;
use Stocker\Integration\Logger;
use Stocker\Requirements\RequirementResolver;
use Stocker\Requirements\RequirementService;
use Stocker\Settings\BackorderPolicy;
use Stocker\Stock\CanMakeService;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\ProductStockService;
use Stocker\Stock\ReadyUnits;
use Throwable;
use WC_Admin_Meta_Boxes;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Adds requirement editing to the classic WooCommerce product editor.
 *
 * @since 1.0.0
 */
final class ProductEditor implements Registrable {

	public const TAB = 'stocker';

	public const PANEL_ID = 'stocker_product_data';

	public const FIELD = 'stocker_requirements';

	public const DIRTY_FIELD = 'stocker_requirements_dirty';

	public const NONCE_FIELD = 'stocker_product_nonce';

	public const NONCE_ACTION = 'stocker_save_requirements';

	public const VARIATION_FIELD = 'stocker_variation_requirements';

	public const VARIATION_MODE_FIELD = 'stocker_variation_mode';

	public const VARIATION_DIRTY_FIELD = 'stocker_variation_dirty';

	public const VARIATION_NONCE_FIELD = 'stocker_variation_nonce';

	public const STOCK_MODE_FIELD = 'stocker_stock_mode';

	public const READY_FROM_STOCK_FIELD = 'stocker_ready_from_stock';

	/**
	 * One stock mode for every variation of a variable product (R12); read from the parent's form.
	 */
	public const PRODUCT_MODE_FIELD = 'stocker_product_mode';

	public const READY_SHOWN_FIELD = 'stocker_ready_shown';

	public const VARIATION_STOCK_MODE_FIELD = 'stocker_variation_stock_mode';

	public const VARIATION_READY_FROM_STOCK_FIELD = 'stocker_variation_ready_from_stock';

	public const VARIATION_READY_SHOWN_FIELD = 'stocker_variation_ready_shown';

	public const SCRIPT_HANDLE = 'stocker-product-panel';

	public const ENQUEUE_ACTION = 'stocker_product_panel_enqueue_scripts';

	private const MODES = array( RequirementResolver::MODE_INHERIT, RequirementResolver::MODE_EXTEND, RequirementResolver::MODE_OVERRIDE );

	/**
	 * Stock mode saves staged before WooCommerce's save and finished after it, keyed by product or variation ID.
	 *
	 * @var array<int, array{was_counting: bool, ready_from_stock: bool, shown: int|null}>
	 */
	private array $pending = array();

	/**
	 * Products and variations whose save opened a materialization batch.
	 *
	 * @var array<int, true>
	 */
	private array $deferred = array();

	/**
	 * Whether each variation of a variable product counted before its save, keyed by product ID; the lines saved
	 * with the product can make variations count, so the product mode is applied against this.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private array $variations_counting = array();

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository  $requirements    Requirement storage.
	 * @param RequirementService     $service         Requirement saving.
	 * @param RequirementResolver    $resolver        Resolver.
	 * @param StockItemRepository    $items           Items.
	 * @param BuildAssets            $build           Build assets.
	 * @param ProductStockService    $stock_modes     Stock mode transitions.
	 * @param MaterializationService $materialization Deferred materialization batches.
	 * @param ReadyUnits             $ready           Ready units lookups.
	 * @param BackorderPolicy        $backorders      Backorder policy.
	 * @param AddonScripts           $addons          Add-on script dependency safety check.
	 * @param CanMakeService         $can_make        "Can make" read model for the Variations summary.
	 */
	public function __construct(
		private readonly RequirementRepository $requirements,
		private readonly RequirementService $service,
		private readonly RequirementResolver $resolver,
		private readonly StockItemRepository $items,
		private readonly BuildAssets $build,
		private readonly ProductStockService $stock_modes,
		private readonly MaterializationService $materialization,
		private readonly ReadyUnits $ready,
		private readonly BackorderPolicy $backorders,
		private readonly AddonScripts $addons,
		private readonly CanMakeService $can_make
	) {
	}

	/**
	 * Hooks the tab, panels, saving and assets.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'before_product_save' ), 20, 1 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'before_variation_save' ), 20, 2 );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product' ), 30 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the "Components" product data tab.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $tabs Tabs.
	 * @return mixed
	 */
	public function add_tab( mixed $tabs ): mixed {
		if ( ! is_array( $tabs ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return $tabs;
		}

		$tabs[ self::TAB ] = array(
			'label'    => __( 'Stocker recipe', 'kishkin-stocker' ),
			'target'   => self::PANEL_ID,
			'class'    => array( 'show_if_simple', 'show_if_variable', 'stocker_recipe_tab' ),
			'priority' => 65,
		);

		return $tabs;
	}

	/**
	 * Prints the product-level panel (simple product or shared lines of a variable parent).
	 *
	 * Never lets a failure reading the panel's data escape into the product edit screen: a broken
	 * read is logged and the panel falls back to a "couldn't load" message with a well-formed,
	 * non-dirty hidden payload so the rest of the product form still posts correctly.
	 *
	 * @since 1.0.0
	 */
	public function render_panel(): void {
		global $post;

		if ( ! $post instanceof WP_Post || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		try {
			$config = $this->config( $post->ID, null );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not build the stock items panel for product %d', $post->ID ), $e, array( 'product_id' => $post->ID ) );
			$this->render_panel_fallback( $post->ID );
			return;
		}

		printf(
			'<div id="%1$s" class="panel woocommerce_options_panel hidden"><div class="options_group"><div class="stocker-product-panel" data-stocker-panel="product" data-config="%2$s"><p>%3$s</p></div></div><input type="hidden" id="%4$s" name="%4$s" value="%5$s"><input type="hidden" id="%6$s" name="%6$s" value="0">%7$s%8$s</div>',
			esc_attr( self::PANEL_ID ),
			esc_attr( $this->build->inline_json( $config ) ),
			esc_html__( 'Loading the recipe…', 'kishkin-stocker' ),
			esc_attr( self::FIELD ),
			esc_attr( (string) wp_json_encode( $config['lines'] ) ),
			esc_attr( self::DIRTY_FIELD ),
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() returns escaped markup.
			$this->stock_mode_inputs( null ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in stock_mode_inputs().
		);
	}

	/**
	 * Prints the block inside one variation panel.
	 *
	 * Loads item data for the variation's own lines union the parent's lines, so the preview can show
	 * items shared with the parent product; the hidden lines input still carries only the variation's
	 * own lines. Never lets a failure reading the panel's data escape into the product edit screen.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $loop           Variation index in the form.
	 * @param mixed $variation_data Unused variation data.
	 * @param mixed $variation      Variation post.
	 */
	public function render_variation( mixed $loop, mixed $variation_data, mixed $variation ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( ! $variation instanceof WP_Post || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$index   = absint( $loop );
		$product = wc_get_product( $variation->ID );
		$mode    = $product instanceof WC_Product ? $this->resolver->variation_mode( $product ) : RequirementResolver::MODE_INHERIT;

		try {
			$config = array_merge(
				$this->config( $variation->ID, $mode, $variation->post_parent ),
				array(
					'loop'     => $index,
					'parentId' => $variation->post_parent,
				)
			);
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not build the stock items panel for variation %d', $variation->ID ), $e, array( 'product_id' => $variation->ID ) );
			$this->render_variation_fallback( $index, $variation->ID, $mode );
			return;
		}

		printf(
			'<div class="stocker-product-panel stocker-variation" data-stocker-panel="variation" data-config="%1$s"></div><input type="hidden" class="stocker-variation-lines" name="%2$s[%3$d]" value="%4$s"><input type="hidden" class="stocker-variation-mode" name="%5$s[%3$d]" value="%6$s"><input type="hidden" class="stocker-variation-dirty" name="%7$s[%3$d]" value="0"><input type="hidden" name="%8$s[%3$d]" value="%9$s">%10$s',
			esc_attr( $this->build->inline_json( $config ) ),
			esc_attr( self::VARIATION_FIELD ),
			(int) $index,
			esc_attr( (string) wp_json_encode( $config['lines'] ) ),
			esc_attr( self::VARIATION_MODE_FIELD ),
			esc_attr( $mode ),
			esc_attr( self::VARIATION_DIRTY_FIELD ),
			esc_attr( self::VARIATION_NONCE_FIELD ),
			esc_attr( wp_create_nonce( self::NONCE_ACTION . '_' . $variation->ID ) ),
			$this->stock_mode_inputs( $index ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in stock_mode_inputs().
		);
	}

	/**
	 * Saves product-level lines after WooCommerce saved the product (rules: save contract in the plan).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_id Product ID.
	 */
	public function save_product( mixed $post_id ): void {
		$product_id = absint( $post_id );

		try {
			if ( ! wp_verify_nonce( $this->posted_scalar( self::NONCE_FIELD ), self::NONCE_ACTION ) ) {
				return;
			}

			$product = wc_get_product( $product_id );

			if ( ! $product instanceof WC_Product || $product instanceof WC_Product_Variation ) {
				return;
			}

			if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_post', $product_id ) ) {
				return;
			}

			if ( '1' !== $this->posted_scalar( self::DIRTY_FIELD ) ) {
				return;
			}

			$lines = $this->parse_lines( $this->posted_raw( self::FIELD ) );

			if ( null === $lines ) {
				$this->error( __( 'Materials weren’t saved: an amount is missing or isn’t a number above 0.', 'kishkin-stocker' ) );
				return;
			}

			if ( $this->persist( $product_id, $lines ) ) {
				$this->finish_stock_mode( $product_id );
				$this->apply_product_mode( $product );
			}
		} finally {
			$this->release( $product_id );
		}//end try
	}

	/**
	 * Saves variation lines and the composition mode after WooCommerce saved the variation; only its stock mode
	 * was staged before that save (`before_variation_save()`).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $variation_id Variation ID.
	 * @param mixed $loop         Variation index in the form.
	 */
	public function save_variation( mixed $variation_id, mixed $loop ): void {
		$id    = absint( $variation_id );
		$index = absint( $loop );

		try {
			if ( ! wp_verify_nonce( $this->posted_scalar( self::VARIATION_NONCE_FIELD, $index ), self::NONCE_ACTION . '_' . $id ) ) {
				return;
			}

			$variation = wc_get_product( $id );

			if ( ! $variation instanceof WC_Product_Variation || absint( $this->posted_scalar( 'variable_post_id', $index ) ) !== $id || $this->posted_parent_id() !== $variation->get_parent_id() ) {
				return;
			}

			if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'edit_post', $variation->get_parent_id() ) ) {
				return;
			}

			if ( '1' !== $this->posted_scalar( self::VARIATION_DIRTY_FIELD, $index ) ) {
				return;
			}

			$mode = sanitize_key( $this->posted_scalar( self::VARIATION_MODE_FIELD, $index ) );

			if ( ! in_array( $mode, self::MODES, true ) ) {
				$this->error( __( 'Materials for a variation weren’t saved: unknown material setting.', 'kishkin-stocker' ) );
				return;
			}

			$lines = $this->parse_lines( $this->posted_raw( self::VARIATION_FIELD, $index ) );

			if ( null === $lines ) {
				$this->error( __( 'Materials for a variation weren’t saved: an amount is missing or isn’t a number above 0.', 'kishkin-stocker' ) );
				return;
			}

			if ( ! $this->persist( $id, $lines, $this->resolver->variation_mode( $variation ) !== $mode ? $mode : null ) ) {
				return;
			}

			$this->finish_stock_mode( $id );
		} finally {
			$this->release( $id );
		}//end try
	}

	/**
	 * Sets the posted stock mode on the product before WooCommerce saves it, so the re-materialization inside
	 * that save already sees the new mode (spec 2026-09-15 §3, §7.3). Only a verified request whose lines are
	 * valid is staged; `save_product()` reports every failure. Never throws into WooCommerce.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $product Product object being saved.
	 */
	public function before_product_save( mixed $product ): void {
		if ( ! $product instanceof WC_Product || $product instanceof WC_Product_Variation ) {
			return;
		}

		$product_id = $product->get_id();
		$verified   = (bool) wp_verify_nonce( $this->posted_scalar( self::NONCE_FIELD ), self::NONCE_ACTION )
			&& current_user_can( 'manage_woocommerce' )
			&& current_user_can( 'edit_post', $product_id )
			&& '1' === $this->posted_scalar( self::DIRTY_FIELD );

		if ( ! $verified || ! $this->posted_lines_valid( $this->posted_raw( self::FIELD ) ) ) {
			return;
		}

		try {
			if ( $product instanceof WC_Product_Variable ) {
				$this->variations_counting[ $product_id ] = $this->stock_modes->counting_variations( $product );
			}

			$this->stage(
				$product,
				$this->resolver->is_managed( $product ),
				sanitize_key( $this->posted_scalar( self::STOCK_MODE_FIELD ) ),
				'1' === $this->posted_scalar( self::READY_FROM_STOCK_FIELD ),
				$this->posted_scalar( self::READY_SHOWN_FIELD )
			);
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not prepare the stock mode of product %d', $product_id ), $e, array( 'product_id' => $product_id ) );
		}
	}

	/**
	 * Stages a variation's stock mode before WooCommerce's single variation save (spec §7.3, variations ordering
	 * change) and opens the materialization batch. The composition mode is written with the lines by
	 * `save_variation()`. Never throws into WooCommerce.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $variation Variation object being saved.
	 * @param mixed $loop      Variation index in the form.
	 */
	public function before_variation_save( mixed $variation, mixed $loop ): void {
		if ( ! $variation instanceof WC_Product_Variation ) {
			return;
		}

		$id     = $variation->get_id();
		$index  = absint( $loop );
		$parent = $variation->get_parent_id();

		if ( ! wp_verify_nonce( $this->posted_scalar( self::VARIATION_NONCE_FIELD, $index ), self::NONCE_ACTION . '_' . $id ) ) {
			return;
		}

		$mode     = sanitize_key( $this->posted_scalar( self::VARIATION_MODE_FIELD, $index ) );
		$verified = absint( $this->posted_scalar( 'variable_post_id', $index ) ) === $id
			&& $this->posted_parent_id() === $parent
			&& current_user_can( 'manage_woocommerce' )
			&& current_user_can( 'edit_post', $id )
			&& current_user_can( 'edit_post', $parent )
			&& '1' === $this->posted_scalar( self::VARIATION_DIRTY_FIELD, $index );

		if ( ! $verified || ! in_array( $mode, self::MODES, true ) || ! $this->posted_lines_valid( $this->posted_raw( self::VARIATION_FIELD, $index ) ) ) {
			return;
		}

		try {
			$was_counting = $this->resolver->is_managed( $variation );

			$this->stage(
				$variation,
				$was_counting,
				sanitize_key( $this->posted_scalar( self::VARIATION_STOCK_MODE_FIELD, $index ) ),
				'1' === $this->posted_scalar( self::VARIATION_READY_FROM_STOCK_FIELD, $index ),
				$this->posted_scalar( self::VARIATION_READY_SHOWN_FIELD, $index )
			);
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not prepare the stock mode of variation %d', $id ), $e, array( 'product_id' => $id ) );
		}
	}

	/**
	 * Records the transition inputs, sets a changed stock mode on the object (WooCommerce's save persists it) and
	 * opens a materialization batch that `release()` closes after the lines are saved. A product type Stocker
	 * doesn't support (e.g. `grouped`, `external`) never receives stock-mode meta.
	 *
	 * @param WC_Product $product          Product or variation object being saved.
	 * @param bool       $was_counting     Whether it counted before this save.
	 * @param string     $mode             Posted stock mode; anything but a known mode keeps the stored one.
	 * @param bool       $ready_from_stock "Count the current stock as ready units" ticked.
	 * @param string     $shown            Ready units the notice showed, `''` when none.
	 */
	private function stage( WC_Product $product, bool $was_counting, string $mode, bool $ready_from_stock, string $shown ): void {
		$product_id                   = $product->get_id();
		$this->pending[ $product_id ] = array(
			'was_counting'     => $was_counting,
			'ready_from_stock' => $ready_from_stock,
			'shown'            => 1 === preg_match( '/^\d{1,9}$/', $shown ) ? (int) $shown : null,
		);

		if ( $this->resolver->is_supported( $product ) && in_array( $mode, RequirementResolver::STOCK_MODES, true ) && $this->resolver->stored_stock_mode( $product ) !== $mode ) {
			$product->update_meta_data( RequirementResolver::STOCK_MODE_META, $mode );
		}

		if ( ! isset( $this->deferred[ $product_id ] ) ) {
			$this->materialization->defer();
			$this->deferred[ $product_id ] = true;
		}
	}

	/**
	 * Whether posted lines parse and use existing materials. Any failure is reported later by the save hook.
	 *
	 * @param string $json Posted lines.
	 */
	private function posted_lines_valid( string $json ): bool {
		$lines = $this->parse_lines( $json );

		if ( null === $lines ) {
			return false;
		}

		try {
			$this->service->validate( $lines );
		} catch ( Throwable $e ) {
			return false;
		}

		return true;
	}

	/**
	 * Sets the posted product-level stock mode on every variation of a variable product, after its lines were
	 * saved. Anything but a known mode (including `mixed`, what the form shows when the variations differ) keeps
	 * the stored modes.
	 *
	 * @param WC_Product $product Product that was saved.
	 */
	private function apply_product_mode( WC_Product $product ): void {
		$mode = sanitize_key( $this->posted_scalar( self::PRODUCT_MODE_FIELD ) );

		if ( ! $product instanceof WC_Product_Variable || ! in_array( $mode, RequirementResolver::STOCK_MODES, true ) ) {
			return;
		}

		try {
			$this->stock_modes->set_product_mode( $product, $mode, '1' === $this->posted_scalar( self::READY_FROM_STOCK_FIELD ), $this->variations_counting[ $product->get_id() ] ?? null );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not apply the stock mode to the variations of product %d', $product->get_id() ), $e, array( 'product_id' => $product->get_id() ) );
			$this->error( __( 'Materials were saved, but the stock mode couldn’t be updated because of a database error. Try again; details are in WooCommerce → Status → Logs.', 'kishkin-stocker' ) );
		}
	}

	/**
	 * Applies the staged transition once lines are saved; warns when the ready units recorded differ from what the
	 * panel showed (WooCommerce's `_original_stock` guard kept another stock, spec §7.3).
	 *
	 * @param int $product_id Product or variation ID.
	 */
	private function finish_stock_mode( int $product_id ): void {
		$pending = $this->pending[ $product_id ] ?? array(
			'was_counting'     => true,
			'ready_from_stock' => false,
			'shown'            => null,
		);

		try {
			$recorded = $this->stock_modes->apply_transition( $product_id, $pending['was_counting'], $pending['ready_from_stock'] );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not apply the stock mode of product %d', $product_id ), $e, array( 'product_id' => $product_id ) );
			// The lines already persisted successfully by this point (persist() runs before finish_stock_mode()
			// is called) — only the stock mode transition failed, so this must not claim nothing was saved (B7).
			$this->error( __( 'Materials were saved, but the stock mode couldn’t be updated because of a database error. Try again; details are in WooCommerce → Status → Logs.', 'kishkin-stocker' ) );
			return;
		}

		if ( null !== $recorded && null !== $pending['shown'] && $recorded !== $pending['shown'] ) {
			$this->error(
				sprintf(
					/* translators: 1: ready stock quantity now recorded, 2: ready stock quantity the form showed. */
					__( 'Stock changed while you were editing. Ready stock now: %1$d. Ready stock shown in the form: %2$d.', 'kishkin-stocker' ),
					$recorded,
					$pending['shown']
				)
			);
		}
	}

	/**
	 * Forgets a staged save and closes its materialization batch, so products materialize once with the final
	 * lines, mode and ready units.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	private function release( int $product_id ): void {
		unset( $this->pending[ $product_id ], $this->variations_counting[ $product_id ] );

		if ( isset( $this->deferred[ $product_id ] ) ) {
			unset( $this->deferred[ $product_id ] );
			$this->materialization->flush();
		}
	}

	/**
	 * Enqueues the panel bundle on product edit screens.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $hook_suffix Admin page hook suffix.
	 */
	public function enqueue( mixed $hook_suffix ): void {
		$screen = get_current_screen();

		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) || null === $screen || 'product' !== $screen->id || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$asset  = $this->build->asset( 'product-panel' );
		$queued = wp_scripts()->queue;

		/**
		 * Fires on the product edit screen after the screen and capability checks, before the product panel bundle is
		 * enqueued. Enqueue the bundle that registers your `stocker.productPanel.sections` filter here; enqueued
		 * handles become dependencies of `stocker-product-panel`, so the filter exists before the first panel
		 * mounts. Make your bundle depend on `wp-hooks`, never on `stocker-product-panel`.
		 *
		 * Not fired on other screens or for users without `manage_woocommerce`.
		 *
		 * @api
		 * @since 1.0.0
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::ENQUEUE_ACTION is the literal, correctly prefixed 'stocker_product_panel_enqueue_scripts'.
		do_action( self::ENQUEUE_ACTION );

		$added = $this->addons->safe_handles( array_values( array_diff( wp_scripts()->queue, $queued ) ), self::SCRIPT_HANDLE, self::ENQUEUE_ACTION, '1.0.0' );

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->build->url( 'product-panel.js' ),
			array_values( array_unique( array_merge( $asset['dependencies'], $added ) ) ),
			$asset['version'],
			true
		);
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.stockerProductPanel = ' . $this->build->inline_json(
				array(
					'restNamespace' => 'stocker/v1',
					'itemUrl'       => admin_url( 'admin.php?page=stocker&module=stock&view=item&id=' ),
					'materialsUrl'  => admin_url( 'admin.php?page=stocker&module=stock' ),
					'newItemUrl'    => admin_url( 'admin.php?page=stocker&module=stock&view=item&id=new' ),
					'productsUrl'   => admin_url( 'edit.php?post_type=product' ),
					'hasItems'      => $this->has_items(),
					'units'         => Unit::payload(),
					// Lets the client warn when an add-on section renders a named form control (`client/product-panel/sections.js`).
					'scriptDebug'   => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
				)
			) . ';',
			'before'
		);
		wp_enqueue_style( self::SCRIPT_HANDLE, $this->build->url( 'product-panel.css' ), array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'kishkin-stocker' );
	}

	/**
	 * Parses hidden input JSON into requirement lines.
	 *
	 * The initial decode runs twice on purpose: `json_decode( $json, true )` alone cannot tell a JSON
	 * object with sequential numeric string keys (e.g. `{"0":{...}}`) apart from a JSON list
	 * (`[{...}]`) — both decode to an identical, `array_is_list()`-true PHP array. Decoding once more
	 * without `$associative` keeps a top-level JSON object as `stdClass` (never an array) regardless of
	 * its keys, which is what actually distinguishes "not a list" here.
	 *
	 * @since 1.0.0
	 *
	 * @param string $json `[{"item_id": int, "quantity": "decimal"}]`.
	 * @return list<Requirement>|null Null when anything is malformed, not a list, not positive or duplicated.
	 */
	public function parse_lines( string $json ): ?array {
		if ( ! is_array( json_decode( $json ) ) ) {
			return null;
		}

		$data = json_decode( $json, true );

		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			return null;
		}

		$lines = array();
		$seen  = array();

		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['item_id'], $row['quantity'] ) || ! is_int( $row['item_id'] ) || ! is_string( $row['quantity'] ) ) {
				return null;
			}

			if ( $row['item_id'] <= 0 || isset( $seen[ $row['item_id'] ] ) ) {
				return null;
			}

			try {
				$quantity = Quantity::from_string( $row['quantity'] );
			} catch ( InvalidArgumentException $e ) {
				return null;
			}

			if ( ! $quantity->is_positive() ) {
				return null;
			}

			$seen[ $row['item_id'] ] = true;
			$lines[]                 = new Requirement( $row['item_id'], $quantity );
		}//end foreach

		return $lines;
	}

	/**
	 * Panel configuration.
	 *
	 * @param int         $product_id Product or variation ID.
	 * @param string|null $mode       Variation mode, null for products.
	 * @param int|null    $parent_id  Variable parent ID; its lines are pulled in for `items` only (I6), never `lines`.
	 * @return array{productId: int, productMode: string, variations: list<array{id: int, label: string, recipe: string, canMake: int|null, limitedBy: string|null, counting: bool, stock: int|null}>, lines: list<array{item_id: int, quantity: string}>, items: list<array{id: int, name: string, unit: string, stock: string, status: string}>, managed: bool, mode: string|null, stockMode: string, stockModeStored: bool, counting: bool, ready: array{itemId: int, units: int, status: string}|null, currentStock: int|null, backordersOff: bool}
	 */
	private function config( int $product_id, ?string $mode, ?int $parent_id = null ): array {
		$lines    = $this->requirements->lines_for_product( $product_id );
		$item_ids = array_map( static fn ( Requirement $line ): int => $line->item_id, $lines );

		if ( null !== $parent_id ) {
			$parent_lines = $this->requirements->lines_for_product( $parent_id );
			$item_ids     = array_merge( $item_ids, array_map( static fn ( Requirement $line ): int => $line->item_id, $parent_lines ) );
		}

		$items   = $this->items->find_many( array_values( array_unique( $item_ids ) ) );
		$product = wc_get_product( $product_id );
		$managed = $product instanceof WC_Product && $this->resolver->is_managed( $product );
		$ready   = $product instanceof WC_Product ? $this->ready->item( $product ) : null;
		$stock   = $product instanceof WC_Product && true === $product->get_manage_stock() ? $product->get_stock_quantity() : null;

		return array(
			'productId'       => $product_id,
			'productMode'     => $product instanceof WC_Product_Variable ? $this->resolver->product_mode( $product ) : RequirementResolver::STOCK_OFF,
			'variations'      => $product instanceof WC_Product_Variable ? $this->variation_summary( $product ) : array(),
			'lines'           => array_map(
				static fn ( Requirement $line ): array => array(
					'item_id'  => $line->item_id,
					'quantity' => $line->quantity->to_string(),
				),
				$lines
			),
			'items'           => array_values(
				array_map(
					static fn ( StockItem $item ): array => array(
						'id'     => $item->id,
						'name'   => $item->name,
						'unit'   => $item->unit,
						'stock'  => $item->stock->to_string(),
						'status' => $item->status->value,
					),
					$items
				)
			),
			'managed'         => $managed,
			'mode'            => $mode,
			'stockMode'       => $product instanceof WC_Product ? $this->resolver->stock_mode( $product ) : RequirementResolver::STOCK_OFF,
			'stockModeStored' => $product instanceof WC_Product && null !== $this->resolver->stored_stock_mode( $product ),
			'counting'        => $managed,
			'ready'           => null === $ready ? null : array(
				'itemId' => $ready->id,
				'units'  => $ready->stock->divide_floor( Quantity::from_int( 1 ) ),
				'status' => $ready->status->value,
			),
			'currentStock'    => null === $stock ? null : (int) floor( (float) $stock ),
			'backordersOff'   => $product instanceof WC_Product && $this->backorders->overrides( $product ),
		);
	}

	/**
	 * Rows of the Variations summary on a variable product's Recipe tab: each variation's recipe setting, "Can make"
	 * and limiting component, in one batched read. The first 100 variations only; the summary is a quick look, the
	 * variations themselves are edited in the Variations tab.
	 *
	 * @param WC_Product_Variable $product Variable product.
	 * @return list<array{id: int, label: string, recipe: string, canMake: int|null, limitedBy: string|null, counting: bool, stock: int|null}>
	 */
	private function variation_summary( WC_Product_Variable $product ): array {
		$ids = array_slice( array_values( array_map( 'intval', $product->get_children() ) ), 0, CanMakeService::MAX_IDS );

		if ( array() === $ids ) {
			return array();
		}

		$can_make = $this->can_make->for_products( $ids );
		$rows     = array();

		foreach ( $ids as $id ) {
			$variation = wc_get_product( $id );

			if ( ! $variation instanceof WC_Product_Variation ) {
				continue;
			}

			$row    = $can_make[ $id ] ?? null;
			$label  = $variation->get_attribute_summary();
			$stock  = true === $variation->get_manage_stock() ? $variation->get_stock_quantity() : null;
			$rows[] = array(
				'id'        => $id,
				'label'     => '' !== $label ? $label : sprintf( '#%d', $id ),
				'recipe'    => $this->resolver->variation_mode( $variation ),
				'canMake'   => $row['can_make'] ?? null,
				'limitedBy' => $row['limited_by']['name'] ?? null,
				'counting'  => $this->resolver->is_managed( $variation ),
				'stock'     => null === $stock ? null : (int) floor( (float) $stock ),
			);
		}

		return $rows;
	}

	/**
	 * Prints the product panel's fallback markup: no `data-config`, a reload message, and hidden inputs
	 * carrying a well-formed, non-dirty payload (existing lines when they can still be read, `[]` otherwise).
	 *
	 * @param int $product_id Product ID.
	 */
	private function render_panel_fallback( int $product_id ): void {
		printf(
			'<div id="%1$s" class="panel woocommerce_options_panel hidden"><div class="options_group"><div class="stocker-product-panel" data-stocker-panel="product"><p>%2$s</p></div></div><input type="hidden" id="%3$s" name="%3$s" value="%4$s"><input type="hidden" id="%5$s" name="%5$s" value="0">%6$s%7$s</div>',
			esc_attr( self::PANEL_ID ),
			esc_html__( 'Materials couldn’t load. Reload the page.', 'kishkin-stocker' ),
			esc_attr( self::FIELD ),
			esc_attr( $this->fallback_lines_json( $product_id ) ),
			esc_attr( self::DIRTY_FIELD ),
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() returns escaped markup.
			$this->stock_mode_inputs( null ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in stock_mode_inputs().
		);
	}

	/**
	 * Prints one variation panel's fallback markup: no `data-config`, a reload message, and hidden
	 * inputs carrying a well-formed, non-dirty payload.
	 *
	 * @param int    $index        Variation index in the form.
	 * @param int    $variation_id Variation ID.
	 * @param string $mode         Variation mode, resolved before the failed config lookup.
	 */
	private function render_variation_fallback( int $index, int $variation_id, string $mode ): void {
		printf(
			'<div class="stocker-product-panel stocker-variation" data-stocker-panel="variation"><p>%1$s</p></div><input type="hidden" class="stocker-variation-lines" name="%2$s[%3$d]" value="%4$s"><input type="hidden" class="stocker-variation-mode" name="%5$s[%3$d]" value="%6$s"><input type="hidden" class="stocker-variation-dirty" name="%7$s[%3$d]" value="0"><input type="hidden" name="%8$s[%3$d]" value="%9$s">%10$s',
			esc_html__( 'Materials couldn’t load. Reload the page.', 'kishkin-stocker' ),
			esc_attr( self::VARIATION_FIELD ),
			(int) $index,
			esc_attr( $this->fallback_lines_json( $variation_id ) ),
			esc_attr( self::VARIATION_MODE_FIELD ),
			esc_attr( $mode ),
			esc_attr( self::VARIATION_DIRTY_FIELD ),
			esc_attr( self::VARIATION_NONCE_FIELD ),
			esc_attr( wp_create_nonce( self::NONCE_ACTION . '_' . $variation_id ) ),
			$this->stock_mode_inputs( $index ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in stock_mode_inputs().
		);
	}

	/**
	 * Hidden stock mode inputs of the product panel (`$index` null) or of one variation.
	 *
	 * @param int|null $index Variation index.
	 */
	private function stock_mode_inputs( ?int $index ): string {
		if ( null === $index ) {
			return sprintf(
				'<input type="hidden" id="%1$s" name="%1$s" value=""><input type="hidden" id="%2$s" name="%2$s" value="0"><input type="hidden" id="%3$s" name="%3$s" value=""><input type="hidden" id="%4$s" name="%4$s" value="">',
				esc_attr( self::STOCK_MODE_FIELD ),
				esc_attr( self::READY_FROM_STOCK_FIELD ),
				esc_attr( self::READY_SHOWN_FIELD ),
				esc_attr( self::PRODUCT_MODE_FIELD )
			);
		}

		return sprintf(
			'<input type="hidden" class="stocker-variation-stock-mode" name="%1$s[%4$d]" value=""><input type="hidden" class="stocker-variation-ready-from-stock" name="%2$s[%4$d]" value="0"><input type="hidden" class="stocker-variation-ready-shown" name="%3$s[%4$d]" value="">',
			esc_attr( self::VARIATION_STOCK_MODE_FIELD ),
			esc_attr( self::VARIATION_READY_FROM_STOCK_FIELD ),
			esc_attr( self::VARIATION_READY_SHOWN_FIELD ),
			$index
		);
	}

	/**
	 * Existing stored lines as JSON, for a fallback panel; `[]` when they cannot be read either.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	private function fallback_lines_json( int $product_id ): string {
		try {
			$lines = $this->requirements->lines_for_product( $product_id );
		} catch ( Throwable $e ) {
			return '[]';
		}

		$json = wp_json_encode(
			array_map(
				static fn ( Requirement $line ): array => array(
					'item_id'  => $line->item_id,
					'quantity' => $line->quantity->to_string(),
				),
				$lines
			)
		);

		return is_string( $json ) ? $json : '[]';
	}

	/**
	 * Whether at least one active material exists, for the panel's empty state; `true` (the
	 * non-empty assumption) when the count cannot be read.
	 */
	private function has_items(): bool {
		try {
			return $this->items->counts()['materials'] > 0;
		} catch ( Throwable $e ) {
			Logger::error( 'Could not read stock item counts for the product editor bundle', $e );
			return true;
		}
	}

	/**
	 * Saves lines (and a variation's mode) through the requirement service; reports a failure on the product screen.
	 *
	 * @param int         $product_id Product or variation ID.
	 * @param array       $lines      Lines.
	 * @param string|null $mode       Variation composition mode to store with them; null keeps the stored one.
	 *
	 * @phpstan-param list<Requirement> $lines
	 *
	 * @return bool Whether the lines were saved.
	 */
	private function persist( int $product_id, array $lines, ?string $mode = null ): bool {
		try {
			$this->service->save_composition( $product_id, $lines, $mode, null );
		} catch ( ValidationException $e ) {
			$this->error( __( 'Materials weren’t saved: a material no longer exists. Reload the page and try again.', 'kishkin-stocker' ) );
			return false;
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not save stock items for product %d', $product_id ), $e, array( 'product_id' => $product_id ) );
			$this->database_error();
			return false;
		}

		return true;
	}

	/**
	 * Posted text value, optionally from an indexed field; empty when missing or not a string.
	 *
	 * @param string   $field Field name.
	 * @param int|null $index Variation index, or null for a plain field.
	 */
	private function posted_scalar( string $field, ?int $index = null ): string {
		$value = $this->posted_value( $field, $index );

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Posted JSON text, optionally from an indexed field; decoded and validated by parse_lines().
	 *
	 * @param string   $field Field name.
	 * @param int|null $index Variation index, or null for a plain field.
	 */
	private function posted_raw( string $field, ?int $index = null ): string {
		$value = $this->posted_value( $field, $index );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Unslashed posted value. Callers read the nonce first and act on nothing else before verifying it.
	 *
	 * @param string   $field Field name.
	 * @param int|null $index Variation index, or null for a plain field.
	 * @return mixed
	 */
	private function posted_value( string $field, ?int $index ): mixed {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by the callers; values are type-checked, then sanitized or validated by them. Verified per-call-site in docs/learnings/2026-09-19-phpcs-strict-suppression-audit.md §3.
		$value = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : null;

		if ( null === $index ) {
			return $value;
		}

		return is_array( $value ) && isset( $value[ $index ] ) ? $value[ $index ] : null;
	}

	/**
	 * Parent product ID posted by the variations AJAX request. `save_variation()` and `before_variation_save()`
	 * only ever run from inside `WC_Meta_Box_Product_Data::save_variations()`, which WooCommerce's own AJAX
	 * handler calls exclusively and only after confirming `$_POST['product_id']` is non-empty
	 * (`WC_AJAX::save_variations()`) — so a `post_ID`-only fallback for the plain product form is unreachable
	 * and was removed (B10).
	 */
	private function posted_parent_id(): int {
		return absint( $this->posted_scalar( 'product_id' ) );
	}

	/**
	 * Adds the generic database-failure notice (I5): never leaks details, points to the WooCommerce logs.
	 */
	private function database_error(): void {
		$this->error( __( 'Materials weren’t saved because of a database error. Try again; details are in WooCommerce → Status → Logs.', 'kishkin-stocker' ) );
	}

	/**
	 * Adds a product screen error (shown after reload or in the variations AJAX response).
	 *
	 * @param string $message Translated message.
	 */
	private function error( string $message ): void {
		if ( class_exists( WC_Admin_Meta_Boxes::class ) ) {
			WC_Admin_Meta_Boxes::add_error( $message );
		}
	}
}
