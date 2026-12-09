/**
 * Settings: five tabs over one draft. Changes collect in a save bar (Discard /
 * Save); a save can be undone from its snackbar; a field the server refused
 * shows the reason under it and nothing is saved.
 */
import { __ } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, CheckboxControl, Modal, Notice, PanelBody, Spinner, TabPanel } from '@wordpress/components';
import { api, boot, errorMessage, Pill, useSnackbars } from './ui';
import { applyUndone, buildDraft, changedValues, dirtyKeys, undoValues } from './form-state.mjs';
import { MixedCartChoice, Secret, Text, Textarea, Toggle } from './fields';

const POS = 'ffl_core_dropship_pos';
const BRAND = 'ffl_core_growth_brand';
const COPY = 'ffl_core_growth_copy';
const TERMS = 'ffl_core_signup_coupon_terms';

/** The 15 email texts, grouped by the email or form they appear in. */
const copyGroups = () => [
	[ __( 'Signup forms', 'opengunstore' ), [ [ 'signup_head', __( 'Heading', 'opengunstore' ) ], [ 'signup_text', __( 'Text', 'opengunstore' ) ], [ 'footer_head', __( 'Footer heading', 'opengunstore' ) ] ] ],
	[ __( 'Sold-out products', 'opengunstore' ), [ [ 'oos_label', __( 'Label', 'opengunstore' ) ], [ 'oos_text', __( 'Text', 'opengunstore' ) ] ] ],
	[ __( 'Welcome email', 'opengunstore' ), [ [ 'welcome_intro', __( 'Intro', 'opengunstore' ) ], [ 'welcome_more', __( 'Text', 'opengunstore' ) ], [ 'shop_button', __( 'Shop button', 'opengunstore' ) ], [ 'questions', __( 'Questions line', 'opengunstore' ) ] ] ],
	[ __( 'Coupon reminder', 'opengunstore' ), [ [ 'reminder_text', __( 'Text', 'opengunstore' ) ] ] ],
	[ __( 'Back-in-stock email', 'opengunstore' ), [ [ 'bis_text', __( 'Text', 'opengunstore' ) ] ] ],
	[ __( 'New arrivals email', 'opengunstore' ), [ [ 'na_head', __( 'Heading', 'opengunstore' ) ], [ 'na_intro', __( 'Intro', 'opengunstore' ) ] ] ],
	[ __( 'Review request email', 'opengunstore' ), [ [ 'review_thanks', __( 'Thanks', 'opengunstore' ) ], [ 'review_text', __( 'Text', 'opengunstore' ) ] ] ],
];

function LogoPicker( { value, onChange } ) {
	const media = window.wp && window.wp.media;
	const open = () => {
		const frame = media( { title: __( 'Email logo', 'opengunstore' ), library: { type: 'image' }, multiple: false } );
		frame.on( 'select', () => onChange( frame.state().get( 'selection' ).first().toJSON().url ) );
		frame.open();
	};
	return (
		<div className="ogs-field ogs-logo">
			<span className="ogs-legend">{ __( 'Email logo', 'opengunstore' ) }</span>
			{ value && <img src={ value } alt="" /> }
			<div className="ogs-buttons">
				{ media && <Button variant="secondary" onClick={ open }>{ value ? __( 'Replace', 'opengunstore' ) : __( 'Choose logo', 'opengunstore' ) }</Button> }
				{ value && <Button variant="tertiary" onClick={ () => onChange( '' ) }>{ __( 'Remove', 'opengunstore' ) }</Button> }
			</div>
		</div>
	);
}

function TestButton( { target, result, onTest, busy } ) {
	return (
		<>
			<Button variant="secondary" isBusy={ busy } disabled={ busy } onClick={ () => onTest( target ) }>
				{ __( 'Test', 'opengunstore' ) }
			</Button>
			{ result && (
				<Notice status={ result.ok ? 'success' : 'error' } isDismissible={ false } className="ogs-inline-notice">
					{ result.message }
				</Notice>
			) }
		</>
	);
}

export default function Settings() {
	const [ server, setServer ] = useState( null );
	const [ initial, setInitial ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ tests, setTests ] = useState( {} );
	const [ testing, setTesting ] = useState( '' );
	const [ confirmDisconnect, setConfirmDisconnect ] = useState( false );
	const [ pickupMemo, setPickupMemo ] = useState( '' );
	const [ pickupOpen, setPickupOpen ] = useState( null );
	const { notify, view } = useSnackbars();

	const adopt = ( r ) => {
		setServer( r );
		const d = buildDraft( r.values );
		setInitial( d );
		return d;
	};

	useEffect( () => {
		api.get( '/settings' ).then( ( r ) => setDraft( adopt( r ) ), ( e ) => setLoadError( errorMessage( e ) ) );
	}, [] );

	const dirty = initial && draft ? dirtyKeys( initial, draft ) : [];

	useEffect( () => {
		if ( ! dirty.length ) {
			return undefined;
		}
		const warn = ( e ) => {
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty.length ] );

	if ( loadError ) {
		return <Notice status="error" isDismissible={ false }>{ loadError }</Notice>;
	}
	if ( ! draft ) {
		return <Spinner />;
	}

	const v = draft;
	const set = ( key, value ) => setDraft( ( d ) => ( { ...d, [ key ]: value } ) );
	const setIn = ( key, field, value ) => setDraft( ( d ) => ( { ...d, [ key ]: { ...d[ key ], [ field ]: value } } ) );
	const err = ( key ) => errors[ key ];

	const post = ( values ) => api.post( '/settings', { values } );

	const undo = ( before, sent ) => {
		const { values, complete } = undoValues( before, sent );
		if ( ! complete || ! Object.keys( values ).length ) {
			return [];
		}
		return [
			{
				label: __( 'Undo', 'opengunstore' ),
				onClick: () =>
					post( values ).then(
						( r ) => {
							const fresh = adopt( r );
							setDraft( ( d ) => applyUndone( d, fresh, Object.keys( values ) ) );
							notify( __( 'Change undone', 'opengunstore' ) );
						},
						( e ) => notify( errorMessage( e ) )
					),
			},
		];
	};

	const save = () => {
		const sent = changedValues( initial, draft );
		const before = initial;
		setSaving( true );
		setErrors( {} );
		post( sent )
			.then( ( r ) => {
				setDraft( adopt( r ) );
				notify( __( 'Settings saved', 'opengunstore' ), { actions: undo( before, sent ) } );
			} )
			.catch( ( e ) => {
				setErrors( ( e && e.data && e.data.errors ) || {} );
				notify( errorMessage( e ) );
			} )
			.finally( () => setSaving( false ) );
	};

	const discard = () => {
		setDraft( initial );
		setErrors( {} );
		setPickupOpen( null );
	};

	const test = ( target ) => {
		setTesting( target );
		api.post( `/test/${ target }` )
			.then( ( r ) => setTests( ( t ) => ( { ...t, [ target ]: r } ) ), ( e ) => setTests( ( t ) => ( { ...t, [ target ]: { ok: false, message: errorMessage( e ) } } ) ) )
			.finally( () => setTesting( '' ) );
	};

	const disconnect = () => {
		setConfirmDisconnect( false );
		post( { [ POS ]: null } ).then(
			( r ) => {
				const fresh = adopt( r );
				setDraft( ( d ) => applyUndone( d, fresh, [ POS ] ) );
				setTests( ( t ) => ( { ...t, pos: null } ) );
				notify( __( 'POS disconnected', 'opengunstore' ) );
			},
			( e ) => notify( errorMessage( e ) )
		);
	};

	// Pickup is on while a pickup FFL number is set; switching it off empties the number.
	const pickupOn = pickupOpen ?? v.ffl_core_in_store_pickup_license !== '';
	const togglePickup = ( on ) => {
		if ( on ) {
			if ( pickupMemo ) {
				set( 'ffl_core_in_store_pickup_license', pickupMemo );
			}
		} else {
			setPickupMemo( v.ffl_core_in_store_pickup_license );
			set( 'ffl_core_in_store_pickup_license', '' );
		}
		setPickupOpen( on );
	};

	const secrets = server.secrets;
	const posConnected = secrets[ POS ].api_key.set && secrets[ POS ].api_secret.set && initial[ POS ].base_url !== '';
	const posHost = ( () => {
		try {
			return new URL( initial[ POS ].base_url ).host;
		} catch ( e ) {
			return '';
		}
	} )();

	const tabs = {
		store: (
			<Card className="ogs-card">
				<CardBody className="ogs-fields">
					<Text label={ __( 'Store name', 'opengunstore' ) } value={ v.store.name } onChange={ ( x ) => setIn( 'store', 'name', x ) } error={ err( 'store' ) } />
					<Text label={ __( 'Legal name', 'opengunstore' ) } value={ v.store.legal_name } onChange={ ( x ) => setIn( 'store', 'legal_name', x ) } />
					<Text label={ __( 'Phone', 'opengunstore' ) } type="tel" value={ v.store.phone } onChange={ ( x ) => setIn( 'store', 'phone', x ) } />
					<Text label={ __( 'Public email', 'opengunstore' ) } type="email" value={ v.store.email } onChange={ ( x ) => setIn( 'store', 'email', x ) } />
					<Text label={ __( 'Product page notice', 'opengunstore' ) } value={ v.ffl_core_product_notice } onChange={ ( x ) => set( 'ffl_core_product_notice', x ) } error={ err( 'ffl_core_product_notice' ) } />
				</CardBody>
			</Card>
		),
		checkout: (
			<Card className="ogs-card">
				<CardBody className="ogs-fields">
					<Toggle label={ __( 'In-store pickup', 'opengunstore' ) } checked={ pickupOn } onChange={ togglePickup } />
					{ pickupOn && (
						<Text
							label={ __( 'Pickup FFL number', 'opengunstore' ) }
							placeholder="1-23-456-78-9A-12345"
							value={ v.ffl_core_in_store_pickup_license }
							onChange={ ( x ) => set( 'ffl_core_in_store_pickup_license', x ) }
							error={ err( 'ffl_core_in_store_pickup_license' ) }
						/>
					) }
					<MixedCartChoice value={ v.ffl_core_shipping_override_mode } onChange={ ( x ) => set( 'ffl_core_shipping_override_mode', x ) } />
					<Toggle label={ __( 'C&R (Type 03) transfers', 'opengunstore' ) } checked={ v.ffl_core_cr_transfer_enabled } onChange={ ( x ) => set( 'ffl_core_cr_transfer_enabled', x ) } />
					{ v.ffl_core_cr_transfer_enabled && <p className="ogs-note">{ __( 'Check the license copy before the firearm ships.', 'opengunstore' ) }</p> }
					<Toggle label={ __( 'Shipping price includes sales tax', 'opengunstore' ) } checked={ v.ffl_core_shipping_includes_tax } onChange={ ( x ) => set( 'ffl_core_shipping_includes_tax', x ) } />
					<Text label={ __( 'Cart add-on product IDs', 'opengunstore' ) } placeholder="1234, 5678" value={ v.ffl_core_cart_addon_product_ids } onChange={ ( x ) => set( 'ffl_core_cart_addon_product_ids', x ) } />
				</CardBody>
			</Card>
		),
		compliance: server.available.sell ? (
			<Card className="ogs-card">
				<CardHeader><h2>{ __( 'We Buy Guns form', 'opengunstore' ) }</h2></CardHeader>
				<CardBody className="ogs-fields">
					<Text label={ __( 'Notification email', 'opengunstore' ) } value={ v.ffl_core_sell_notify_email } onChange={ ( x ) => set( 'ffl_core_sell_notify_email', x ) } error={ err( 'ffl_core_sell_notify_email' ) } />
					<Text label={ __( 'Keep customer photos (days, 0 = forever)', 'opengunstore' ) } type="number" min="0" step="1" value={ String( v.ffl_core_sell_retention_days ) } onChange={ ( x ) => set( 'ffl_core_sell_retention_days', x === '' ? 0 : Number( x ) ) } error={ err( 'ffl_core_sell_retention_days' ) } />
				</CardBody>
			</Card>
		) : (
			<Card className="ogs-card">
				<CardBody>
					<p>{ __( 'The We Buy Guns form is off.', 'opengunstore' ) }</p>
					<Button variant="link" href={ boot.urls.features }>{ __( 'Features', 'opengunstore' ) }</Button>
				</CardBody>
			</Card>
		),
		emails: (
			<>
				<Card className="ogs-card">
					<CardHeader><h2>{ __( 'Sender', 'opengunstore' ) }</h2></CardHeader>
					<CardBody className="ogs-fields">
						<Text label={ __( 'From address', 'opengunstore' ) } type="email" value={ v[ BRAND ].from } onChange={ ( x ) => setIn( BRAND, 'from', x ) } error={ err( BRAND ) } />
						<Text label={ __( 'Reply-to address', 'opengunstore' ) } type="email" value={ v[ BRAND ].reply_to } onChange={ ( x ) => setIn( BRAND, 'reply_to', x ) } />
						<LogoPicker value={ v[ BRAND ].logo } onChange={ ( x ) => setIn( BRAND, 'logo', x ) } />
						<Text label={ __( 'Mailing address', 'opengunstore' ) } value={ v[ BRAND ].address } onChange={ ( x ) => setIn( BRAND, 'address', x ) } />
						<Text label={ __( 'Google review link', 'opengunstore' ) } type="url" value={ v[ BRAND ].review_url } onChange={ ( x ) => setIn( BRAND, 'review_url', x ) } />
						<Text label={ __( 'Tagline', 'opengunstore' ) } value={ v[ BRAND ].tagline } onChange={ ( x ) => setIn( BRAND, 'tagline', x ) } />
					</CardBody>
				</Card>
				{ server.available.coupon && (
					<Card className="ogs-card">
						<CardHeader><h2>{ __( 'New subscriber coupon', 'opengunstore' ) }</h2></CardHeader>
						<CardBody className="ogs-fields">
							<Toggle label={ __( 'Email first-time subscribers a single-use code', 'opengunstore' ) } checked={ v.ffl_core_signup_coupon_enabled } onChange={ ( x ) => set( 'ffl_core_signup_coupon_enabled', x ) } />
							{ v.ffl_core_signup_coupon_enabled && (
								<div className="ogs-row">
									<Text label={ __( 'Amount ($)', 'opengunstore' ) } type="number" min="0" step="0.01" value={ String( v[ TERMS ].amount ) } onChange={ ( x ) => setIn( TERMS, 'amount', x === '' ? 0 : Number( x ) ) } error={ err( TERMS ) } />
									<Text label={ __( 'Minimum order ($)', 'opengunstore' ) } type="number" min="0" step="0.01" value={ String( v[ TERMS ].minimum ) } onChange={ ( x ) => setIn( TERMS, 'minimum', x === '' ? 0 : Number( x ) ) } />
									<Text label={ __( 'Days valid', 'opengunstore' ) } type="number" min="1" step="1" value={ String( v[ TERMS ].days ) } onChange={ ( x ) => setIn( TERMS, 'days', x === '' ? 1 : Number( x ) ) } />
								</div>
							) }
						</CardBody>
					</Card>
				) }
				{ 'ffl_core_pos_sends_welcome' in v && (
					<Card className="ogs-card">
						<CardHeader><h2>{ __( 'Sent by the POS', 'opengunstore' ) }</h2></CardHeader>
						<CardBody className="ogs-fields">
							<Toggle label={ __( 'Welcome email', 'opengunstore' ) } checked={ v.ffl_core_pos_sends_welcome } onChange={ ( x ) => set( 'ffl_core_pos_sends_welcome', x ) } />
							<Toggle label={ __( 'New arrivals email', 'opengunstore' ) } checked={ v.ffl_core_pos_sends_new_arrivals } onChange={ ( x ) => set( 'ffl_core_pos_sends_new_arrivals', x ) } />
						</CardBody>
					</Card>
				) }
				<Card className="ogs-card ogs-panels">
					<CardHeader><h2>{ __( 'Email text', 'opengunstore' ) }</h2></CardHeader>
					{ err( COPY ) && <CardBody><p className="ogs-field-error">{ err( COPY ) }</p></CardBody> }
					{ copyGroups().map( ( [ title, fields ] ) => (
						<PanelBody key={ title } title={ title } initialOpen={ false }>
							<div className="ogs-fields">
								{ fields.map( ( [ key, label ] ) => (
									<Textarea key={ key } label={ label } value={ v[ COPY ][ key ] } onChange={ ( x ) => setIn( COPY, key, x ) } />
								) ) }
							</div>
						</PanelBody>
					) ) }
				</Card>
			</>
		),
		connection: (
			<>
				<Card className="ogs-card">
					<CardHeader>
						<h2>{ __( 'POS', 'opengunstore' ) }</h2>
						{ posConnected ? <Pill tone="success">{ __( 'Connected', 'opengunstore' ) }</Pill> : <Pill>{ __( 'Not connected', 'opengunstore' ) }</Pill> }
					</CardHeader>
					<CardBody>
						{ posConnected && <p className="ogs-strong">{ posHost }</p> }
						{ ! server.canCredentials && <p>{ __( 'Only an administrator can change the connection.', 'opengunstore' ) }</p> }
						{ server.canCredentials && (
							<div className="ogs-buttons">
								<Button variant="secondary" href={ boot.urls.posConnect } target="_blank" rel="noreferrer">
									{ posConnected ? __( 'Reconnect', 'opengunstore' ) : __( 'Connect', 'opengunstore' ) }
								</Button>
								{ posConnected && <TestButton target="pos" result={ tests.pos } onTest={ test } busy={ testing === 'pos' } /> }
								{ posConnected && (
									<Button variant="tertiary" isDestructive onClick={ () => setConfirmDisconnect( true ) }>
										{ __( 'Disconnect', 'opengunstore' ) }
									</Button>
								) }
							</div>
						) }
					</CardBody>
					{ server.canCredentials && (
						<PanelBody title={ __( 'Enter keys manually', 'opengunstore' ) } initialOpen={ false }>
							<div className="ogs-fields">
								<Text label={ __( 'POS base URL', 'opengunstore' ) } type="url" placeholder="https://pos.example.com" value={ v[ POS ].base_url } onChange={ ( x ) => setIn( POS, 'base_url', x ) } error={ err( POS ) } />
								<Secret label={ __( 'API key', 'opengunstore' ) } set={ secrets[ POS ].api_key.set } last4={ secrets[ POS ].api_key.last4 } value={ v[ POS ].api_key } onChange={ ( x ) => setIn( POS, 'api_key', x ) } />
								<Secret label={ __( 'API secret', 'opengunstore' ) } set={ secrets[ POS ].api_secret.set } value={ v[ POS ].api_secret } onChange={ ( x ) => setIn( POS, 'api_secret', x ) } />
								<Secret label={ __( 'Status webhook secret', 'opengunstore' ) } set={ secrets[ POS ].webhook_secret.set } value={ v[ POS ].webhook_secret ?? '' } onChange={ ( x ) => setIn( POS, 'webhook_secret', x ) } />
								{ secrets[ POS ].webhook_secret.set && (
									<CheckboxControl
										__nextHasNoMarginBottom
										label={ __( 'Clear the webhook secret', 'opengunstore' ) }
										checked={ v[ POS ].webhook_secret === null }
										onChange={ ( on ) => setIn( POS, 'webhook_secret', on ? null : '' ) }
									/>
								) }
							</div>
						</PanelBody>
					) }
				</Card>
				<Card className="ogs-card">
					<CardHeader>
						<h2>{ __( 'FFL data service', 'opengunstore' ) }</h2>
						{ secrets.ffl_core_api_hmac_secret && secrets.ffl_core_api_hmac_secret.set && initial.ffl_core_api_endpoint && initial.ffl_core_api_client_id
							? <Pill tone="success">{ __( 'Configured', 'opengunstore' ) }</Pill>
							: <Pill>{ __( 'Not configured', 'opengunstore' ) }</Pill> }
					</CardHeader>
					{ server.canCredentials && (
						<CardBody className="ogs-fields">
							<Text label={ __( 'Endpoint URL', 'opengunstore' ) } type="url" value={ v.ffl_core_api_endpoint } onChange={ ( x ) => set( 'ffl_core_api_endpoint', x ) } error={ err( 'ffl_core_api_endpoint' ) } />
							<Text label={ __( 'Client ID', 'opengunstore' ) } value={ v.ffl_core_api_client_id } onChange={ ( x ) => set( 'ffl_core_api_client_id', x ) } error={ err( 'ffl_core_api_client_id' ) } />
							<Secret label={ __( 'API key', 'opengunstore' ) } set={ secrets.ffl_core_api_hmac_secret.set } value={ v.ffl_core_api_hmac_secret } onChange={ ( x ) => set( 'ffl_core_api_hmac_secret', x ) } error={ err( 'ffl_core_api_hmac_secret' ) } />
							<div className="ogs-buttons">
								<TestButton target="data-service" result={ tests[ 'data-service' ] } onTest={ test } busy={ testing === 'data-service' } />
							</div>
						</CardBody>
					) }
				</Card>
			</>
		),
	};

	const tabList = [
		{ name: 'store', title: __( 'Store', 'opengunstore' ) },
		{ name: 'checkout', title: __( 'Checkout', 'opengunstore' ) },
		{ name: 'compliance', title: __( 'Compliance', 'opengunstore' ) },
		{ name: 'emails', title: __( 'Emails', 'opengunstore' ) },
		{ name: 'connection', title: __( 'Connection', 'opengunstore' ) },
	];
	const firstTab = tabList.some( ( t ) => t.name === boot.tab ) ? boot.tab : 'store';
	const remember = ( name ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'tab', name );
		window.history.replaceState( null, '', url );
	};

	return (
		<>
			<h1 className="ogs-title">{ __( 'Settings', 'opengunstore' ) }</h1>
			<TabPanel className="ogs-tabs" tabs={ tabList } initialTabName={ firstTab } onSelect={ remember }>
				{ ( tab ) => <div className="ogs-tab">{ tabs[ tab.name ] }</div> }
			</TabPanel>
			{ dirty.length > 0 && (
				<div className="ogs-savebar" role="region" aria-label={ __( 'Unsaved changes', 'opengunstore' ) }>
					<Button variant="tertiary" onClick={ discard } disabled={ saving }>{ __( 'Discard', 'opengunstore' ) }</Button>
					<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving }>{ __( 'Save', 'opengunstore' ) }</Button>
				</div>
			) }
			{ confirmDisconnect && (
				<Modal title={ __( 'Disconnect the POS?', 'opengunstore' ) } onRequestClose={ () => setConfirmDisconnect( false ) } size="small">
					<p>{ __( 'Drop-ship, MAP pricing and POS sync stop until the POS connects again.', 'opengunstore' ) }</p>
					<div className="ogs-buttons ogs-buttons--end">
						<Button variant="tertiary" onClick={ () => setConfirmDisconnect( false ) }>{ __( 'Cancel', 'opengunstore' ) }</Button>
						<Button variant="primary" isDestructive onClick={ disconnect }>{ __( 'Disconnect', 'opengunstore' ) }</Button>
					</div>
				</Modal>
			) }
			{ view }
		</>
	);
}
