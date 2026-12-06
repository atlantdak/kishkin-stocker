/**
 * The setup wizard (UX §6): four steps, skippable at every one, resumable at the saved step. Each step registers its
 * own "Next" action (validate, save, return whether to go on); the wizard saves the step number as it moves.
 */

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	exampleErrorText,
	LoadExampleDialog,
	loadExample,
} from '../shared/example-data';
import { listMaterials, saveSetup } from './api';
import { leave } from './navigate';
import ComponentsStep from './steps/components-step';
import CountingStep from './steps/counting-step';
import DoneStep from './steps/done-step';
import RecipeStep from './steps/recipe-step';

const STEPS = () => [
	__( 'Materials', 'kishkin-stocker' ),
	__( 'Recipe', 'kishkin-stocker' ),
	__( 'Counting', 'kishkin-stocker' ),
	__( 'Done', 'kishkin-stocker' ),
];

// Step 3 needs the product chosen in step 2, which a reload forgets, so a saved step 3 resumes at step 2.
export function resumeStep( saved ) {
	return 3 === saved ? 2 : Math.min( 4, Math.max( 1, saved ) );
}

export default function Wizard( { boot } ) {
	const [ step, setStep ] = useState( resumeStep( boot.state.step ) );
	const [ product, setProduct ] = useState( null );
	const [ lines, setLines ] = useState( [] );
	const [ known, setKnown ] = useState( {} );
	const [ counting, setCounting ] = useState( true );
	const [ materials, setMaterials ] = useState( 0 );
	const [ confirming, setConfirming ] = useState( false );
	const [ loading, setLoading ] = useState( false );
	const [ loadFailure, setLoadFailure ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const next = useRef( null );
	const registerNext = ( handler ) => {
		next.current = handler;
	};

	useEffect( () => {
		listMaterials().then(
			( rows ) => Array.isArray( rows ) && setMaterials( rows.length ),
			() => {}
		);
	}, [] );

	const goTo = ( target ) => {
		setStep( target );
		saveSetup( { step: target } ).catch( () => {} );
	};

	const finish = () =>
		saveSetup( { status: 'done', step: 4 } )
			.catch( () => {} )
			.then( () => leave( boot.urls.overview ) );

	const skip = () =>
		saveSetup( { status: 'skipped' } )
			.catch( () => {} )
			.then( () => leave( boot.urls.overview ) );

	const forward = async () => {
		setBusy( true );
		const ok = ( await next.current?.() ) ?? true;
		setBusy( false );

		if ( ! ok ) {
			return;
		}

		if ( 4 === step ) {
			finish();
		} else {
			goTo( step + 1 );
		}
	};

	const load = () => {
		setLoading( true );
		setLoadFailure( '' );
		loadExample().then(
			( data ) => {
				const id = data.example?.product_ids?.[ 0 ];

				setLoading( false );
				setConfirming( false );
				setMaterials( data.example?.item_ids?.length ?? 8 );

				if ( id ) {
					setProduct( {
						id,
						type: 'simple',
						name: __( 'Perfume Rose (example)', 'kishkin-stocker' ),
					} );
				}

				goTo( 2 );
			},
			( error ) => {
				setLoading( false );
				setLoadFailure( exampleErrorText( error ) );
			}
		);
	};

	const names = STEPS();

	return (
		<div className="ks-wizard">
			<header className="ks-wizard__header">
				<h1>
					{ boot.brand?.logo && (
						<img
							className="ks-wizard__logo"
							src={ boot.brand.logo }
							alt=""
							width="48"
							height="48"
						/>
					) }
					{ __( 'Stocker setup', 'kishkin-stocker' ) }
				</h1>
				<Button variant="link" onClick={ skip }>
					{ __( 'Skip setup', 'kishkin-stocker' ) }
				</Button>
			</header>
			<ol className="ks-wizard__steps">
				{ names.map( ( name, index ) => (
					<li
						key={ name }
						aria-current={ step === index + 1 ? 'step' : undefined }
						className={ step === index + 1 ? 'is-current' : '' }
					>
						{ sprintf(
							/* translators: 1: step number, 2: step name. */
							__( '%1$d. %2$s', 'kishkin-stocker' ),
							index + 1,
							name
						) }
					</li>
				) ) }
			</ol>
			<main className="ks-wizard__body">
				{ 1 === step && (
					<ComponentsStep
						boot={ boot }
						hasMaterials={ materials > 0 }
						onLoadExample={ () => setConfirming( true ) }
						onDone={ ( count ) =>
							setMaterials( ( current ) => current + count )
						}
						registerNext={ registerNext }
					/>
				) }
				{ 2 === step && (
					<RecipeStep
						boot={ boot }
						product={ product }
						onProduct={ setProduct }
						lines={ lines }
						onLines={ setLines }
						known={ known }
						onKnown={ setKnown }
						registerNext={ registerNext }
					/>
				) }
				{ 3 === step && (
					<CountingStep
						boot={ boot }
						product={ product }
						lines={ lines }
						known={ known }
						counting={ counting }
						onCounting={ setCounting }
						registerNext={ registerNext }
					/>
				) }
				{ 4 === step && <DoneStep boot={ boot } /> }
			</main>
			<footer className="ks-wizard__footer">
				<Button
					variant="tertiary"
					disabled={ step < 2 || busy }
					onClick={ () => goTo( step - 1 ) }
				>
					{ __( 'Back', 'kishkin-stocker' ) }
				</Button>
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ forward }
				>
					{ 4 === step
						? __( 'Go to Overview', 'kishkin-stocker' )
						: __( 'Next', 'kishkin-stocker' ) }
				</Button>
			</footer>
			{ confirming && (
				<LoadExampleDialog
					busy={ loading }
					failure={ loadFailure }
					onConfirm={ load }
					onCancel={ () => setConfirming( false ) }
				/>
			) }
		</div>
	);
}
