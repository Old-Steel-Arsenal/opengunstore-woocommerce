import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Optional document upload for the checkout FFL step, behind a link: the
 * file field only appears once the shopper asks for it.
 *
 * The props exist so the C&R mode can label its upload for what it actually is
 * (a copy of the collector's own license) and file it under its own doc type,
 * without a second copy of this component. The dealer and pickup modes use
 * the defaults.
 *
 * The server needs NO change to accept a new docType: handle_upload_doc()
 * sanitize_key()s whatever slug arrives and DocumentStorage::store_upload()
 * uses it as the filename prefix — so `cr_license` lands as
 * `cr_license_<uuid>.pdf` and shows up in the order screen's Customer
 * Documents card on its own.
 *
 * @param {Object} props
 * @param {string} [props.docType] Slug stored with the file (a–z, 0–9, _).
 * @param {string} [props.label]   Link text.
 */
export default function DocumentUpload( { docType = 'other', label } = {} ) {
	const cfg = window.fflCoreBlockConfig || {};
	const [ open, setOpen ] = useState( false );
	const [ uploaded, setUploaded ] = useState( [] );
	const [ uploading, setUploading ] = useState( false );
	const [ error, setError ] = useState( '' );

	async function upload( file ) {
		if ( ! file ) {
			return;
		}
		setError( '' );
		setUploading( true );
		const fd = new FormData();
		fd.append( 'action', 'ffl_core_upload_document' );
		fd.append( '_nonce', cfg.nonce || '' );
		fd.append( 'doc_type', docType );
		fd.append( 'file', file );
		try {
			const res = await fetch( cfg.ajaxUrl, {
				method: 'POST',
				body: fd,
				credentials: 'same-origin',
			} );
			const j = await res.json();
			if ( ! j.success ) {
				throw new Error(
					( j.data && j.data.message ) || 'Upload failed'
				);
			}
			setUploaded( ( prev ) => prev.concat( [ j.data ] ) );
		} catch ( e ) {
			setError( String( e.message || e ) );
		} finally {
			setUploading( false );
		}
	}

	const text = label || __( 'Upload a document (optional)', 'opengunstore' );

	if ( ! open ) {
		return (
			<div className="ffl-core-documents ogs-upload">
				<button
					type="button"
					className="ogs-link"
					aria-expanded="false"
					onClick={ () => setOpen( true ) }
				>
					{ text }
				</button>
			</div>
		);
	}

	return (
		<div className="ffl-core-documents ogs-upload is-open">
			<label className="ogs-field">
				<span>{ text }</span>
				<input
					type="file"
					accept="application/pdf,image/jpeg,image/png"
					disabled={ uploading }
					onChange={ ( e ) =>
						upload( e.target.files && e.target.files[ 0 ] )
					}
				/>
			</label>
			<div className="ogs-status" role="status" aria-live="polite">
				{ uploading && __( 'Uploading…', 'opengunstore' ) }
			</div>
			{ uploaded.length > 0 && (
				<ul className="ogs-upload__list">
					{ uploaded.map( ( u, i ) => (
						<li key={ i }>{ '✓ ' + u.filename }</li>
					) ) }
				</ul>
			) }
			<p className="ogs-muted">
				{ __( 'PDF, JPG, or PNG.', 'opengunstore' ) }
			</p>
			{ error && (
				<p className="ogs-status ogs-status--error" role="alert">
					{ error }
				</p>
			) }
		</div>
	);
}
