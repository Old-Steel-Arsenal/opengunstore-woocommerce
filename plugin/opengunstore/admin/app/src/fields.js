/**
 * Form controls with the server's error, if any, in red under the field.
 * No help text: the label and the grouping carry the meaning.
 */
import { __ } from '@wordpress/i18n';
import { TextControl, TextareaControl, ToggleControl } from '@wordpress/components';

const FieldError = ( { error } ) => ( error ? <p className="ogs-field-error" role="alert">{ error }</p> : null );

export function Text( { label, value, onChange, error, ...rest } ) {
	return (
		<div className={ `ogs-field${ error ? ' has-error' : '' }` }>
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ label } value={ value ?? '' } onChange={ onChange } { ...rest } />
			<FieldError error={ error } />
		</div>
	);
}

export function Textarea( { label, value, onChange, error, rows = 2 } ) {
	return (
		<div className={ `ogs-field${ error ? ' has-error' : '' }` }>
			<TextareaControl __nextHasNoMarginBottom label={ label } value={ value ?? '' } onChange={ onChange } rows={ rows } />
			<FieldError error={ error } />
		</div>
	);
}

export function Toggle( { label, checked, onChange, error, disabled } ) {
	return (
		<div className={ `ogs-field${ error ? ' has-error' : '' }` }>
			<ToggleControl __nextHasNoMarginBottom label={ label } checked={ !! checked } onChange={ onChange } disabled={ disabled } />
			<FieldError error={ error } />
		</div>
	);
}

/** A write-only secret: blank keeps the stored one. The placeholder says whether one is stored. */
export function Secret( { label, set, last4 = '', value, onChange, error } ) {
	let placeholder = __( 'Not set', 'opengunstore' );
	if ( set ) {
		placeholder = last4 ? `${ __( 'Stored', 'opengunstore' ) } · ••••${ last4 }` : __( 'Stored', 'opengunstore' );
	}
	return <Text label={ label } type="password" autoComplete="new-password" placeholder={ placeholder } value={ value } onChange={ onChange } error={ error } />;
}

/** Where a mixed cart ships: two cards, one choice. */
export function MixedCartChoice( { value, onChange } ) {
	const choices = [
		[ 'ffl_only', __( "Customer's address", 'opengunstore' ), __( 'Firearms go to the dealer, everything else ships home.', 'opengunstore' ) ],
		[ 'always', __( 'The dealer', 'opengunstore' ), __( 'The whole order ships to the dealer.', 'opengunstore' ) ],
	];
	return (
		<fieldset className="ogs-field">
			<legend className="ogs-legend">{ __( 'Mixed cart ships to', 'opengunstore' ) }</legend>
			<div className="ogs-choices" role="radiogroup" aria-label={ __( 'Mixed cart ships to', 'opengunstore' ) }>
				{ choices.map( ( [ id, title, line ] ) => (
					<button key={ id } type="button" role="radio" aria-checked={ value === id } className={ `ogs-choice${ value === id ? ' is-selected' : '' }` } onClick={ () => onChange( id ) }>
						<span className="ogs-choice__title">{ title }</span>
						<span className="ogs-choice__line">{ line }</span>
					</button>
				) ) }
			</div>
		</fieldset>
	);
}
