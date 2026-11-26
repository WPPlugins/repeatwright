import { useEffect, useState } from '@wordpress/element';
import { Button, Spinner, TextControl, TextareaControl, ToggleControl, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { api, money, segmentLabel } from './api';

export default function Drawer( { id, onClose, onChange } ) {
	const [ c, setC ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ notes, setNotes ] = useState( '' );
	const [ tag, setTag ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	useEffect( () => {
		setC( null );
		api.get( '/customers/' + id ).then( ( r ) => { setC( r ); setNotes( r.notes || '' ); } ).catch( ( e ) => setError( e.message ) );
	}, [ id ] );
	const patch = async ( body ) => {
		setSaving( true );
		try {
			const r = await api.patch( '/customers/' + id, body );
			setC( r );
			onChange && onChange();
		} catch ( e ) {
			setError( e.message );
		}
		setSaving( false );
	};
	return (
		<div className="repeatwright-drawer" role="dialog">
			<div className="repeatwright-drawer__backdrop" onClick={ onClose } />
			<div className="repeatwright-drawer__panel">
				<button type="button" className="repeatwright-drawer__close" onClick={ onClose } aria-label={ __( 'Close', 'repeatwright' ) }>×</button>
				{ error && <Notice status="error" isDismissible onRemove={ () => setError( '' ) }>{ error }</Notice> }
				{ ! c && ! error && <Spinner /> }
				{ c && (
					<>
						<h2>{ c.name || c.email } <span className={ 'repeatwright-badge repeatwright-badge--' + c.segment }>{ segmentLabel( c.segment ) }</span></h2>
						<p className="repeatwright-muted">{ c.email } { c.country && '· ' + c.country } { c.source && '· ' + c.source } { c.user_url ? <> · <a href={ c.user_url }>{ __( 'User', 'repeatwright' ) }</a></> : ' · ' + __( 'guest', 'repeatwright' ) } · <a href={ c.orders_url }>{ __( 'Orders', 'repeatwright' ) }</a></p>
						<div className="repeatwright-stats">
							<div><b>{ c.orders }</b><span>{ __( 'orders', 'repeatwright' ) }</span></div>
							<div><b>{ money( c.total_spent ) }</b><span>{ __( 'lifetime', 'repeatwright' ) }</span></div>
							<div><b>{ money( c.aov ) }</b><span>{ __( 'avg order', 'repeatwright' ) }</span></div>
							<div><b>{ c.days_since_last }</b><span>{ __( 'days since last', 'repeatwright' ) }</span></div>
							<div><b>{ c.avg_days_between === null ? '—' : c.avg_days_between }</b><span>{ __( 'days between', 'repeatwright' ) }</span></div>
							<div><b>{ c.refunds }</b><span>{ __( 'refunds', 'repeatwright' ) }</span></div>
						</div>
						{ c.r_score ? (
							<div className="repeatwright-rfm">
								<span title={ __( 'Recency', 'repeatwright' ) }>R { c.r_score }</span><span title={ __( 'Frequency', 'repeatwright' ) }>F { c.f_score }</span><span title={ __( 'Monetary', 'repeatwright' ) }>M { c.m_score }</span>
								<em>{ c.explain }</em>
							</div>
						) : <p className="repeatwright-muted">{ __( 'Not scored yet.', 'repeatwright' ) }</p> }
						<h3>{ __( 'Tags', 'repeatwright' ) }</h3>
						<div className="repeatwright-tagedit">
							{ c.tags.map( ( t ) => <span key={ t } className="repeatwright-tag">{ t } <button type="button" onClick={ () => patch( { tags: c.tags.filter( ( x ) => x !== t ) } ) } aria-label={ __( 'Remove', 'repeatwright' ) }>×</button></span> ) }
							<TextControl value={ tag } placeholder={ __( 'Add tag…', 'repeatwright' ) } onChange={ setTag } onKeyDown={ ( e ) => { if ( e.key === 'Enter' && tag ) { patch( { tags: [ ...c.tags, tag ] } ); setTag( '' ); } } } __nextHasNoMarginBottom />
						</div>
						<h3>{ __( 'Notes', 'repeatwright' ) }</h3>
						<TextareaControl value={ notes } onChange={ setNotes } rows={ 3 } __nextHasNoMarginBottom />
						<Button size="small" variant="secondary" disabled={ saving || notes === ( c.notes || '' ) } onClick={ () => patch( { notes } ) }>{ __( 'Save notes', 'repeatwright' ) }</Button>
						<h3>{ __( 'Marketing', 'repeatwright' ) }</h3>
						<p className="repeatwright-muted">{ c.marketing_optin === 1 ? __( 'Opted in at checkout.', 'repeatwright' ) : c.marketing_optin === 0 ? __( 'Declined marketing at checkout.', 'repeatwright' ) : __( 'No consent information on orders.', 'repeatwright' ) }</p>
						<ToggleControl label={ __( 'Unsubscribed from segment emails', 'repeatwright' ) } checked={ !! c.unsubscribed } onChange={ ( v ) => patch( { unsubscribed: v } ) } __nextHasNoMarginBottom />
						<h3>{ __( 'Top products', 'repeatwright' ) }</h3>
						<ul className="repeatwright-list">{ c.products.map( ( p ) => <li key={ p.product_id }>{ p.name } <span className="repeatwright-muted">× { p.qty}</span></li> ) }</ul>
						<h3>{ __( 'Order timeline', 'repeatwright' ) }</h3>
						<ul className="repeatwright-timeline">{ c.orders_list.map( ( o ) => <li key={ o.id }><span className="repeatwright-muted">{ o.date }</span> <a href={ o.edit }>#{ o.number }</a> <span className={ 'repeatwright-pill repeatwright-status-' + o.status }>{ o.status }</span> <b>{ money( o.total ) }</b> <span className="repeatwright-muted">{ sprintf( __( '%d items', 'repeatwright' ), o.items ) }</span></li> ) }</ul>
					</>
				) }
			</div>
		</div>
	);
}
