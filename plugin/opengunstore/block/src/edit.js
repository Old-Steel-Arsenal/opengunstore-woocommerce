import { useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

export default function Edit() {
	const blockProps = useBlockProps( { className: 'ffl-core-block-placeholder' } );
	return (
		<div { ...blockProps }>
			<div style={ { border: '1px dashed #aaa', padding: '12px', background: '#fafafa' } }>
				<strong>{ __( 'FFL Dealer Selector', 'opengunstore' ) }</strong>
				<p style={ { margin: '4px 0 0 0', fontSize: '13px', color: '#666' } }>
					{ __( 'At checkout, shoppers will see a ZIP-based search for nearby FFL dealers.', 'opengunstore' ) }
				</p>
			</div>
		</div>
	);
}
