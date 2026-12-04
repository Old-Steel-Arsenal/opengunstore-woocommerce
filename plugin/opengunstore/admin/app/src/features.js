/**
 * Features: every module as a card with a switch that saves at once, with Undo.
 */
import { __ } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import { Button, Card, CardBody, Notice, Spinner, ToggleControl } from '@wordpress/components';
import { api, errorMessage, Pill, useSnackbars } from './ui';

function FeatureCard( { card, core, busy, onToggle } ) {
	return (
		<Card className={ `ogs-card ogs-feature${ card.blocked ? ' is-blocked' : '' }` }>
			<CardBody>
				<div className="ogs-feature__head">
					<h3>{ card.name }</h3>
					{ core ? (
						<Pill tone="success">{ __( 'Always on', 'opengunstore' ) }</Pill>
					) : (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ <span className="screen-reader-text">{ card.name }</span> }
							checked={ card.on && ! card.blocked }
							disabled={ !! card.blocked || busy }
							onChange={ ( on ) => onToggle( card, on ) }
						/>
					) }
				</div>
				<p className="ogs-feature__line">{ card.description }</p>
				{ card.blocked && <p className="ogs-feature__blocked">{ card.blocked }</p> }
				{ card.configure && ( core || card.on ) && (
					<Button variant="link" href={ card.configure }>{ __( 'Configure', 'opengunstore' ) }</Button>
				) }
			</CardBody>
		</Card>
	);
}

export default function Features() {
	const [ groups, setGroups ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const { notify, view } = useSnackbars();

	useEffect( () => {
		api.get( '/modules' ).then( ( r ) => setGroups( r.groups ), ( e ) => setError( errorMessage( e ) ) );
	}, [] );

	const toggle = ( card, on, undo = true ) => {
		setBusy( card.id );
		return api
			.post( '/modules', { id: card.id, on } )
			.then( ( r ) => {
				setGroups( r.groups );
				const text = on ? __( 'Turned on', 'opengunstore' ) : __( 'Turned off', 'opengunstore' );
				notify( `${ card.name } · ${ text }`, undo ? { actions: [ { label: __( 'Undo', 'opengunstore' ), onClick: () => toggle( card, ! on, false ) } ] } : {} );
			} )
			.catch( ( e ) => notify( errorMessage( e ) ) )
			.finally( () => setBusy( '' ) );
	};

	return (
		<>
			<h1 className="ogs-title">{ __( 'Features', 'opengunstore' ) }</h1>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! groups && ! error && <Spinner /> }
			{ groups &&
				groups.map( ( group ) => (
					<section key={ group.id } className="ogs-section">
						<h2>{ group.title }</h2>
						<div className="ogs-grid">
							{ group.core.map( ( card ) => <FeatureCard key={ card.id } card={ card } core /> ) }
							{ group.modules.map( ( card ) => <FeatureCard key={ card.id } card={ card } busy={ busy === card.id } onToggle={ toggle } /> ) }
						</div>
					</section>
				) ) }
			{ view }
		</>
	);
}
