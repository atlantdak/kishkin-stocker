/**
 * Stocker - the shared admin UI kit.
 *
 * Built as the `ui` entry and published on `window.stocker.ui`. Stocker's admin app and add-ons import it through the
 * `@stocker/ui` webpack external, so every name below is a contract: the object is frozen and the list is
 * asserted by `test/exports.test.js`. Jest maps `@stocker/ui` to this file.
 */

/**
 * Internal dependencies
 */
import '../shared/tokens.css';
import '../shared/fields.css';
import './components/shell.css';
import './components/display.css';
import './components/list-table/list-table.css';
import './components/chart/chart.css';
import { Card, EmptyState } from './components/card';
import CreateComponent from './components/create-component';
import { registerPackageStrings } from './i18n/package-strings';
import PageHeader, { TitleAction } from './components/page-header';
import ItemsTable from './components/items-table';
import ListTable, { ListEmpty } from './components/list-table/list-table';
import CardTable from './components/list-table/card-table';
import Chart from './components/chart/chart';
import RowActions from './components/list-table/row-actions';
import TablePager from './components/list-table/pager';
import TableTime from './components/list-table/table-time';
import Pill from './components/pill';
import StockGauge from './components/stock-gauge';
import {
	StockStatePill,
	ItemStatusPill,
	stockStates,
	countingLabel,
} from './components/stock-state';
import {
	SkeletonLine,
	SkeletonCard,
	LoadingRegion,
} from './components/skeleton';
import { InlineNotices, Snackbars } from './components/notices';
import ConfirmDialog from './components/confirm-dialog';
import SaveBar from './components/save-bar';
import RouteLink, { RouteButton } from './components/route-link';
import { ModuleTabs } from './components/module-tabs';
import {
	ErrorBoundary,
	ScreenFailed,
	NotFound,
} from './components/system-states';
import MovementTimeline from './components/movement-timeline';
import {
	AlertIcon,
	ChevronIcon,
	MoreIcon,
	PlusIcon,
	ReasonIcon,
	SyncIcon,
} from './components/icons';
import useIsNarrow from './components/use-is-narrow';
import {
	reasonLabel,
	reasonLabels,
	reasonElements,
} from './components/reasons';
import {
	RouterProvider,
	useRouter,
	useOptionalRouter,
	useDirty,
	useScreenTitle,
} from './router/router-context';
import { createDataHooks } from './data/create-data-hooks';
import { useStockerNotices, NOTICE_CONTEXT } from './data/notices';
import {
	errorMessage,
	errorCode,
	fieldErrorCodes,
	fieldErrorMessages,
	normalizeApiError,
	isResponseLike,
} from './data/errors';
import { formatDate, formatDateTime } from '../shared/format';
import {
	formatQuantity,
	formatSigned,
	parseQuantity,
	compareQuantities,
	defaultLocale,
} from '../shared/quantity';

// The API version is injected by PHP as an inline script before this bundle runs (null when absent).
registerPackageStrings();

const version = window.stockerApiVersion ?? null;

// `Pill` is the status pill of design v2 §1.9 (tones green/amber/red/grey/blue, optional quantity).
const kit = {
	Card,
	EmptyState,
	PageHeader,
	TitleAction,
	CreateComponent,
	ItemsTable,
	ListTable,
	ListEmpty,
	CardTable,
	Chart,
	RowActions,
	TablePager,
	TableTime,
	Pill,
	StockGauge,
	StockStatePill,
	ItemStatusPill,
	stockStates,
	countingLabel,
	SkeletonLine,
	SkeletonCard,
	LoadingRegion,
	InlineNotices,
	Snackbars,
	ConfirmDialog,
	SaveBar,
	RouteLink,
	RouteButton,
	ModuleTabs,
	ErrorBoundary,
	ScreenFailed,
	NotFound,
	MovementTimeline,
	AlertIcon,
	ChevronIcon,
	MoreIcon,
	PlusIcon,
	ReasonIcon,
	SyncIcon,
	useIsNarrow,
	reasonLabel,
	reasonLabels,
	reasonElements,
	RouterProvider,
	useRouter,
	useOptionalRouter,
	useDirty,
	useScreenTitle,
	createDataHooks,
	useStockerNotices,
	NOTICE_CONTEXT,
	errorMessage,
	errorCode,
	fieldErrorCodes,
	fieldErrorMessages,
	normalizeApiError,
	isResponseLike,
	formatDate,
	formatDateTime,
	formatQuantity,
	formatSigned,
	parseQuantity,
	compareQuantities,
	defaultLocale,
	version,
};

window.stocker = window.stocker ?? {};
window.stocker.ui = Object.freeze( kit );

export {
	Card,
	EmptyState,
	PageHeader,
	TitleAction,
	CreateComponent,
	ItemsTable,
	ListTable,
	ListEmpty,
	CardTable,
	Chart,
	RowActions,
	TablePager,
	TableTime,
	Pill,
	StockGauge,
	StockStatePill,
	ItemStatusPill,
	stockStates,
	countingLabel,
	SkeletonLine,
	SkeletonCard,
	LoadingRegion,
	InlineNotices,
	Snackbars,
	ConfirmDialog,
	SaveBar,
	RouteLink,
	RouteButton,
	ModuleTabs,
	ErrorBoundary,
	ScreenFailed,
	NotFound,
	MovementTimeline,
	AlertIcon,
	ChevronIcon,
	MoreIcon,
	PlusIcon,
	ReasonIcon,
	SyncIcon,
	useIsNarrow,
	reasonLabel,
	reasonLabels,
	reasonElements,
	RouterProvider,
	useRouter,
	useOptionalRouter,
	useDirty,
	useScreenTitle,
	createDataHooks,
	useStockerNotices,
	NOTICE_CONTEXT,
	errorMessage,
	errorCode,
	fieldErrorCodes,
	fieldErrorMessages,
	normalizeApiError,
	isResponseLike,
	formatDate,
	formatDateTime,
	formatQuantity,
	formatSigned,
	parseQuantity,
	compareQuantities,
	defaultLocale,
	version,
};
