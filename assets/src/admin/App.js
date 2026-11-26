import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import data, { api } from './api';
import RecalcBar from './RecalcBar';
import Overview from './Overview';
import Customers from './Customers';
import Segments from './Segments';
import Cohorts from './Cohorts';
import Emails from './Emails';
import Settings from './Settings';

const TABS = [
	[ 'overview', __( 'Overview', 'repeatwright' ) ],
	[ 'customers', __( 'Customers', 'repeatwright' ) ],
	[ 'segments', __( 'Segments', 'repeatwright' ) ],
	[ 'cohorts', __( 'Cohorts', 'repeatwright' ) ],
	[ 'emails', __( 'Emails', 'repeatwright' ) ],
	[ 'settings', __( 'Settings', 'repeatwright' ) ],
];

export default function App( { initialTab } ) {
	const [ tab, setTab ] = useState( initialTab || 'overview' );
	const [ meta, setMeta ] = useState( null );
	const [ recalc, setRecalc ] = useState( data.recalc || {} );
	useEffect( () => {
		api.get( '/meta' ).then( setMeta ).catch( () => setMeta( {} ) );
	}, [] );
	// Switch tabs. `params` (e.g. { segment: 'champions' } or { customer: 12 }) are written to the
	// URL before the target tab mounts, which is where Customers and Emails read them; the tab bar
	// passes none, so the filters of a previous deep link are cleared.
	const go = ( t, params ) => {
		const u = new URL( window.location.href );
		u.searchParams.set( 'tab', t );
		u.searchParams.delete( 'customer' );
		u.searchParams.delete( 'segment' );
		Object.entries( params || {} ).forEach( ( [ k, v ] ) => u.searchParams.set( k, String( v ) ) );
		window.history.replaceState( {}, '', u.toString() );
		setTab( t );
	};
	const visible = TABS.filter( ( [ id ] ) => id !== 'settings' || data.canManage );
	const props = { meta: meta || {}, recalc, go, onRecalc: setRecalc };
	return (
		<div className="repeatwright-app">
			<div className="repeatwright-header">
				<h1>{ __( 'Customer Insights', 'repeatwright' ) } <span className="repeatwright-muted">Repeatwright</span></h1>
				<nav className="repeatwright-tabs">{ visible.map( ( [ id, label ] ) => <button key={ id } type="button" className={ tab === id ? 'repeatwright-is-active' : '' } onClick={ () => go( id ) }>{ label }</button> ) }</nav>
			</div>
			{ tab !== 'settings' && <RecalcBar status={ recalc } onChange={ setRecalc } compact={ tab !== 'overview' } /> }
			{ tab === 'overview' && <Overview { ...props } /> }
			{ tab === 'customers' && <Customers { ...props } /> }
			{ tab === 'segments' && <Segments { ...props } /> }
			{ tab === 'cohorts' && <Cohorts { ...props } /> }
			{ tab === 'emails' && <Emails { ...props } /> }
			{ tab === 'settings' && data.canManage && <Settings { ...props } /> }
		</div>
	);
}
