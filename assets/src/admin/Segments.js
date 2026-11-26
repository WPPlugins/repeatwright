import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, SelectControl, Spinner, TextControl, Notice, Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import data, { api, copyText, money, num, tabUrl } from './api';
import CouponForm from './CouponForm';

const EMPTY_GROUP = () => ( { op: 'and', rules: [ { field: 'orders', operator: 'gte', value: 2 } ] } );

function Rule( { rule, fields, meta, onChange, onRemove } ) {
	const field = fields[ rule.field ] || {};
	const ops = field.operators || [];
	const type = field.type || 'int';
	const setValue = ( value ) => onChange( { ...rule, value } );
	const isList = [ 'in', 'nin' ].includes( rule.operator );
	const between = rule.operator === 'between';
	let input;
	if ( [ 'is_null', 'not_null' ].includes( rule.operator ) ) {
		input = null;
	} else if ( type === 'product' ) {
		input = <TextControl type="text" placeholder={ __( 'Product IDs, comma separated', 'repeatwright' ) } value={ Array.isArray( rule.value ) ? rule.value.join( ',' ) : rule.value || '' } onChange={ ( v ) => setValue( v.split( ',' ).map( ( x ) => x.trim() ).filter( Boolean ) ) } __nextHasNoMarginBottom />;
	} else if ( type === 'category' ) {
		input = <select multiple value={ Array.isArray( rule.value ) ? rule.value.map( String ) : [] } onChange={ ( e ) => setValue( Array.from( e.target.selectedOptions ).map( ( o ) => o.value ) ) }>{ ( meta.categories || [] ).map( ( c ) => <option key={ c.id } value={ c.id }>{ c.name }</option> ) }</select>;
	} else if ( type === 'segment' && isList ) {
		input = <select multiple aria-label={ __( 'RFM segments', 'repeatwright' ) } value={ Array.isArray( rule.value ) ? rule.value.map( String ) : [] } onChange={ ( e ) => setValue( Array.from( e.target.selectedOptions ).map( ( o ) => o.value ) ) }>{ Object.entries( data.segments || {} ).map( ( [ k, l ] ) => <option key={ k } value={ k }>{ l }</option> ) }</select>;
	} else if ( type === 'segment' ) {
		input = <SelectControl value={ Array.isArray( rule.value ) ? rule.value[ 0 ] || '' : rule.value || '' } onChange={ setValue } options={ [ { label: __( 'Choose a segment…', 'repeatwright' ), value: '' }, ...Object.entries( data.segments || {} ).map( ( [ k, l ] ) => ( { label: l, value: k } ) ) ] } __nextHasNoMarginBottom />;
	} else if ( type === 'bool' || type === 'subscription' ) {
		input = <SelectControl value={ rule.value ? '1' : '0' } onChange={ ( v ) => setValue( v === '1' ) } options={ [ { label: __( 'Yes', 'repeatwright' ), value: '1' }, { label: __( 'No', 'repeatwright' ), value: '0' } ] } __nextHasNoMarginBottom />;
	} else if ( between ) {
		const v = Array.isArray( rule.value ) ? rule.value : [ '', '' ];
		input = <><TextControl type={ type === 'date' ? 'text' : 'number' } value={ v[ 0 ] } onChange={ ( x ) => setValue( [ x, v[ 1 ] ] ) } __nextHasNoMarginBottom /><TextControl type={ type === 'date' ? 'text' : 'number' } value={ v[ 1 ] } onChange={ ( x ) => setValue( [ v[ 0 ], x ] ) } __nextHasNoMarginBottom /></>;
	} else if ( isList ) {
		input = <TextControl placeholder={ __( 'Comma separated', 'repeatwright' ) } value={ Array.isArray( rule.value ) ? rule.value.join( ',' ) : rule.value || '' } onChange={ ( v ) => setValue( v.split( ',' ).map( ( x ) => x.trim() ).filter( Boolean ) ) } __nextHasNoMarginBottom />;
	} else {
		input = <TextControl type={ [ 'int', 'float' ].includes( type ) ? 'number' : 'text' } placeholder={ type === 'date' ? __( 'YYYY-MM-DD or -90 (days ago)', 'repeatwright' ) : '' } value={ rule.value === undefined || rule.value === null ? '' : rule.value } onChange={ setValue } __nextHasNoMarginBottom />;
	}
	return (
		<div className="repeatwright-rule">
			<SelectControl value={ rule.field } onChange={ ( f ) => onChange( { field: f, operator: ( fields[ f ].operators || [] )[ 0 ], value: '' } ) } options={ Object.entries( fields ).filter( ( [ k, f ] ) => f.type !== 'subscription' || meta.subscriptions === true || k === rule.field ).map( ( [ k, f ] ) => ( { label: f.label, value: k } ) ) } __nextHasNoMarginBottom />
			<SelectControl value={ rule.operator } onChange={ ( o ) => onChange( { ...rule, operator: o, value: type === 'segment' && [ 'in', 'nin' ].includes( o ) !== isList ? ( [ 'in', 'nin' ].includes( o ) ? [] : '' ) : rule.value } ) } options={ ops.map( ( o ) => ( { label: ( meta.operators || {} )[ o ] || o, value: o } ) ) } __nextHasNoMarginBottom />
			{ input }
			<Button size="small" isDestructive variant="tertiary" onClick={ onRemove } aria-label={ __( 'Remove rule', 'repeatwright' ) }>×</Button>
		</div>
	);
}

function Group( { group, fields, meta, onChange, onRemove, depth = 0 } ) {
	const setRule = ( i, r ) => onChange( { ...group, rules: group.rules.map( ( x, j ) => ( j === i ? r : x ) ) } );
	const remove = ( i ) => onChange( { ...group, rules: group.rules.filter( ( _, j ) => j !== i ) } );
	return (
		<div className={ 'repeatwright-group repeatwright-group--' + depth }>
			<div className="repeatwright-group__head">
				<span>{ __( 'Match', 'repeatwright' ) }</span>
				<SelectControl value={ group.op } onChange={ ( op ) => onChange( { ...group, op } ) } options={ [ { label: __( 'all (AND)', 'repeatwright' ), value: 'and' }, { label: __( 'any (OR)', 'repeatwright' ), value: 'or' } ] } __nextHasNoMarginBottom />
				<span>{ __( 'of the following', 'repeatwright' ) }</span>
				{ onRemove && <Button size="small" variant="tertiary" isDestructive onClick={ onRemove }>{ __( 'Remove group', 'repeatwright' ) }</Button> }
			</div>
			{ group.rules.map( ( r, i ) => ( r.rules ? <Group key={ i } group={ r } fields={ fields } meta={ meta } depth={ depth + 1 } onChange={ ( g ) => setRule( i, g ) } onRemove={ () => remove( i ) } /> : <Rule key={ i } rule={ r } fields={ fields } meta={ meta } onChange={ ( x ) => setRule( i, x ) } onRemove={ () => remove( i ) } /> ) ) }
			<div className="repeatwright-group__foot">
				<Button size="small" variant="secondary" onClick={ () => onChange( { ...group, rules: [ ...group.rules, { field: 'orders', operator: 'gte', value: 1 } ] } ) }>{ __( '+ Rule', 'repeatwright' ) }</Button>
				{ depth < 2 && <Button size="small" variant="tertiary" onClick={ () => onChange( { ...group, rules: [ ...group.rules, EMPTY_GROUP() ] } ) }>{ __( '+ Group', 'repeatwright' ) }</Button> }
			</div>
		</div>
	);
}

export function Builder( { segment, meta, onSaved, onCancel } ) {
	const [ name, setName ] = useState( segment ? segment.name : '' );
	const [ rules, setRules ] = useState( segment && segment.rules && segment.rules.rules ? segment.rules : EMPTY_GROUP() );
	const [ preview, setPreview ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const timer = useRef();
	const fields = meta.fields || {};
	useEffect( () => {
		clearTimeout( timer.current );
		timer.current = setTimeout( () => {
			api.post( '/segments/preview', { rules } ).then( ( r ) => { setPreview( r ); setError( '' ); } ).catch( ( e ) => { setPreview( null ); setError( e.message ); } );
		}, 500 );
		return () => clearTimeout( timer.current );
	}, [ rules ] );
	const save = async () => {
		setSaving( true );
		try {
			const r = segment ? await api.patch( '/segments/' + segment.id, { name, rules } ) : await api.post( '/segments', { name, rules } );
			onSaved( r );
		} catch ( e ) {
			setError( e.message );
		}
		setSaving( false );
	};
	return (
		<div className="repeatwright-builder repeatwright-card">
			<h2>{ segment ? __( 'Edit segment', 'repeatwright' ) : __( 'New segment', 'repeatwright' ) }</h2>
			<TextControl label={ __( 'Name', 'repeatwright' ) } value={ name } onChange={ setName } className="repeatwright-builder__name" __nextHasNoMarginBottom />
			<Group group={ rules } fields={ fields } meta={ meta } onChange={ setRules } />
			{ meta.subscriptions === false && <p className="repeatwright-muted">{ __( 'The “Has active subscription” rule is available when WooCommerce Subscriptions is active.', 'repeatwright' ) }</p> }
			<div className="repeatwright-builder__preview">
				{ error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : preview ? <strong>{ sprintf( __( '%s customers match', 'repeatwright' ), num( preview.count ) ) }</strong> : <Spinner /> }
				{ preview && preview.sample && preview.sample.length > 0 && <span className="repeatwright-muted"> · { preview.sample.slice( 0, 5 ).map( ( s ) => s.email ).join( ', ' ) }{ preview.count > 5 ? '…' : '' }</span> }
			</div>
			<div className="repeatwright-actions">
				<Button variant="primary" disabled={ ! name || saving || !! error } onClick={ save }>{ __( 'Save segment', 'repeatwright' ) }</Button>
				<Button variant="tertiary" onClick={ onCancel }>{ __( 'Cancel', 'repeatwright' ) }</Button>
			</div>
		</div>
	);
}

export default function Segments( { meta, recalc, go } ) {
	const [ list, setList ] = useState( null );
	const [ editing, setEditing ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ coupon, setCoupon ] = useState( null );
	const load = () => api.get( '/segments' ).then( setList );
	useEffect( () => {
		load();
	}, [ recalc && recalc.finished ] );
	const act = async ( s, action, body ) => {
		try {
			const r = await api.post( `/segments/${ s.id }/${ action }`, body || {} );
			if ( action === 'coupon' ) {
				setNotice( { status: r.truncated ? 'warning' : 'success', text: sprintf( __( 'Coupon %1$s created for %2$d emails.', 'repeatwright' ), r.code, r.emails ) + ( r.truncated ? ' ' + sprintf( __( 'Only the first %d addresses were added: Repeatwright limits the email restriction of one coupon to that many (developers can change it with the repeatwright_coupon_email_limit filter).', 'repeatwright' ), r.limit ) : '' ) } );
				setCoupon( null );
			} else if ( action === 'refresh' ) {
				setNotice( { status: 'success', text: sprintf( __( 'Refreshed: %1$d members (%2$d entered, %3$d left).', 'repeatwright' ), r.count, r.entered, r.left ) } );
			} else if ( action === 'emails' ) {
				await copyText( r.emails.join( ', ' ) );
				setNotice( { status: 'success', text: sprintf( __( 'Copied %d email addresses.', 'repeatwright' ), r.count ) } );
			}
			load();
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
	};
	const del = async ( s ) => {
		if ( ! window.confirm( sprintf( __( 'Delete segment “%s”?', 'repeatwright' ), s.name ) ) ) {
			return;
		}
		await api.del( '/segments/' + s.id );
		load();
	};
	if ( editing !== null ) {
		return <Builder segment={ editing || null } meta={ meta } onCancel={ () => setEditing( null ) } onSaved={ () => { setEditing( null ); setNotice( { status: 'success', text: __( 'Segment saved.', 'repeatwright' ) } ); load(); } } />;
	}
	if ( ! list ) {
		return <Spinner />;
	}
	const rfm = list.filter( ( s ) => s.kind === 'rfm' );
	const custom = list.filter( ( s ) => s.kind !== 'rfm' );
	const row = ( s ) => (
		<tr key={ s.id }>
			<td>
				{ s.kind === 'rfm' ? <a href={ tabUrl( 'customers', { segment: s.rfm_key } ) } onClick={ ( e ) => { e.preventDefault(); go( 'customers', { segment: s.rfm_key } ); } }><span className={ 'repeatwright-badge repeatwright-badge--' + s.rfm_key }>{ s.name }</span></a> : <strong>{ s.name }</strong> }
				{ s.description && <><br /><span className="repeatwright-muted">{ s.description }</span></> }
			</td>
			<td className="repeatwright-num">{ num( s.last_count ) }</td>
			<td className="repeatwright-num">{ money( s.revenue ) }</td>
			<td className="repeatwright-actions-cell">
				{ s.kind !== 'rfm' && <Button size="small" variant="secondary" onClick={ () => setEditing( s ) }>{ __( 'Edit', 'repeatwright' ) }</Button> }
				<Button size="small" variant="secondary" href={ api.segmentExportUrl( s.id ) }>{ __( 'Export CSV', 'repeatwright' ) }</Button>
				<Button size="small" variant="secondary" onClick={ () => act( s, 'emails' ) }>{ __( 'Copy emails', 'repeatwright' ) }</Button>
				<Button size="small" variant="secondary" onClick={ () => setCoupon( s ) }>{ __( 'Coupon', 'repeatwright' ) }</Button>
				<Button size="small" variant="secondary" onClick={ () => go( 'emails', { segment: s.id } ) }>{ __( 'Email', 'repeatwright' ) }</Button>
				<Button size="small" variant="tertiary" onClick={ () => act( s, 'refresh' ) }>{ __( 'Refresh', 'repeatwright' ) }</Button>
				{ s.kind !== 'rfm' && <Button size="small" variant="tertiary" isDestructive onClick={ () => del( s ) }>{ __( 'Delete', 'repeatwright' ) }</Button> }
			</td>
		</tr>
	);
	const head = <thead><tr><th>{ __( 'Segment', 'repeatwright' ) }</th><th className="repeatwright-num">{ __( 'Customers', 'repeatwright' ) }</th><th className="repeatwright-num">{ __( 'Revenue', 'repeatwright' ) }</th><th /></tr></thead>;
	return (
		<div className="repeatwright-segments">
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<div className="repeatwright-card">
				<div className="repeatwright-card__head"><h2>{ __( 'Custom segments', 'repeatwright' ) }</h2><Button variant="primary" onClick={ () => setEditing( false ) }>{ __( 'New segment', 'repeatwright' ) }</Button></div>
				{ custom.length === 0 ? <p className="repeatwright-muted">{ __( 'No custom segments yet. Combine spend, orders, recency, products, categories, coupons, country and tags into a reusable list.', 'repeatwright' ) }</p> : <table className="repeatwright-table">{ head }<tbody>{ custom.map( row ) }</tbody></table> }
			</div>
			<div className="repeatwright-card">
				<h2>{ __( 'RFM segments', 'repeatwright' ) } <span className="repeatwright-muted">{ __( 'built-in, recomputed nightly', 'repeatwright' ) }</span></h2>
				<table className="repeatwright-table">{ head }<tbody>{ rfm.map( row ) }</tbody></table>
			</div>
			{ coupon && <Modal title={ sprintf( __( 'Coupon for “%s”', 'repeatwright' ), coupon.name ) } onRequestClose={ () => setCoupon( null ) }><CouponForm count={ coupon.last_count } onSubmit={ ( c ) => act( coupon, 'coupon', { coupon: c } ) } /></Modal> }
		</div>
	);
}
