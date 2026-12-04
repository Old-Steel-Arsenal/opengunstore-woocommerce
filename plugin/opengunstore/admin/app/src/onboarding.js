/**
 * First-run guide on Home, shown instead of the status cards until it is
 * finished or skipped: store, FFL source, checkout. Each step saves through
 * POST /admin/settings; the last one (or its Skip) sets the done flag.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardFooter, CardHeader, Notice, Spinner } from '@wordpress/components';
import { api, boot, errorMessage } from './ui';
import { MixedCartChoice, Text } from './fields';

const text = ( label, value, onChange, extra = {} ) => <Text label={ label } value={ value } onChange={ onChange } { ...extra } />;

export default function Onboarding( { list, onDone } ) {
	const [ step, setStep ] = useState( 0 );
	const [ values, setValues ] = useState( null );
	const [ source, setSource ] = useState( 'list' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ fieldErrors, setFieldErrors ] = useState( {} );

	useEffect( () => {
		api.get( '/settings' ).then(
			( r ) => setValues( { ...r.values, ffl_core_api_hmac_secret: '' } ),
			( e ) => setError( errorMessage( e ) )
		);
	}, [] );

	if ( ! values ) {
		return error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : <Spinner />;
	}

	const set = ( key, value ) => setValues( ( v ) => ( { ...v, [ key ]: value } ) );
	const setStore = ( field, value ) => set( 'store', { ...values.store, [ field ]: value } );

	const save = ( payload, last ) => {
		setBusy( true );
		setError( '' );
		setFieldErrors( {} );
		const data = last ? { ...payload, ffl_core_onboarding_done: true } : payload;
		return api
			.post( '/settings', { values: data } )
			.then( () => ( last ? onDone() : setStep( step + 1 ) ) )
			.catch( ( e ) => {
				setFieldErrors( ( e && e.data && e.data.errors ) || {} );
				setError( errorMessage( e ) );
			} )
			.finally( () => setBusy( false ) );
	};
	const skip = () => ( step === 2 ? save( {}, true ) : setStep( step + 1 ) );

	const steps = [
		{
			title: __( 'Your store', 'opengunstore' ),
			body: (
				<div className="ogs-fields">
					{ text( __( 'Store name', 'opengunstore' ), values.store.name, ( v ) => setStore( 'name', v ), { error: fieldErrors.store } ) }
					{ text( __( 'Legal name', 'opengunstore' ), values.store.legal_name, ( v ) => setStore( 'legal_name', v ) ) }
					{ text( __( 'Phone', 'opengunstore' ), values.store.phone, ( v ) => setStore( 'phone', v ), { type: 'tel' } ) }
					{ text( __( 'Public email', 'opengunstore' ), values.store.email, ( v ) => setStore( 'email', v ), { type: 'email' } ) }
				</div>
			),
			payload: () => ( { store: values.store } ),
		},
		{
			title: __( 'Where dealer search comes from', 'opengunstore' ),
			body: (
				<>
					<div className="ogs-choices" role="radiogroup" aria-label={ __( 'FFL source', 'opengunstore' ) }>
						{ [
							[ 'pos', __( 'OpenGunstore POS', 'opengunstore' ) ],
							[ 'service', __( 'FFL data service', 'opengunstore' ) ],
							[ 'list', __( 'Built-in ATF list', 'opengunstore' ) ],
						].map( ( [ id, label ] ) => (
							<button key={ id } type="button" role="radio" aria-checked={ source === id } className={ `ogs-choice${ source === id ? ' is-selected' : '' }` } onClick={ () => setSource( id ) }>
								<span className="ogs-choice__title">{ label }</span>
							</button>
						) ) }
					</div>
					{ source === 'pos' && (
						<p>
							<Button variant="secondary" href={ boot.urls.posConnect } target="_blank" rel="noreferrer">
								{ __( 'How to connect from the POS', 'opengunstore' ) }
							</Button>
						</p>
					) }
					{ source === 'service' && boot.canCredentials && (
						<div className="ogs-fields">
							{ text( __( 'Endpoint URL', 'opengunstore' ), values.ffl_core_api_endpoint, ( v ) => set( 'ffl_core_api_endpoint', v ), { type: 'url', error: fieldErrors.ffl_core_api_endpoint } ) }
							{ text( __( 'Client ID', 'opengunstore' ), values.ffl_core_api_client_id, ( v ) => set( 'ffl_core_api_client_id', v ) ) }
							{ text( __( 'API key', 'opengunstore' ), values.ffl_core_api_hmac_secret, ( v ) => set( 'ffl_core_api_hmac_secret', v ), { type: 'password', autoComplete: 'new-password', error: fieldErrors.ffl_core_api_hmac_secret } ) }
						</div>
					) }
					{ source === 'service' && ! boot.canCredentials && (
						<p>{ __( 'Only an administrator can enter the data service key.', 'opengunstore' ) }</p>
					) }
					{ source === 'list' && (
						<p className="ogs-strong">
							{ list.rows > 0
								? sprintf(
									/* translators: 1: listing month as YYYY-MM, 2: number of licenses */
									__( 'ATF listing %1$s · %2$s licenses', 'opengunstore' ),
									list.month,
									list.rows.toLocaleString()
								)
								: __( 'The list is importing.', 'opengunstore' ) }
						</p>
					) }
				</>
			),
			payload: () =>
				source === 'service' && boot.canCredentials
					? {
						ffl_core_api_endpoint: values.ffl_core_api_endpoint,
						ffl_core_api_client_id: values.ffl_core_api_client_id,
						ffl_core_api_hmac_secret: values.ffl_core_api_hmac_secret,
					}
					: {},
		},
		{
			title: __( 'Checkout', 'opengunstore' ),
			body: (
				<div className="ogs-fields">
					{ text( __( 'In-store pickup FFL number', 'opengunstore' ), values.ffl_core_in_store_pickup_license, ( v ) => set( 'ffl_core_in_store_pickup_license', v ), {
						placeholder: '1-23-456-78-9A-12345',
						error: fieldErrors.ffl_core_in_store_pickup_license,
					} ) }
					<MixedCartChoice value={ values.ffl_core_shipping_override_mode } onChange={ ( v ) => set( 'ffl_core_shipping_override_mode', v ) } />
				</div>
			),
			payload: () => ( {
				ffl_core_in_store_pickup_license: values.ffl_core_in_store_pickup_license,
				ffl_core_shipping_override_mode: values.ffl_core_shipping_override_mode,
			} ),
		},
	];
	const current = steps[ step ];

	return (
		<Card className="ogs-card ogs-onboarding">
			<CardHeader>
				<h2>{ current.title }</h2>
				<span className="ogs-muted">
					{ sprintf(
						/* translators: 1: current step, 2: number of steps */
						__( 'Step %1$d of %2$d', 'opengunstore' ),
						step + 1,
						steps.length
					) }
				</span>
			</CardHeader>
			<CardBody>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ current.body }
			</CardBody>
			<CardFooter>
				<Button variant="tertiary" onClick={ skip } disabled={ busy }>{ __( 'Skip', 'opengunstore' ) }</Button>
				<Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => save( current.payload(), step === 2 ) }>
					{ step === 2 ? __( 'Finish', 'opengunstore' ) : __( 'Continue', 'opengunstore' ) }
				</Button>
			</CardFooter>
		</Card>
	);
}
