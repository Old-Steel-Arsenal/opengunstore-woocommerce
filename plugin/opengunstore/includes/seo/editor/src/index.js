/**
 * SEO — editor sidebar panel (PluginDocumentSettingPanel).
 *
 * Registers a "SEO" panel in the block editor document settings sidebar,
 * skinned with the "Gunmetal & Brass" design system (see editor.css).
 * Fields map to post-meta keys that are already registered with show_in_rest:
 *   _ffl_seo_title | _ffl_seo_description | _ffl_seo_focus_keyword | _ffl_seo_robots_noindex
 *
 * Live-score hits POST /wp-json/osa-seo/v1/analyze (debounced 600 ms) and
 * renders a ScoreRing + CheckList from the response.
 */

import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { useEntityProp } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { useState, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf, _n } from '@wordpress/i18n';
import './editor.css';

// ── Primitives ───────────────────────────────────────────────────────────────

function bandColor( score ) {
	if ( score === null || score === undefined ) {
		return 'var(--text-faint)';
	}
	return score >= 70 ? 'var(--green-500)' : score >= 40 ? 'var(--amber-500)' : 'var(--red-500)';
}

function ScoreRing( { score, size = 48, stroke = 5 } ) {
	const clamped = Math.max( 0, Math.min( 100, Math.round( score || 0 ) ) );
	const color = bandColor( score );
	const r = ( size - stroke ) / 2;
	const circ = 2 * Math.PI * r;
	const dash = ( clamped / 100 ) * circ;
	return (
		<span className="ffl-score-ring" style={ { width: size, height: size } }>
			<svg width={ size } height={ size }>
				<circle cx={ size / 2 } cy={ size / 2 } r={ r } fill="none" stroke="var(--ink-150)" strokeWidth={ stroke } />
				<circle
					cx={ size / 2 } cy={ size / 2 } r={ r } fill="none" stroke={ color } strokeWidth={ stroke }
					strokeLinecap="round" strokeDasharray={ `${ dash } ${ circ }` }
				/>
			</svg>
			<span className="ffl-score-ring__val">
				<span className="ffl-score-ring__num" style={ { fontSize: size * 0.34, color } }>
					{ score === null || score === undefined ? '–' : clamped }
				</span>
			</span>
		</span>
	);
}

function Glyph( { status } ) {
	const common = {
		width: 12, height: 12, viewBox: '0 0 24 24', fill: 'none',
		stroke: 'currentColor', strokeWidth: 3.2, strokeLinecap: 'round', strokeLinejoin: 'round',
	};
	if ( status === 'good' ) {
		return ( <svg { ...common }><path d="M20 6 9 17l-5-5" /></svg> );
	}
	if ( status === 'bad' ) {
		return ( <svg { ...common }><path d="M18 6 6 18" /><path d="m6 6 12 12" /></svg> );
	}
	return ( <svg { ...common }><path d="M5 12h14" /></svg> );
}

function CheckList( { checks } ) {
	if ( ! Array.isArray( checks ) || ! checks.length ) {
		return null;
	}
	return (
		<ul className="ffl-checklist">
			{ checks.map( ( c ) => {
				const status = c.status === 'good' || c.status === 'ok' ? 'good' : c.status === 'bad' ? 'bad' : 'warn';
				return (
					<li className="ffl-checklist__item" key={ c.id || c.label }>
						<span className={ `ffl-checklist__glyph ffl-checklist__glyph--${ status }` }>
							<Glyph status={ status } />
						</span>
						<span style={ { minWidth: 0 } }>
							<span className="ffl-checklist__label">{ c.label }</span>
							{ c.info ? <span className="ffl-checklist__info">{ c.info }</span> : null }
						</span>
					</li>
				);
			} ) }
		</ul>
	);
}

function SnippetPreview( { title, url, description, siteName } ) {
	const cleanUrl = String( url || '' ).replace( /^https?:\/\//, '' );
	const crumbs = cleanUrl.split( '/' ).filter( Boolean );
	const host = crumbs.shift() || cleanUrl;
	return (
		<div className="ffl-snippet">
			<div className="ffl-snippet__head">
				<span className="ffl-snippet__fav">{ ( siteName || 'O' ).charAt( 0 ) }</span>
				<div className="ffl-snippet__site">
					<div className="ffl-snippet__name">{ siteName }</div>
					<div className="ffl-snippet__url">{ host }{ crumbs.length ? ' › ' + crumbs.join( ' › ' ) : '' }</div>
				</div>
			</div>
			<div className="ffl-snippet__title">{ title || __( 'Untitled', 'opengunstore' ) }</div>
			<div className="ffl-snippet__desc">{ description || __( 'No meta description set.', 'opengunstore' ) }</div>
		</div>
	);
}

function Field( { label, value, onChange, maxLength = null, mono = false, multiline = false, rows = 3, placeholder = '' } ) {
	const len = ( value || '' ).length;
	let countCls = '';
	if ( maxLength !== null ) {
		countCls = len > maxLength ? 'is-over' : len > maxLength * 0.9 ? 'is-warn' : '';
	}
	return (
		<div className="ffl-field">
			<label className="ffl-field__label">{ label }</label>
			{ multiline ? (
				<textarea
					className={ `ffl-textarea${ mono ? ' is-mono' : '' }` }
					rows={ rows } value={ value } placeholder={ placeholder }
					onChange={ ( e ) => onChange( e.target.value ) }
				/>
			) : (
				<div className="ffl-field__wrap">
					<input
						type="text" className={ `ffl-input${ mono ? ' is-mono' : '' }` }
						value={ value } placeholder={ placeholder }
						onChange={ ( e ) => onChange( e.target.value ) }
					/>
				</div>
			) }
			{ maxLength !== null ? (
				<div className="ffl-field__meta">
					<span className={ `ffl-field__count ${ countCls }` }>{ len }/{ maxLength }</span>
				</div>
			) : null }
		</div>
	);
}

// ── Main panel component ─────────────────────────────────────────────────────

function OsaSeoPanel() {
	const postType = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostType(),
		[]
	);

	const { postTitle, permalink, siteName } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			postTitle: editor.getEditedPostAttribute( 'title' ) ?? '',
			permalink: editor.getPermalink() ?? '',
			siteName: select( 'core' ).getSite?.()?.title ?? '',
		};
	}, [] );

	const [ meta, setMeta ] = useEntityProp( 'postType', postType, 'meta' );
	const [ score, setScore ] = useState( null );
	const [ checks, setChecks ] = useState( [] );

	const seoTitle = ( meta && meta._ffl_seo_title ) || '';
	const seoDescription = ( meta && meta._ffl_seo_description ) || '';
	const focusKeyword = ( meta && meta._ffl_seo_focus_keyword ) || '';
	const noindex = ( meta && meta._ffl_seo_robots_noindex ) === '1';

	// Live-score effect — debounced 600 ms. (Hook order is stable: declared
	// before the early return below.)
	useEffect( () => {
		if ( ! postType ) {
			return undefined;
		}
		let cancelled = false;
		const timer = setTimeout( async () => {
			try {
				const result = await apiFetch( {
					path: '/osa-seo/v1/analyze',
					method: 'POST',
					data: {
						title: seoTitle,
						description: seoDescription,
						focus_keyword: focusKeyword,
						content: '',
					},
				} );
				if ( ! cancelled ) {
					setScore( result.score ?? null );
					setChecks( result.checks ?? [] );
				}
			} catch ( _err ) {
				// Silently ignore (REST not available outside editor context).
			}
		}, 600 );
		return () => {
			cancelled = true;
			clearTimeout( timer );
		};
	}, [ postType, seoTitle, seoDescription, focusKeyword ] );

	if ( ! postType ) {
		return null;
	}

	function update( key, val ) {
		setMeta( { ...meta, [ key ]: val } );
	}

	const previewTitle = seoTitle || postTitle || __( '(no title)', 'opengunstore' );
	const previewDesc = seoDescription || __( '(no meta description)', 'opengunstore' );
	const failing = Array.isArray( checks ) ? checks.filter( ( c ) => c.status !== 'good' && c.status !== 'ok' ) : [];
	const summaryLabel = failing.length
		? sprintf(
			/* translators: %d: number of failing SEO checks. */
			_n( '%d improvement', '%d improvements', failing.length, 'opengunstore' ),
			failing.length
		)
		: __( 'All checks passing', 'opengunstore' );

	return (
		<PluginDocumentSettingPanel name="osa-seo" title={ __( 'SEO', 'opengunstore' ) }>
			<div className="ffl-seo-panel">

				<div className="ffl-seo-panel__summary">
					<ScoreRing score={ score } size={ 48 } stroke={ 5 } />
					<div>
						<div className="ffl-seo-panel__score" style={ { color: bandColor( score ) } }>
							{ score === null ? '—' : score }
						</div>
						<div className="ffl-eyebrow">{ summaryLabel }</div>
					</div>
				</div>

				<div>
					<div className="ffl-eyebrow" style={ { marginBottom: 8 } }>{ __( 'Search preview', 'opengunstore' ) }</div>
					<SnippetPreview title={ previewTitle } url={ permalink } description={ previewDesc } siteName={ siteName } />
				</div>

				<Field
					label={ __( 'SEO title', 'opengunstore' ) }
					value={ seoTitle }
					onChange={ ( val ) => update( '_ffl_seo_title', val ) }
					maxLength={ 60 }
				/>

				<Field
					label={ __( 'Meta description', 'opengunstore' ) }
					value={ seoDescription }
					onChange={ ( val ) => update( '_ffl_seo_description', val ) }
					maxLength={ 160 }
					multiline
					rows={ 3 }
				/>

				<Field
					label={ __( 'Focus keyword', 'opengunstore' ) }
					value={ focusKeyword }
					onChange={ ( val ) => update( '_ffl_seo_focus_keyword', val ) }
					mono
					placeholder={ __( 'primary phrase to rank for', 'opengunstore' ) }
				/>

				<div className="ffl-seo-panel__row">
					<div>
						<div className="ffl-seo-panel__row-title">{ __( 'Hide from search engines', 'opengunstore' ) }</div>
						<div className="ffl-seo-panel__row-sub">{ __( 'Adds a noindex robots tag', 'opengunstore' ) }</div>
					</div>
					<button
						type="button"
						role="switch"
						aria-checked={ noindex }
						aria-label={ __( 'Hide from search engines', 'opengunstore' ) }
						className={ `ffl-toggle${ noindex ? ' is-on' : '' }` }
						onClick={ () => update( '_ffl_seo_robots_noindex', noindex ? '' : '1' ) }
					>
						<span className="ffl-toggle__knob" />
					</button>
				</div>

				{ checks.length ? (
					<div>
						<div className="ffl-eyebrow" style={ { marginBottom: 4 } }>{ summaryLabel }</div>
						<CheckList checks={ checks } />
					</div>
				) : null }

			</div>
		</PluginDocumentSettingPanel>
	);
}

registerPlugin( 'ffl-core-seo-editor', { render: OsaSeoPanel } );
