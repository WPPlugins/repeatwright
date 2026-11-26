import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, SelectControl, Spinner, TextControl, Notice, Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import data, { api, copyText, money, num, relative, segmentLabel } from './api';
import Drawer from './Drawer';
import CouponForm from './CouponForm';

const EMPTY = { segment: '', spent_min: '', spent_max: '', orders_min: '', orders_max: '', last_from: '', last_to: '', country: '', source: '', tag: '', coupon: '', search: '', product_id: '', category_id: '' };

export default function Customers( { meta, recalc } ) {
	const params = new URLSearchParams( window.location.search );
	const [ filter, setFilter ] = useState( { ...EMPTY, segment: params.get( 'segment' ) || '' } );
	const [ applied, setApplied ] = useState( filter );
	const [ orderby, setOrderby ] = useState( 'total_spent' );
	const [ order, setOrder ] = useState( 'DESC' );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( 25 );
	const [ rows, setRows ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ facets, setFacets ] = useState( { countries: [], sources: [], tags: [] } );
	const [ loading, setLoading ] = useState( true );
	const [ selected, setSelected ] = useState( {} );
	const [ open, setOpen ] = useState( params.get( 'customer' ) ? Number( params.get( 'customer' ) ) : null );
	const [ notice, setNotice ] = useState( null );
	const [ modal, setModal ] = useState( null );
	const [ tag, setTag ] = useState( '' );

	const load = useCallback( async () => {
		setLoading( true );
		try {
			const r = await api.get( '/customers', { ...applied, orderby, order, page, per_page: perPage } );
			setRows( r.items );
			setTotal( r.total );
			setFacets( r.facets );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setLoading( false );
	}, [ applied, orderby, order, page, perPage ] );
	useEffect( () => {
		load();
	}, [ load, recalc && recalc.finished ] );

	const sort = ( k ) => {
		setOrder( orderby === k && order === 'DESC' ? 'ASC' : 'DESC' );
		setOrderby( k );
	};
	const ids = Object.keys( selected ).filter( ( k ) => selected[ k ] ).map( Number );
	const scope = () => ( ids.length ? { ids } : { filter: applied } );
	const bulk = async ( action, extra ) => {
		try {
			const r = await api.post( '/customers/bulk', { action, ...scope(), ...( extra || {} ) } );
			if ( action === 'emails' ) {
				await copyText( r.emails.join( ', ' ) );
				setNotice( { status: 'success', text: sprintf( __( 'Copied %d email addresses.', 'repeatwright' ), r.count ) } );
			} else if ( action === 'tag' ) {
				setNotice( { status: 'success', text: sprintf( __( 'Tagged %1$d customers with “%2$s”.', 'repeatwright' ), r.tagged, r.tag ) } );
				load();
			} else if ( action === 'coupon' ) {
				setNotice( { status: r.truncated ? 'warning' : 'success', text: sprintf( __( 'Coupon %1$s created for %2$d emails.', 'repeatwright' ), r.code, r.emails ) + ( r.truncated ? ' ' + sprintf( __( 'Only the first %d addresses were added: Repeatwright limits the email restriction of one coupon to that many (developers can change it with the repeatwright_coupon_email_limit filter).', 'repeatwright' ), r.limit ) : '' ) } );
			}
			setModal( null );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
	};
	// Selected rows are POSTed (the id list can be long); without a selection the current filter is exported.
	const exportSelected = () => {
		const form = document.createElement( 'form' );
		form.method = 'post';
		form.action = data.adminPostUrl;
		Object.entries( { action: 'repeatwright_export_customers', _wpnonce: data.exportNonce, ids: ids.join( ',' ) } ).forEach( ( [ k, v ] ) => {
			const input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = k;
			input.value = v;
			form.appendChild( input );
		} );
		document.body.appendChild( form );
		form.submit();
		setTimeout( () => form.remove(), 1000 );
	};
	const pages = Math.max( 1, Math.ceil( total / perPage ) );
	const cols = [ [ 'email', __( 'Customer', 'repeatwright' ) ], [ 'segment', __( 'Segment', 'repeatwright' ) ], [ 'orders', __( 'Orders', 'repeatwright' ) ], [ 'total_spent', __( 'Spent', 'repeatwright' ) ], [ 'aov', __( 'AOV', 'repeatwright' ) ], [ 'last_order_at', __( 'Last order', 'repeatwright' ) ], [ 'days_since_last', __( 'Days since', 'repeatwright' ) ], [ 'country', __( 'Country', 'repeatwright' ) ], [ 'source', __( 'Source', 'repeatwright' ) ] ];
	const set = ( k, v ) => setFilter( ( f ) => ( { ...f, [ k ]: v } ) );
	const apply = () => { setApplied( filter ); setPage( 1 ); setSelected( {} ); };
	const reset = () => { setFilter( EMPTY ); setApplied( EMPTY ); setPage( 1 ); };

	return (
		<div className="repeatwright-customers">
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<div className="repeatwright-filters">
				<TextControl placeholder={ __( 'Search name or email…', 'repeatwright' ) } value={ filter.search } onChange={ ( v ) => set( 'search', v ) } onKeyDown={ ( e ) => e.key === 'Enter' && apply() } __nextHasNoMarginBottom />
				<SelectControl value={ filter.segment } onChange={ ( v ) => set( 'segment', v ) } options={ [ { label: __( 'All segments', 'repeatwright' ), value: '' }, ...Object.entries( data.segments || {} ).map( ( [ k, l ] ) => ( { label: l, value: k } ) ) ] } __nextHasNoMarginBottom />
				<TextControl type="number" placeholder={ __( 'Spent ≥', 'repeatwright' ) } value={ filter.spent_min } onChange={ ( v ) => set( 'spent_min', v ) } __nextHasNoMarginBottom />
				<TextControl type="number" placeholder={ __( 'Spent ≤', 'repeatwright' ) } value={ filter.spent_max } onChange={ ( v ) => set( 'spent_max', v ) } __nextHasNoMarginBottom />
				<TextControl type="number" placeholder={ __( 'Orders ≥', 'repeatwright' ) } value={ filter.orders_min } onChange={ ( v ) => set( 'orders_min', v ) } __nextHasNoMarginBottom />
				<TextControl type="number" placeholder={ __( 'Orders ≤', 'repeatwright' ) } value={ filter.orders_max } onChange={ ( v ) => set( 'orders_max', v ) } __nextHasNoMarginBottom />
				<TextControl type="date" label={ __( 'Last order from', 'repeatwright' ) } value={ filter.last_from } onChange={ ( v ) => set( 'last_from', v ) } __nextHasNoMarginBottom />
				<TextControl type="date" label={ __( 'to', 'repeatwright' ) } value={ filter.last_to } onChange={ ( v ) => set( 'last_to', v ) } __nextHasNoMarginBottom />
				<SelectControl value={ filter.country } onChange={ ( v ) => set( 'country', v ) } options={ [ { label: __( 'Any country', 'repeatwright' ), value: '' }, ...( facets.countries || [] ).map( ( c ) => ( { label: ( meta.countries || {} )[ c ] || c, value: c } ) ) ] } __nextHasNoMarginBottom />
				<SelectControl value={ filter.source } onChange={ ( v ) => set( 'source', v ) } options={ [ { label: __( 'Any source', 'repeatwright' ), value: '' }, ...( facets.sources || [] ).map( ( c ) => ( { label: c, value: c } ) ) ] } __nextHasNoMarginBottom />
				<SelectControl value={ filter.tag } onChange={ ( v ) => set( 'tag', v ) } options={ [ { label: __( 'Any tag', 'repeatwright' ), value: '' }, ...( facets.tags || [] ).map( ( c ) => ( { label: c, value: c } ) ) ] } __nextHasNoMarginBottom />
				<SelectControl value={ filter.category_id } onChange={ ( v ) => set( 'category_id', v ) } options={ [ { label: __( 'Bought in category…', 'repeatwright' ), value: '' }, ...( meta.categories || [] ).map( ( c ) => ( { label: c.name, value: String( c.id ) } ) ) ] } __nextHasNoMarginBottom />
				<TextControl type="number" placeholder={ __( 'Product ID', 'repeatwright' ) } value={ filter.product_id } onChange={ ( v ) => set( 'product_id', v ) } __nextHasNoMarginBottom />
				<TextControl placeholder={ __( 'Coupon code', 'repeatwright' ) } value={ filter.coupon } onChange={ ( v ) => set( 'coupon', v ) } __nextHasNoMarginBottom />
				<Button variant="primary" onClick={ apply }>{ __( 'Filter', 'repeatwright' ) }</Button>
				<Button variant="tertiary" onClick={ reset }>{ __( 'Reset', 'repeatwright' ) }</Button>
			</div>
			<div className="repeatwright-bulkbar">
				<span>{ ids.length ? sprintf( __( '%d selected', 'repeatwright' ), ids.length ) : sprintf( __( '%s customers match', 'repeatwright' ), num( total ) ) }</span>
				{ ids.length ? <Button size="small" variant="secondary" onClick={ exportSelected }>{ sprintf( __( 'Export %d selected (CSV)', 'repeatwright' ), ids.length ) }</Button> : <Button size="small" variant="secondary" href={ api.exportUrl( applied ) }>{ __( 'Export CSV', 'repeatwright' ) }</Button> }
				<Button size="small" variant="secondary" onClick={ () => bulk( 'emails' ) }>{ __( 'Copy emails', 'repeatwright' ) }</Button>
				<Button size="small" variant="secondary" onClick={ () => setModal( 'tag' ) }>{ __( 'Add tag', 'repeatwright' ) }</Button>
				<Button size="small" variant="secondary" onClick={ () => setModal( 'coupon' ) }>{ __( 'Create coupon', 'repeatwright' ) }</Button>
			</div>
			<table className="repeatwright-table">
				<thead>
					<tr>
						<th className="repeatwright-check"><CheckboxControl checked={ rows.length > 0 && rows.every( ( r ) => selected[ r.id ] ) } onChange={ ( v ) => { const s = { ...selected }; rows.forEach( ( r ) => { s[ r.id ] = v; } ); setSelected( s ); } } __nextHasNoMarginBottom /></th>
						{ cols.map( ( [ k, l ] ) => <th key={ k }><button type="button" className={ 'repeatwright-sort' + ( orderby === k ? ' repeatwright-is-active repeatwright-is-' + order.toLowerCase() : '' ) } onClick={ () => sort( k ) }>{ l }</button></th> ) }
					</tr>
				</thead>
				<tbody>
					{ loading && rows.length === 0 && <tr><td colSpan={ cols.length + 1 }><Spinner /></td></tr> }
					{ ! loading && rows.length === 0 && <tr><td colSpan={ cols.length + 1 } className="repeatwright-empty">{ total === 0 && ! Object.values( applied ).some( Boolean ) ? __( 'No customers yet. Run a recalculation to analyse your orders.', 'repeatwright' ) : __( 'No customers match these filters.', 'repeatwright' ) }</td></tr> }
					{ rows.map( ( r ) => (
						<tr key={ r.id } className={ selected[ r.id ] ? 'repeatwright-is-selected' : '' }>
							<td className="repeatwright-check"><CheckboxControl checked={ !! selected[ r.id ] } onChange={ ( v ) => setSelected( ( s ) => ( { ...s, [ r.id ]: v } ) ) } __nextHasNoMarginBottom /></td>
							<td><button type="button" className="repeatwright-link" onClick={ () => setOpen( r.id ) }>{ r.name || r.email }</button>{ r.name && <><br /><span className="repeatwright-muted">{ r.email }</span></> }{ r.tags.length > 0 && <span className="repeatwright-tags">{ r.tags.map( ( t ) => <i key={ t }>{ t }</i> ) }</span> }</td>
							<td><span className={ 'repeatwright-badge repeatwright-badge--' + r.segment }>{ segmentLabel( r.segment ) }</span></td>
							<td className="repeatwright-num">{ r.orders }</td>
							<td className="repeatwright-num">{ money( r.total_spent ) }</td>
							<td className="repeatwright-num">{ money( r.aov ) }</td>
							<td>{ r.last_order_at ? r.last_order_at.slice( 0, 10 ) : '' }</td>
							<td className="repeatwright-num">{ r.days_since_last }</td>
							<td>{ r.country }</td>
							<td>{ r.source }</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<div className="repeatwright-pagination">
				<SelectControl value={ String( perPage ) } onChange={ ( v ) => { setPerPage( Number( v ) ); setPage( 1 ); } } options={ [ 25, 50, 100 ].map( ( n ) => ( { label: n + ' / ' + __( 'page', 'repeatwright' ), value: String( n ) } ) ) } __nextHasNoMarginBottom />
				<Button variant="secondary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>‹</Button>
				<span>{ page } / { pages }</span>
				<Button variant="secondary" disabled={ page >= pages } onClick={ () => setPage( page + 1 ) }>›</Button>
			</div>
			{ open && <Drawer id={ open } meta={ meta } onClose={ () => setOpen( null ) } onChange={ load } /> }
			{ modal === 'tag' && (
				<Modal title={ __( 'Add a tag', 'repeatwright' ) } onRequestClose={ () => setModal( null ) }>
					<TextControl label={ __( 'Tag', 'repeatwright' ) } value={ tag } onChange={ setTag } __nextHasNoMarginBottom />
					<p className="repeatwright-muted">{ ids.length ? sprintf( __( 'Applies to %d selected customers.', 'repeatwright' ), ids.length ) : sprintf( __( 'Applies to all %s customers matching the current filter.', 'repeatwright' ), num( total ) ) }</p>
					<Button variant="primary" disabled={ ! tag } onClick={ () => bulk( 'tag', { tag } ) }>{ __( 'Add tag', 'repeatwright' ) }</Button>
				</Modal>
			) }
			{ modal === 'coupon' && (
				<Modal title={ __( 'Create a coupon for these customers', 'repeatwright' ) } onRequestClose={ () => setModal( null ) }>
					<CouponForm count={ ids.length || total } onSubmit={ ( coupon ) => bulk( 'coupon', { coupon } ) } />
				</Modal>
			) }
		</div>
	);
}
