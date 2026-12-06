/**
 * Settings screen (design v2 §2.1): WordPress tabs over Settings, Tools and the add-on tabs. The Settings tab is one
 * form of section cards with a sticky save bar that appears only when the form is dirty; leaving it dirty asks
 * "Leave without saving?" (router guard + `beforeunload`). Tools has no Save. An add-on tab owns its state and save.
 */

/**
 * External dependencies
 */
import {
	InlineNotices,
	PageHeader,
	LoadingRegion,
	SaveBar,
	SkeletonCard,
	errorMessage,
	fieldErrorCodes,
	useDirty,
	useStockerNotices,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useSaveSettings, useSingleton } from '../../data/hooks';
import { AddonTab, applyTabsSlot } from '../../slots/tabs';
import { liteTabs, settingsDraft, settingsTabs } from './settings-form';
import SettingsNav from './settings-nav';
import SettingsTab from './settings-tab';
import ToolsTab from './tools-tab';

function SettingsForm( { record, tab, addonTab } ) {
	const { boot } = useRouter();
	const save = useSaveSettings();
	const notices = useStockerNotices();
	const [ baseline, setBaseline ] = useState( () => settingsDraft( record ) );
	const [ draft, setDraft ] = useState( baseline );
	const [ errors, setErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );
	const dirty = Object.keys( baseline ).some(
		( key ) => draft[ key ] !== baseline[ key ]
	);

	useDirty( dirty );

	// Leaving the Settings tab (after the router's "Leave without saving?") drops the draft, so coming back shows the
	// saved values instead of a stale unsaved form.
	useEffect( () => {
		if ( 'general' !== tab || addonTab ) {
			setDraft( baseline );
			setErrors( {} );
			setSaveError( '' );
		}
	}, [ tab, addonTab, baseline ] );

	const change = ( next ) => setDraft( next );

	const submit = async () => {
		setSaving( true );
		try {
			const result = settingsDraft( await save( draft ) );
			setSaveError( '' );
			setBaseline( result );
			setDraft( result );
			setErrors( {} );
			notices.success( __( 'Settings saved.', 'kishkin-stocker' ) );
		} catch ( error ) {
			const codes = fieldErrorCodes( error );
			setErrors( codes );
			setSaveError(
				Object.keys( codes ).length > 0
					? __(
							'Settings weren’t saved. Fix the highlighted field, then save again.',
							'kishkin-stocker'
						)
					: errorMessage(
							error,
							__(
								'Settings weren’t saved. Try again.',
								'kishkin-stocker'
							)
						)
			);
		}
		setSaving( false );
	};

	const discard = () => {
		setDraft( baseline );
		setErrors( {} );
		setSaveError( '' );
	};

	if ( addonTab ) {
		return <AddonTab tab={ addonTab } />;
	}

	if ( 'tools' === tab ) {
		return <ToolsTab />;
	}

	return (
		<form
			className="ks-settings-form"
			onSubmit={ ( event ) => {
				event.preventDefault();
				submit();
			} }
			noValidate
		>
			<SettingsTab
				draft={ draft }
				errors={ errors }
				onChange={ change }
				disabled={ saving }
				wc={ boot.wc }
				emailStatus={ record.low_stock_email }
				gate={ record.remove_all_data }
				canDeleteData={ !! boot.canDeleteData }
			/>
			{ saveError && (
				<div className="notice notice-error inline ks-settings-error">
					<p role="alert">{ saveError }</p>
				</div>
			) }
			<SaveBar
				status={ dirty ? 'dirty' : 'hidden' }
				onSave={ submit }
				onCancel={ discard }
				isSaving={ saving }
				saveLabel={ __( 'Save changes', 'kishkin-stocker' ) }
				cancelLabel={ __( 'Discard', 'kishkin-stocker' ) }
			/>
		</form>
	);
}

export default function SettingsScreen() {
	const { boot, resolution, navigate } = useRouter();
	const tab = resolution.tab || 'general';
	const addonTabs = useMemo(
		() => applyTabsSlot( liteTabs(), { boot } ),
		[ boot ]
	);
	const known = settingsTabs( addonTabs ).includes( tab );
	const { record, isLoading, error, retry } = useSingleton( 'settings' );

	useEffect( () => {
		if ( ! known ) {
			navigate( { module: 'settings' }, { replace: true, force: true } );
		}
	}, [ known, navigate ] );

	const header = (
		<PageHeader
			title={ __( 'Settings', 'kishkin-stocker' ) }
			tabs={
				<SettingsNav
					current={ known ? tab : 'general' }
					addonTabs={ addonTabs }
				/>
			}
		/>
	);

	let content;
	if ( ! record && isLoading ) {
		content = (
			<LoadingRegion>
				<SkeletonCard rows={ 3 } />
			</LoadingRegion>
		);
	} else if ( ! record ) {
		content = (
			<Notice
				status="error"
				isDismissible={ false }
				actions={ [
					{ label: __( 'Retry', 'kishkin-stocker' ), onClick: retry },
				] }
			>
				<strong>
					{ __( 'Settings couldn’t load.', 'kishkin-stocker' ) }
				</strong>{ ' ' }
				{ errorMessage(
					error,
					__(
						'Check your connection, then retry.',
						'kishkin-stocker'
					)
				) }
			</Notice>
		);
	} else {
		content = (
			<SettingsForm
				record={ record }
				tab={ known ? tab : 'general' }
				addonTab={ addonTabs.find( ( entry ) => entry.key === tab ) }
			/>
		);
	}

	return (
		<>
			{ header }
			<InlineNotices />
			{ content }
		</>
	);
}
