import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Card, CardBody, CardHeader, Notice, Spinner } from '@wordpress/components';
import { api, boot, errorMessage, Pill } from './ui';
import { attentionRows, listTone } from './form-state.mjs';
import Onboarding from './onboarding';

const monthLabel = ( month ) => {
	const [ y, m ] = ( month || '' ).split( '-' ).map( Number );
	return y && m ? new Date( Date.UTC( y, m - 1, 1 ) ).toLocaleDateString( undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' } ) : '';
};

/** The FFL list upload: the existing admin-post form, started from a button. */
function UploadList( { imported } ) {
	const form = useRef();
	const file = useRef();
	return (
		<form ref={ form } method="post" action={ boot.urls.adminPost } encType="multipart/form-data">
			<input type="hidden" name="action" value={ boot.upload.action } />
			<input type="hidden" name="_wpnonce" value={ boot.upload.nonce } />
			<input ref={ file } type="file" name="ffl_list" accept=".csv,text/csv" hidden onChange={ () => form.current.submit() } />
			<Button variant="secondary" onClick={ () => file.current.click() }>
				{ imported ? __( 'Upload newer list', 'opengunstore' ) : __( 'Upload list', 'opengunstore' ) }
			</Button>
		</form>
	);
}

function PosCard( { pos } ) {
	return (
		<Card className="ogs-card">
			<CardHeader><h2>{ __( 'POS', 'opengunstore' ) }</h2></CardHeader>
			<CardBody>
				<p>
					{ pos.connected
						? <Pill tone="success">{ __( 'Connected', 'opengunstore' ) }</Pill>
						: <Pill>{ __( 'Not connected', 'opengunstore' ) }</Pill> }
				</p>
				{ pos.connected && <p className="ogs-strong">{ pos.host }</p> }
				<Button variant="link" href={ `${ boot.urls.settings }&tab=connection` }>
					{ pos.connected ? __( 'Connection', 'opengunstore' ) : __( 'Connect', 'opengunstore' ) }
				</Button>
			</CardBody>
		</Card>
	);
}

/** The data service's copy of the ATF listing: the one checkout searches first. */
function ServiceList( { service } ) {
	if ( ! service.reachable ) {
		return <p><Pill tone="error">{ __( 'Data service did not answer', 'opengunstore' ) }</Pill></p>;
	}
	return (
		<>
			<p className="ogs-strong">
				{ sprintf(
					/* translators: %s: number of licenses */
					__( 'Data service · %s licenses', 'opengunstore' ),
					service.rows.toLocaleString()
				) }
			</p>
			{ service.ageDays === null && (
				<p><Pill tone="error">{ __( 'Never updated', 'opengunstore' ) }</Pill></p>
			) }
			{ service.ageDays !== null && (
				<p>
					<Pill tone={ service.tone }>
						{ 0 === service.ageDays
							? __( 'Updated today', 'opengunstore' )
							: sprintf(
								/* translators: %d: days since the data service last imported the ATF listing */
								_n( 'Updated %d day ago', 'Updated %d days ago', service.ageDays, 'opengunstore' ),
								service.ageDays
							) }
					</Pill>
				</p>
			) }
		</>
	);
}

function ListCard( { list } ) {
	const imported = list.rows > 0;
	if ( list.service ) {
		return (
			<Card className="ogs-card">
				<CardHeader><h2>{ __( 'FFL list', 'opengunstore' ) }</h2></CardHeader>
				<CardBody>
					<ServiceList service={ list.service } />
					{ imported && (
						<p>
							{ sprintf(
								/* translators: %s: month of the ATF listing kept on this site */
								__( 'Backup list: %s', 'opengunstore' ),
								monthLabel( list.month )
							) }
						</p>
					) }
					{ list.fallbackAt > 0 && (
						<p>
							{ sprintf(
								/* translators: %s: date and time */
								__( 'Checkout used the backup list on %s: the data service did not answer.', 'opengunstore' ),
								new Date( list.fallbackAt * 1000 ).toLocaleString()
							) }
						</p>
					) }
					<UploadList imported={ imported } />
				</CardBody>
			</Card>
		);
	}
	return (
		<Card className="ogs-card">
			<CardHeader><h2>{ __( 'FFL list', 'opengunstore' ) }</h2></CardHeader>
			<CardBody>
				{ imported && (
					<>
						<p className="ogs-strong">
							{ sprintf(
								/* translators: 1: month of the ATF listing, 2: number of licenses */
								__( '%1$s · %2$s licenses', 'opengunstore' ),
								monthLabel( list.month ),
								list.rows.toLocaleString()
							) }
						</p>
						{ list.ageDays !== null && (
							<p>
								<Pill tone={ listTone( list.ageDays ) }>
									{ sprintf(
										/* translators: %d: days since the listing month began */
										_n( '%d day old', '%d days old', list.ageDays, 'opengunstore' ),
										list.ageDays
									) }
								</Pill>
							</p>
						) }
					</>
				) }
				{ ! imported && (
					<p>
						<Pill tone={ list.failed ? 'error' : 'neutral' }>
							{ list.failed
								? sprintf(
									/* translators: %s: why the import failed */
									__( 'Import failed: %s', 'opengunstore' ),
									list.failed
								)
								: __( 'Not imported yet', 'opengunstore' ) }
						</Pill>
					</p>
				) }
				{ list.fallbackAt > 0 && (
					<p>
						{ sprintf(
							/* translators: %s: date and time */
							__( 'Checkout used this list on %s: the data service did not answer.', 'opengunstore' ),
							new Date( list.fallbackAt * 1000 ).toLocaleString()
						) }
					</p>
				) }
				<UploadList imported={ imported } />
			</CardBody>
		</Card>
	);
}

function CheckoutCard( { checkout } ) {
	const row = ( label, on ) => (
		<li>
			<span>{ label }</span>
			{ on ? <Pill tone="success">{ __( 'On', 'opengunstore' ) }</Pill> : <Pill>{ __( 'Off', 'opengunstore' ) }</Pill> }
		</li>
	);
	return (
		<Card className="ogs-card">
			<CardHeader><h2>{ __( 'Checkout', 'opengunstore' ) }</h2></CardHeader>
			<CardBody>
				<ul className="ogs-rows">
					{ row( __( 'Dealer search', 'opengunstore' ), checkout.selector ) }
					{ row( __( 'In-store pickup', 'opengunstore' ), checkout.pickup ) }
					{ row( __( 'C&R transfers', 'opengunstore' ), checkout.cr ) }
				</ul>
				<Button variant="link" href={ `${ boot.urls.settings }&tab=checkout` }>
					{ __( 'Checkout settings', 'opengunstore' ) }
				</Button>
			</CardBody>
		</Card>
	);
}

function Attention( { attention } ) {
	const rows = attentionRows( attention );
	const label = {
		/* translators: %d: number of orders */
		no_ffl: ( n ) => sprintf( _n( '%d order needs a dealer', '%d orders need a dealer', n, 'opengunstore' ), n ),
		/* translators: %d: number of orders */
		serials: ( n ) => sprintf( _n( '%d completed order is missing serial numbers', '%d completed orders are missing serial numbers', n, 'opengunstore' ), n ),
		/* translators: %d: number of orders */
		copy: ( n ) => sprintf( _n( '%d order has no signed FFL copy', '%d orders have no signed FFL copy', n, 'opengunstore' ), n ),
	};
	return (
		<Card className="ogs-card">
			<CardHeader><h2>{ __( 'Needs attention', 'opengunstore' ) }</h2></CardHeader>
			<CardBody>
				{ rows.length === 0 && <p>{ __( 'Nothing needs attention', 'opengunstore' ) }</p> }
				{ rows.length > 0 && (
					<ul className="ogs-rows">
						{ rows.map( ( r ) => (
							<li key={ r.kind }>
								<span><Pill tone="warning">{ label[ r.kind ]( r.count ) }</Pill></span>
								<Button variant="link" href={ r.url }>{ __( 'View', 'opengunstore' ) }</Button>
							</li>
						) ) }
					</ul>
				) }
			</CardBody>
		</Card>
	);
}

export default function Home() {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = () => api.get( '/status' ).then( setStatus, ( e ) => setError( errorMessage( e ) ) );
	useEffect( () => {
		load();
	}, [] );

	return (
		<>
			<h1 className="ogs-title">{ __( 'Home', 'opengunstore' ) }</h1>
			{ boot.upload.result === 'ok' && <Notice status="success" isDismissible={ false }>{ __( 'FFL list updated.', 'opengunstore' ) }</Notice> }
			{ boot.upload.result === 'error' && <Notice status="error" isDismissible={ false }>{ boot.upload.error || __( 'The file did not upload.', 'opengunstore' ) }</Notice> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! status && ! error && <Spinner /> }
			{ status && status.onboarding && <Onboarding list={ status.list } onDone={ load } /> }
			{ status && ! status.onboarding && (
				<>
					<div className="ogs-grid">
						<PosCard pos={ status.pos } />
						<ListCard list={ status.list } />
						<CheckoutCard checkout={ status.checkout } />
					</div>
					<Attention attention={ status.attention } />
				</>
			) }
		</>
	);
}
