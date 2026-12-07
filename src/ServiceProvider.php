<?php
/**
 * Stocker - Service wiring.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker;

defined( 'ABSPATH' ) || exit;

use Stocker\Admin\AddonScripts;
use Stocker\Admin\Addons;
use Stocker\Admin\AddonsController;
use Stocker\Admin\AdminAssets;
use Stocker\Admin\AdminMenu;
use Stocker\Admin\AdminRouteRegistry;
use Stocker\Admin\AdminRouter;
use Stocker\Admin\BootPayload;
use Stocker\Admin\BuildAssets;
use Stocker\Admin\ProductEditor;
use Stocker\Admin\ProductListColumn;
use Stocker\Admin\SetupPage;
use Stocker\Admin\StockManagementNotice;
use Stocker\Admin\UninstallGateNotice;
use Stocker\Admin\AddonLicensePages;
use Stocker\Cart\CartValidator;
use Stocker\Checkout\HoldService;
use Stocker\Cli\CliCommand;
use Stocker\Cli\CliRegistrar;
use Stocker\Contracts\Registrable;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\HoldRepository;
use Stocker\Database\Installer;
use Stocker\Database\MovementRepository;
use Stocker\Database\OrderLineRepository;
use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\Schema;
use Stocker\Database\StockItemRepository;
use Stocker\Database\Transaction;
use Stocker\Domain\AvailabilityCalculator;
use Stocker\Domain\ShortageCalculator;
use Stocker\Export\CsvExporter;
use Stocker\Export\ExportController;
use Stocker\Import\CompositionImporter;
use Stocker\Import\ItemImporter;
use Stocker\Integration\WooCommerceCompatibility;
use Stocker\Notifications\LowStockNotifier;
use Stocker\Orders\OrderLineReconciler;
use Stocker\Recipes\BatchSaver;
use Stocker\Recipes\CompositionQuery;
use Stocker\Recipes\LineMerge;
use Stocker\Recipes\RecipeCopier;
use Stocker\Recipes\RowBuilder;
use Stocker\Requirements\ConsumptionCalculator;
use Stocker\Requirements\ManagedProductFinder;
use Stocker\Requirements\ProductBreakdown;
use Stocker\Requirements\ProductSnapshot;
use Stocker\Requirements\RequirementResolver;
use Stocker\Requirements\RequirementService;
use Stocker\Rest\AdditionalFields;
use Stocker\Rest\CompositionsController;
use Stocker\Rest\DashboardController;
use Stocker\Rest\StatsController;
use Stocker\Rest\ImportController;
use Stocker\Rest\ItemsController;
use Stocker\Rest\MovementsController;
use Stocker\Rest\ProductsController;
use Stocker\Rest\RestRoutes;
use Stocker\Rest\Serializer;
use Stocker\Rest\SettingsController;
use Stocker\Rest\SetupController;
use Stocker\Rest\ToolsController;
use Stocker\Settings\BackorderPolicy;
use Stocker\Setup\ActivationRedirect;
use Stocker\Setup\ExampleData;
use Stocker\Setup\SetupState;
use Stocker\Settings\Settings;
use Stocker\Stock\AvailabilityService;
use Stocker\Stock\CanMakeService;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\ProductStockService;
use Stocker\Stock\ReadyUnits;
use Stocker\Stock\StockService;
use Stocker\Tools\RepairService;

/**
 * Builds the container and lists services that register hooks.
 *
 * @since 1.0.0
 */
final class ServiceProvider {

	/**
	 * Creates the container with all service factories.
	 *
	 * @since 1.0.0
	 */
	public static function container(): Container {
		global $wpdb;

		$container = new Container();

		$container->set( Schema::class, static fn (): Schema => new Schema( $wpdb ) );
		$container->set( Installer::class, static fn ( Container $c ): Installer => new Installer( $wpdb, $c->get( Schema::class ) ) );
		$container->set(
			Transaction::class,
			/**
			 * Filters whether plugin transactions always use savepoints.
			 *
			 * @since 1.0.0
			 *
			 * @param bool $use_savepoints Default false.
			 */
			static fn (): Transaction => new Transaction( $wpdb, (bool) apply_filters( 'stocker_db_savepoints', false ) )
		);
		$container->set( DeadlockRetry::class, static fn ( Container $c ): DeadlockRetry => new DeadlockRetry( $c->get( Transaction::class ) ) );
		$container->set(
			StockItemRepository::class,
			static fn ( Container $c ): StockItemRepository => new StockItemRepository( $wpdb, $c->get( Schema::class ) )
		);
		$container->set(
			MovementRepository::class,
			static fn ( Container $c ): MovementRepository => new MovementRepository( $wpdb, $c->get( Schema::class ) )
		);
		$container->set(
			RequirementRepository::class,
			static fn ( Container $c ): RequirementRepository => new RequirementRepository( $wpdb, $c->get( Schema::class ), $c->get( Transaction::class ) )
		);
		$container->set(
			RequirementResolver::class,
			static fn ( Container $c ): RequirementResolver => new RequirementResolver( $c->get( RequirementRepository::class ) )
		);
		$container->set(
			ConsumptionCalculator::class,
			static fn ( Container $c ): ConsumptionCalculator => new ConsumptionCalculator( $c->get( RequirementResolver::class ), $c->get( ReadyUnits::class ) )
		);
		$container->set(
			StockService::class,
			static fn ( Container $c ): StockService => new StockService(
				$c->get( StockItemRepository::class ),
				$c->get( MovementRepository::class ),
				$c->get( Transaction::class ),
				$c->get( DeadlockRetry::class ),
				$c->get( RequirementRepository::class )
			)
		);

		$container->set( HoldRepository::class, static fn ( Container $c ): HoldRepository => new HoldRepository( $wpdb, $c->get( Schema::class ) ) );
		$container->set( AvailabilityCalculator::class, static fn (): AvailabilityCalculator => new AvailabilityCalculator() );
		$container->set(
			AvailabilityService::class,
			static fn ( Container $c ): AvailabilityService => new AvailabilityService(
				$c->get( StockItemRepository::class ),
				$c->get( HoldRepository::class ),
				$c->get( AvailabilityCalculator::class )
			)
		);

		$container->set( ProductRepository::class, static fn (): ProductRepository => new ProductRepository( $wpdb ) );
		$container->set(
			ReadyUnits::class,
			static fn ( Container $c ): ReadyUnits => new ReadyUnits( $c->get( RequirementResolver::class ), $c->get( StockItemRepository::class ) )
		);
		$container->set(
			MaterializationService::class,
			static fn ( Container $c ): MaterializationService => new MaterializationService(
				$c->get( RequirementResolver::class ),
				$c->get( RequirementRepository::class ),
				$c->get( AvailabilityService::class ),
				$c->get( ProductRepository::class ),
				$c->get( ReadyUnits::class )
			)
		);
		$container->set(
			RequirementService::class,
			static fn ( Container $c ): RequirementService => new RequirementService(
				$c->get( RequirementRepository::class ),
				$c->get( StockItemRepository::class ),
				$c->get( MaterializationService::class ),
				$c->get( ProductRepository::class ),
				$c->get( Transaction::class ),
				$c->get( DeadlockRetry::class ),
				$c->get( ProductStockService::class )
			)
		);
		$container->set(
			CanMakeService::class,
			static fn ( Container $c ): CanMakeService => new CanMakeService(
				$c->get( RequirementResolver::class ),
				$c->get( RequirementRepository::class ),
				$c->get( AvailabilityService::class ),
				$c->get( StockItemRepository::class ),
				$c->get( ProductRepository::class ),
				$c->get( AvailabilityCalculator::class )
			)
		);
		$container->set(
			ProductStockService::class,
			static fn ( Container $c ): ProductStockService => new ProductStockService(
				$c->get( RequirementResolver::class ),
				$c->get( StockItemRepository::class ),
				$c->get( StockService::class ),
				$c->get( MaterializationService::class ),
				$c->get( ReadyUnits::class ),
				$c->get( DeadlockRetry::class ),
				$c->get( HoldRepository::class ),
				$c->get( ProductRepository::class ),
				$c->get( RequirementRepository::class )
			)
		);

		$container->set( OrderLineRepository::class, static fn ( Container $c ): OrderLineRepository => new OrderLineRepository( $wpdb, $c->get( Schema::class ) ) );
		$container->set(
			OrderLineReconciler::class,
			static fn ( Container $c ): OrderLineReconciler => new OrderLineReconciler(
				$c->get( OrderLineRepository::class ),
				$c->get( RequirementResolver::class ),
				$c->get( StockService::class ),
				$c->get( DeadlockRetry::class ),
				$c->get( MaterializationService::class ),
				$c->get( ReadyUnits::class ),
				$c->get( StockItemRepository::class )
			)
		);

		$container->set( ShortageCalculator::class, static fn (): ShortageCalculator => new ShortageCalculator() );
		$container->set(
			CartValidator::class,
			static fn ( Container $c ): CartValidator => new CartValidator(
				$c->get( RequirementResolver::class ),
				$c->get( AvailabilityService::class ),
				$c->get( StockItemRepository::class ),
				$c->get( ShortageCalculator::class ),
				$c->get( ConsumptionCalculator::class )
			)
		);

		$container->set(
			HoldService::class,
			static fn ( Container $c ): HoldService => new HoldService(
				$c->get( HoldRepository::class ),
				$c->get( StockItemRepository::class ),
				$c->get( AvailabilityService::class ),
				$c->get( ConsumptionCalculator::class ),
				$c->get( ShortageCalculator::class ),
				$c->get( DeadlockRetry::class )
			)
		);

		$container->set( WooCommerceCompatibility::class, static fn (): WooCommerceCompatibility => new WooCommerceCompatibility() );
		$container->set( StockManagementNotice::class, static fn (): StockManagementNotice => new StockManagementNotice() );
		$container->set(
			LowStockNotifier::class,
			static fn ( Container $c ): LowStockNotifier => new LowStockNotifier( $c->get( StockItemRepository::class ) )
		);

		$container->set( AdminRouteRegistry::class, static fn (): AdminRouteRegistry => new AdminRouteRegistry() );
		$container->set( AdminRouter::class, static fn ( Container $c ): AdminRouter => new AdminRouter( $c->get( AdminRouteRegistry::class ) ) );
		$container->set( Addons::class, static fn (): Addons => new Addons() );
		$container->set( BootPayload::class, static fn ( Container $c ): BootPayload => new BootPayload( $c->get( AdminRouteRegistry::class ), $c->get( Addons::class ) ) );
		$container->set(
			AdminMenu::class,
			static fn ( Container $c ): AdminMenu => new AdminMenu( $c->get( AdminRouteRegistry::class ), $c->get( AdminRouter::class ) )
		);
		$container->set( BuildAssets::class, static fn (): BuildAssets => new BuildAssets() );
		$container->set( AddonScripts::class, static fn (): AddonScripts => new AddonScripts() );
		$container->set(
			AdminAssets::class,
			static fn ( Container $c ): AdminAssets => new AdminAssets( $c->get( AdminRouter::class ), $c->get( BootPayload::class ), $c->get( BuildAssets::class ), $c->get( AddonScripts::class ) )
		);
		$container->set(
			ProductEditor::class,
			static fn ( Container $c ): ProductEditor => new ProductEditor(
				$c->get( RequirementRepository::class ),
				$c->get( RequirementService::class ),
				$c->get( RequirementResolver::class ),
				$c->get( StockItemRepository::class ),
				$c->get( BuildAssets::class ),
				$c->get( ProductStockService::class ),
				$c->get( MaterializationService::class ),
				$c->get( ReadyUnits::class ),
				$c->get( BackorderPolicy::class ),
				$c->get( AddonScripts::class ),
				$c->get( CanMakeService::class )
			)
		);

		$container->set(
			ProductListColumn::class,
			static fn ( Container $c ): ProductListColumn => new ProductListColumn(
				$c->get( CanMakeService::class ),
				$c->get( CompositionQuery::class ),
				$c->get( BuildAssets::class )
			)
		);

		$container->set( Serializer::class, static fn (): Serializer => new Serializer() );
		$container->set( AdditionalFields::class, static fn (): AdditionalFields => new AdditionalFields() );
		$container->set(
			ProductBreakdown::class,
			static fn ( Container $c ): ProductBreakdown => new ProductBreakdown(
				$c->get( RequirementResolver::class ),
				$c->get( AvailabilityService::class ),
				$c->get( StockItemRepository::class ),
				$c->get( ReadyUnits::class )
			)
		);
		$container->set(
			MovementsController::class,
			static fn ( Container $c ): MovementsController => new MovementsController(
				$c->get( MovementRepository::class ),
				$c->get( StockItemRepository::class ),
				$c->get( Serializer::class )
			)
		);
		$container->set(
			ItemsController::class,
			static fn ( Container $c ): ItemsController => new ItemsController(
				$c->get( StockItemRepository::class ),
				$c->get( StockService::class ),
				$c->get( Serializer::class ),
				$c->get( MovementsController::class ),
				$c->get( RequirementRepository::class ),
				$c->get( AvailabilityService::class ),
				$c->get( MovementRepository::class ),
				$c->get( ProductBreakdown::class ),
				$c->get( ProductRepository::class ),
				$c->get( RequirementResolver::class ),
				$c->get( AdditionalFields::class ),
				$c->get( DeadlockRetry::class ),
				$c->get( Transaction::class )
			)
		);
		$container->set(
			ManagedProductFinder::class,
			static fn ( Container $c ): ManagedProductFinder => new ManagedProductFinder(
				$c->get( RequirementRepository::class ),
				$c->get( MaterializationService::class ),
				$c->get( RequirementResolver::class )
			)
		);
		$container->set(
			ProductSnapshot::class,
			static fn ( Container $c ): ProductSnapshot => new ProductSnapshot(
				$c->get( RequirementRepository::class ),
				$c->get( MaterializationService::class ),
				$c->get( RequirementResolver::class ),
				$c->get( StockItemRepository::class )
			)
		);
		$container->set(
			ProductsController::class,
			static fn ( Container $c ): ProductsController => new ProductsController(
				$c->get( RequirementRepository::class ),
				$c->get( RequirementService::class ),
				$c->get( RequirementResolver::class ),
				$c->get( ManagedProductFinder::class ),
				$c->get( MaterializationService::class ),
				$c->get( ProductBreakdown::class ),
				$c->get( StockItemRepository::class ),
				$c->get( Serializer::class ),
				$c->get( ProductStockService::class ),
				$c->get( AdditionalFields::class ),
				$c->get( CanMakeService::class )
			)
		);
		$container->set(
			BackorderPolicy::class,
			static fn ( Container $c ): BackorderPolicy => new BackorderPolicy(
				$c->get( RequirementResolver::class ),
				$c->get( ManagedProductFinder::class ),
				$c->get( MaterializationService::class )
			)
		);
		$container->set(
			Settings::class,
			static fn ( Container $c ): Settings => new Settings( $c->get( HoldService::class ), $c->get( BackorderPolicy::class ) )
		);
		$container->set(
			UninstallGateNotice::class,
			static fn ( Container $c ): UninstallGateNotice => new UninstallGateNotice( $c->get( Settings::class ) )
		);
		$container->set(
			DashboardController::class,
			static fn ( Container $c ): DashboardController => new DashboardController(
				$c->get( StockItemRepository::class ),
				$c->get( MovementsController::class ),
				$c->get( Serializer::class ),
				$c->get( ProductSnapshot::class ),
				$c->get( CanMakeService::class ),
				$c->get( MovementRepository::class ),
				$c->get( SetupState::class ),
				$c->get( ExampleData::class )
			)
		);
		$container->set(
			StatsController::class,
			static fn ( Container $c ): StatsController => new StatsController(
				$c->get( MovementRepository::class ),
				$c->get( StockItemRepository::class ),
				$c->get( ProductSnapshot::class )
			)
		);
		$container->set( SetupState::class, static fn (): SetupState => new SetupState() );
		$container->set(
			SetupPage::class,
			static fn ( Container $c ): SetupPage => new SetupPage(
				$c->get( BuildAssets::class ),
				$c->get( SetupState::class ),
				$c->get( ExampleData::class ),
				$c->get( LowStockNotifier::class )
			)
		);
		$container->set( ActivationRedirect::class, static fn ( Container $c ): ActivationRedirect => new ActivationRedirect( $c->get( SetupState::class ) ) );
		$container->set(
			ExampleData::class,
			static fn ( Container $c ): ExampleData => new ExampleData( $c->get( StockService::class ), $c->get( RequirementService::class ) )
		);
		$container->set(
			SetupController::class,
			static fn ( Container $c ): SetupController => new SetupController( $c->get( SetupState::class ), $c->get( ExampleData::class ) )
		);
		$container->set(
			SettingsController::class,
			static fn ( Container $c ): SettingsController => new SettingsController( $c->get( Settings::class ), $c->get( LowStockNotifier::class ) )
		);
		$container->set(
			RepairService::class,
			static fn ( Container $c ): RepairService => new RepairService(
				$c->get( RequirementRepository::class ),
				$c->get( RequirementService::class ),
				$c->get( MaterializationService::class ),
				$c->get( OrderLineReconciler::class ),
				$c->get( MovementRepository::class )
			)
		);
		$container->set( AddonLicensePages::class, static fn ( Container $c ): AddonLicensePages => new AddonLicensePages( $c->get( Addons::class ) ) );
		$container->set( AddonsController::class, static fn ( Container $c ): AddonsController => new AddonsController( $c->get( Addons::class ) ) );
		$container->set(
			ToolsController::class,
			static fn ( Container $c ): ToolsController => new ToolsController(
				$c->get( RepairService::class ),
				$c->get( MovementsController::class )
			)
		);
		$container->set(
			CliCommand::class,
			static fn ( Container $c ): CliCommand => new CliCommand( $c->get( RepairService::class ), $c->get( ProductStockService::class ) )
		);
		$container->set( CliRegistrar::class, static fn ( Container $c ): CliRegistrar => new CliRegistrar( $c->get( CliCommand::class ) ) );
		$container->set(
			CsvExporter::class,
			static fn ( Container $c ): CsvExporter => new CsvExporter(
				$c->get( StockItemRepository::class ),
				$c->get( MovementRepository::class ),
				$c->get( RequirementRepository::class ),
				$c->get( ProductRepository::class ),
				$c->get( RequirementResolver::class )
			)
		);
		$container->set( ExportController::class, static fn ( Container $c ): ExportController => new ExportController( $c->get( CsvExporter::class ) ) );
		$container->set(
			ItemImporter::class,
			static fn ( Container $c ): ItemImporter => new ItemImporter(
				$c->get( StockItemRepository::class ),
				$c->get( StockService::class ),
				$c->get( MaterializationService::class ),
				$c->get( DeadlockRetry::class )
			)
		);
		$container->set(
			CompositionImporter::class,
			static fn ( Container $c ): CompositionImporter => new CompositionImporter(
				$c->get( StockItemRepository::class ),
				$c->get( RequirementRepository::class ),
				$c->get( RequirementService::class ),
				$c->get( RequirementResolver::class ),
				$c->get( MaterializationService::class )
			)
		);
		$container->set(
			ImportController::class,
			static fn ( Container $c ): ImportController => new ImportController( $c->get( ItemImporter::class ), $c->get( CompositionImporter::class ) )
		);

		$container->set(
			Api::class,
			static fn ( Container $c ): Api => new Api(
				$c->get( StockItemRepository::class ),
				$c->get( AvailabilityService::class ),
				$c->get( RequirementResolver::class ),
				$c->get( RequirementRepository::class ),
				$c->get( RequirementService::class ),
				$c->get( MaterializationService::class ),
				$c->get( ProductBreakdown::class ),
				$c->get( ProductSnapshot::class ),
				$c->get( MovementRepository::class ),
				$c->get( CanMakeService::class ),
				$c->get( ProductStockService::class ),
				$c->get( DeadlockRetry::class )
			)
		);

		$container->set( LineMerge::class, static fn (): LineMerge => new LineMerge() );
		$container->set( CompositionQuery::class, static fn ( Container $c ): CompositionQuery => new CompositionQuery( static fn (): Api => $c->get( Api::class ) ) );
		$container->set( RowBuilder::class, static fn ( Container $c ): RowBuilder => new RowBuilder( static fn (): Api => $c->get( Api::class ) ) );
		$container->set(
			BatchSaver::class,
			static fn ( Container $c ): BatchSaver => new BatchSaver( static fn (): Api => $c->get( Api::class ), $c->get( LineMerge::class ) )
		);
		$container->set(
			RecipeCopier::class,
			static fn ( Container $c ): RecipeCopier => new RecipeCopier( static fn (): Api => $c->get( Api::class ), $c->get( LineMerge::class ), $c->get( BatchSaver::class ) )
		);
		$container->set(
			CompositionsController::class,
			static fn ( Container $c ): CompositionsController => new CompositionsController(
				$c->get( CompositionQuery::class ),
				$c->get( RowBuilder::class ),
				$c->get( BatchSaver::class ),
				$c->get( RecipeCopier::class )
			)
		);

		$container->set(
			RestRoutes::class,
			static fn ( Container $c ): RestRoutes => new RestRoutes(
				array(
					$c->get( ItemsController::class ),
					$c->get( MovementsController::class ),
					$c->get( ProductsController::class ),
					$c->get( DashboardController::class ),
					$c->get( StatsController::class ),
					$c->get( SettingsController::class ),
					$c->get( ToolsController::class ),
					$c->get( ImportController::class ),
					$c->get( CompositionsController::class ),
					$c->get( SetupController::class ),
					$c->get( AddonsController::class ),
				)
			)
		);

		return $container;
	}

	/**
	 * Services whose register() runs on boot, in order.
	 *
	 * @since 1.0.0
	 *
	 * @return list<class-string<Registrable>>
	 */
	public static function registrables(): array {
		return array(
			WooCommerceCompatibility::class,
			StockManagementNotice::class,
			UninstallGateNotice::class,
			AddonLicensePages::class,
			MaterializationService::class,
			BackorderPolicy::class,
			RequirementService::class,
			OrderLineReconciler::class,
			CartValidator::class,
			HoldService::class,
			LowStockNotifier::class,
			RestRoutes::class,
			CliRegistrar::class,
			AdminMenu::class,
			AdminAssets::class,
			ExportController::class,
			ProductEditor::class,
			ProductListColumn::class,
			ActivationRedirect::class,
			SetupPage::class,
		);
	}
}
