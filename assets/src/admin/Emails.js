import { useEffect, useState } from '@wordpress/element';
import { Button, SelectControl, Spinner, TextControl, TextareaControl, Notice, Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import data, { api, num } from './api';

const STATUS = { draft: '#757575', scheduled: '#dba617', sending: '#2271b1', sent: '#00a32a', cancelled: '#d63638' };
const REASONS = {
	unsubscribed: __( 'unsubscribed', 'repeatwright' ),
	invalid_email: __( 'invalid email', 'repeatwright' ),
	no_optin: __( 'not opted in', 'repeatwright' ),
	filtered: __( 'excluded by a filter', 'repeatwright' ),
};
const reasonLabel = ( key ) => REASONS[ key ] || String( key ).replace( /_/g, ' ' );

function Composer( { email, segments, meta, onDone, onCancel } ) {
	const params = new URLSearchParams( window.location.search );
	const [ e, setE ] = useState( email || { segment_id: Number( params.get( 'segment' ) ) || ( segments[ 0 ] ? segments[ 0 ].id : 0 ), subject: '', body: '<p>' + __( 'Hi {first_name},', 'repeatwright' ) + '</p><p></p>', coupon_code: '' } );
	const [ recipients, setRecipients ] = useState( null );
	const [ test, setTest ] = useState( data.userEmail || '' );
	const [ when, setWhen ] = useState( '' );
	const [ preview, setPreview ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const set = ( k, v ) => setE( ( x ) => ( { ...x, [ k ]: v } ) );
	useEffect( () => {
		let live = true;
		setRecipients( null );
		if ( e.segment_id ) {
			api.get( '/emails/recipients/' + e.segment_id ).then( ( r ) => live && setRecipients( r ) );
		}
		return () => { live = false; };
	}, [ e.segment_id ] );
	const persist = async () => {
		const payload = { segment_id: e.segment_id, subject: e.subject, body: e.body, coupon_code: e.coupon_code || '' };
		const saved = e.id ? await api.patch( '/emails/' + e.id, payload ) : await api.post( '/emails', payload );
		setE( saved );
		return saved;
	};
	const run = async ( fn ) => {
		try {
			await fn();
		} catch ( err ) {
			setNotice( { status: 'error', text: err.message } );
		}
	};
	const sendTest = () => run( async () => {
		const s = await persist();
		await api.post( `/emails/${ s.id }/test`, { to: test } );
		setNotice( { status: 'success', text: sprintf( __( 'Test sent to %s.', 'repeatwright' ), test ) } );
	} );
	const doPreview = () => run( async () => {
		const s = await persist();
		setPreview( await api.post( `/emails/${ s.id }/preview` ) );
	} );
	const send = () => run( async () => {
		const s = await persist();
		const r = await api.post( `/emails/${ s.id }/send`, when ? { scheduled_at: when } : {} );
		onDone( when ? sprintf( __( 'Scheduled for %1$s (site time) to %2$d recipients (%3$d skipped for missing consent or unsubscribed).', 'repeatwright' ), r.when_local || when.replace( 'T', ' ' ), r.total, r.skipped ) : sprintf( __( 'Sending to %1$d recipients (%2$d skipped for missing consent or unsubscribed).', 'repeatwright' ), r.total, r.skipped ) );
	} );
	const insert = ( tag ) => set( 'body', e.body + '{' + tag + '}' );
	return (
		<div className="repeatwright-card repeatwright-composer">
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<h2>{ e.id ? __( 'Edit email', 'repeatwright' ) : __( 'New segment email', 'repeatwright' ) }</h2>
			{ data.requireOptin && <Notice status="info" isDismissible={ false }>{ __( 'Marketing opt-in is required: only customers who opted in at checkout (and have not unsubscribed) receive segment emails. Change this under Settings → Consent.', 'repeatwright' ) }</Notice> }
			<div className="repeatwright-composer__grid">
				<div>
					<SelectControl label={ __( 'Segment', 'repeatwright' ) } value={ String( e.segment_id ) } onChange={ ( v ) => set( 'segment_id', Number( v ) ) } options={ segments.map( ( s ) => ( { label: `${ s.name } (${ num( s.last_count ) })`, value: String( s.id ) } ) ) } __nextHasNoMarginBottom />
					{ recipients && <p className="repeatwright-recipients">{ sprintf( __( '%1$s of %2$s will receive it', 'repeatwright' ), num( recipients.allowed ), num( recipients.total ) ) }{ Object.keys( recipients.skipped ).length > 0 && <span className="repeatwright-muted"> · { Object.entries( recipients.skipped ).map( ( [ k, v ] ) => `${ v } ${ reasonLabel( k ) }` ).join( ', ' ) }</span> }</p> }
					<TextControl label={ __( 'Subject', 'repeatwright' ) } value={ e.subject } onChange={ ( v ) => set( 'subject', v ) } __nextHasNoMarginBottom />
					<TextareaControl label={ __( 'Body (HTML allowed)', 'repeatwright' ) } value={ e.body } onChange={ ( v ) => set( 'body', v ) } rows={ 12 } __nextHasNoMarginBottom />
					<div className="repeatwright-mergetags">{ Object.entries( meta.merge_tags || {} ).map( ( [ k, l ] ) => <Button key={ k } size="small" variant="tertiary" title={ l } onClick={ () => insert( k ) }>{ '{' + k + '}' }</Button> ) }</div>
					<TextControl label={ __( 'Coupon code (optional, use {coupon_code})', 'repeatwright' ) } value={ e.coupon_code || '' } onChange={ ( v ) => set( 'coupon_code', v ) } __nextHasNoMarginBottom />
				</div>
				<div className="repeatwright-composer__side">
					<h3>{ __( 'Test', 'repeatwright' ) }</h3>
					<TextControl type="email" value={ test } onChange={ setTest } __nextHasNoMarginBottom />
					<Button variant="secondary" onClick={ sendTest } disabled={ ! e.subject }>{ __( 'Send test', 'repeatwright' ) }</Button>
					<Button variant="tertiary" onClick={ doPreview }>{ __( 'Preview', 'repeatwright' ) }</Button>
					<h3>{ __( 'Send', 'repeatwright' ) }</h3>
					<TextControl type="datetime-local" label={ sprintf( __( 'Schedule in site time, %s (blank = now)', 'repeatwright' ), data.timezone || 'UTC' ) } value={ when } onChange={ setWhen } __nextHasNoMarginBottom />
					<p className="repeatwright-muted">{ sprintf( __( 'Sent in batches of %d per minute through WooCommerce mail. An unsubscribe link is added automatically.', 'repeatwright' ), meta.emails_per_minute || 50 ) }</p>
					<Button variant="primary" onClick={ send } disabled={ ! e.subject || ! recipients || recipients.allowed === 0 }>{ when ? __( 'Schedule', 'repeatwright' ) : __( 'Send now', 'repeatwright' ) }</Button>
					<Button variant="tertiary" onClick={ () => run( async () => { await persist(); onDone( __( 'Draft saved.', 'repeatwright' ) ); } ) }>{ __( 'Save draft', 'repeatwright' ) }</Button>
					<Button variant="link" onClick={ onCancel }>{ __( 'Back', 'repeatwright' ) }</Button>
				</div>
			</div>
			{ preview && <Modal title={ preview.subject } onRequestClose={ () => setPreview( null ) } className="repeatwright-preview-modal"><iframe title="preview" srcDoc={ preview.html } /></Modal> }
		</div>
	);
}

export default function Emails( { meta, go } ) {
	const [ list, setList ] = useState( null );
	const [ segments, setSegments ] = useState( [] );
	const [ editing, setEditing ] = useState( new URLSearchParams( window.location.search ).get( 'segment' ) ? false : null );
	const [ log, setLog ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const load = () => Promise.all( [ api.get( '/emails' ), api.get( '/segments' ) ] ).then( ( [ e, s ] ) => { setList( e ); setSegments( s ); } );
	useEffect( () => {
		load();
	}, [] );
	useEffect( () => {
		if ( ! list || ! list.some( ( e ) => e.status === 'sending' ) ) {
			return;
		}
		const t = setInterval( load, 5000 );
		return () => clearInterval( t );
	}, [ list ] );
	if ( editing !== null ) {
		return <Composer email={ editing || null } segments={ segments } meta={ meta } onCancel={ () => setEditing( null ) } onDone={ ( text ) => { setEditing( null ); setNotice( { status: 'success', text } ); load(); } } />;
	}
	if ( ! list ) {
		return <Spinner />;
	}
	const cancel = async ( e ) => { await api.post( `/emails/${ e.id }/cancel` ); load(); };
	const del = async ( e ) => { if ( window.confirm( __( 'Delete this email?', 'repeatwright' ) ) ) { await api.del( '/emails/' + e.id ); load(); } };
	return (
		<div className="repeatwright-emails">
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<div className="repeatwright-card">
				<div className="repeatwright-card__head"><h2>{ __( 'Segment emails', 'repeatwright' ) }</h2><Button variant="primary" onClick={ () => setEditing( false ) } disabled={ segments.length === 0 }>{ __( 'New email', 'repeatwright' ) }</Button></div>
				{ list.length === 0 ? <p className="repeatwright-muted">{ __( 'No emails yet. Pick a segment, write a message with merge tags, send yourself a test, then send or schedule.', 'repeatwright' ) }</p> : (
					<table className="repeatwright-table">
						<thead><tr><th>{ __( 'Subject', 'repeatwright' ) }</th><th>{ __( 'Segment', 'repeatwright' ) }</th><th>{ __( 'Status', 'repeatwright' ) }</th><th className="repeatwright-num">{ __( 'Sent / total', 'repeatwright' ) }</th><th>{ __( 'When', 'repeatwright' ) }</th><th /></tr></thead>
						<tbody>
							{ list.map( ( e ) => (
								<tr key={ e.id }>
									<td><strong>{ e.subject || '—' }</strong></td>
									<td>{ e.segment_name }</td>
									<td><span className="repeatwright-pill" style={ { background: STATUS[ e.status ] } }>{ e.status }</span>{ e.failed > 0 && <span className="repeatwright-muted"> · { e.failed } { __( 'failed', 'repeatwright' ) }</span> }</td>
									<td className="repeatwright-num">{ e.sent } / { e.total }{ e.skipped > 0 && <span className="repeatwright-muted"> ({ e.skipped } { __( 'skipped', 'repeatwright' ) })</span> }</td>
									<td>{ e.when_local }</td>
									<td className="repeatwright-actions-cell">
										{ e.status === 'draft' && <Button size="small" variant="secondary" onClick={ () => setEditing( e ) }>{ __( 'Edit', 'repeatwright' ) }</Button> }
										{ [ 'scheduled', 'sending' ].includes( e.status ) && <Button size="small" variant="secondary" onClick={ () => cancel( e ) }>{ __( 'Cancel', 'repeatwright' ) }</Button> }
										{ e.total > 0 && <Button size="small" variant="tertiary" onClick={ () => api.get( `/emails/${ e.id }/log` ).then( ( l ) => setLog( { e, l } ) ) }>{ __( 'Log', 'repeatwright' ) }</Button> }
										{ [ 'draft', 'sent', 'cancelled' ].includes( e.status ) && <Button size="small" variant="tertiary" isDestructive onClick={ () => del( e ) }>{ __( 'Delete', 'repeatwright' ) }</Button> }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
				{ segments.length === 0 && <p className="repeatwright-muted"><Button variant="link" onClick={ () => go( 'segments' ) }>{ __( 'Create a segment first.', 'repeatwright' ) }</Button></p> }
			</div>
			{ log && (
				<Modal title={ log.e.subject } onRequestClose={ () => setLog( null ) }>
					<table className="repeatwright-table repeatwright-table--compact">
						<thead><tr><th>{ __( 'Customer', 'repeatwright' ) }</th><th>{ __( 'Status', 'repeatwright' ) }</th><th>{ __( 'Reason', 'repeatwright' ) }</th><th>{ __( 'Time (UTC)', 'repeatwright' ) }</th></tr></thead>
						<tbody>{ log.l.map( ( r ) => <tr key={ r.id }><td>{ r.customer_email || '#' + r.customer_id }</td><td>{ r.status }</td><td className="repeatwright-muted">{ r.reason ? reasonLabel( r.reason ) : '' }</td><td className="repeatwright-muted">{ r.created_at }</td></tr> ) }</tbody>
					</table>
				</Modal>
			) }
		</div>
	);
}
