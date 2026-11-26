import { useEffect, useState } from '@wordpress/element';
import { Button, SelectControl, Spinner, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { api, money, num, segmentLabel, tabUrl } from './api';
import { Bars, Histogram } from './Charts';

/**
 * Let a long email wrap before the @ rather than mid-word.
 *
 * @param {string} email Email.
 */
function breakableEmail( email ) {
	const at = String( email || '' ).indexOf( '@' );
	return at > 0 ? <>{ email.slice( 0, at ) }<wbr />{ email.slice( at ) }</> : email;
}

const RANGES = [ [ 3, '3m' ], [ 6, '6m' ], [ 12, '12m' ], [ 24, '24m' ], [ 120, 'all' ] ];

function Kpi( { label, value, sub } ) {
	return (
		<div className="repeatwright-kpi">
			<div className="repeatwright-kpi__label">{ label }</div>
			<div className="repeatwright-kpi__value">{ value }</div>
			{ sub && <div className="repeatwright-kpi__sub">{ sub }</div> }
		</div>
	);
}

export default function Overview( { recalc, go } ) {
	const [ months, setMonths ] = useState( 12 );
	const [ r, setR ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		if ( recalc && recalc.running ) {
			return;
		}
		const to = new Date();
		const from = new Date();
		from.setMonth( from.getMonth() - months );
		api.get( '/overview', { from: from.toISOString().slice( 0, 10 ), to: to.toISOString().slice( 0, 10 ) } ).then( setR ).catch( ( e ) => setError( e.message ) );
	}, [ months, recalc && recalc.finished, recalc && recalc.running ] );
	if ( ! recalc || recalc.customers === 0 || recalc.built === false ) {
		return null;
	}
	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! r ) {
		return <Spinner />;
	}
	const k = r.kpis;
	const trend = k.repeat_rate_prev === null ? '' : ( k.repeat_rate - k.repeat_rate_prev ).toFixed( 1 );
	return (
		<div className="repeatwright-overview">
			<div className="repeatwright-toolbar">
				<SelectControl label={ __( 'First order within', 'repeatwright' ) } value={ String( months ) } onChange={ ( v ) => setMonths( Number( v ) ) } options={ RANGES.map( ( [ m, l ] ) => ( { value: String( m ), label: l === 'all' ? __( 'All time', 'repeatwright' ) : sprintf( __( 'Last %d months', 'repeatwright' ), m ) } ) ) } __nextHasNoMarginBottom />
				{ r.mixed > 0 && <span className="repeatwright-pill repeatwright-pill--warn">{ sprintf( __( '%d customers paid in more than one currency; spend is summed as-is.', 'repeatwright' ), r.mixed ) }</span> }
			</div>
			<div className="repeatwright-kpis">
				<Kpi label={ __( 'Customers', 'repeatwright' ) } value={ num( k.customers ) } sub={ r.windowed ? sprintf( __( '%s all time', 'repeatwright' ), num( k.customers_all ) ) : '' } />
				<Kpi label={ __( 'Repeat rate', 'repeatwright' ) } value={ k.repeat_rate + '%' } sub={ trend ? ( trend >= 0 ? '▲ ' : '▼ ' ) + Math.abs( trend ) + ' ' + __( 'vs previous period', 'repeatwright' ) : '' } />
				<Kpi label={ __( 'Avg LTV', 'repeatwright' ) } value={ money( k.avg_ltv ) } />
				<Kpi label={ __( 'Orders / customer', 'repeatwright' ) } value={ k.avg_orders } />
				<Kpi label={ __( 'Median days between orders', 'repeatwright' ) } value={ k.median_days === null ? '—' : k.median_days } />
				<Kpi label={ __( 'Active last 90 days', 'repeatwright' ) } value={ num( k.active_90 ) } />
			</div>
			<h2>{ __( 'RFM segments', 'repeatwright' ) } <span className="repeatwright-muted">{ __( 'all customers', 'repeatwright' ) }</span></h2>
			<div className="repeatwright-grid">
				{ r.segments.map( ( s ) => (
					<a key={ s.key } className={ 'repeatwright-tile repeatwright-tile--' + s.key } href={ tabUrl( 'customers', { segment: s.key } ) } onClick={ ( e ) => { e.preventDefault(); go( 'customers', { segment: s.key } ); } }>
						<strong>{ s.label }</strong>
						<span className="repeatwright-tile__count">{ num( s.count ) }</span>
						<span className="repeatwright-tile__rev">{ money( s.revenue ) } · { s.share }%</span>
					</a>
				) ) }
			</div>
			{ r.unscored > 0 && <p className="repeatwright-muted">{ sprintf( __( '%d customers are not scored yet (run a recalculation).', 'repeatwright' ), r.unscored ) }</p> }
			<div className="repeatwright-cols">
				<div className="repeatwright-card">
					<h3>{ __( 'Lifetime value distribution', 'repeatwright' ) }</h3>
					<Histogram buckets={ r.ltv } />
				</div>
				<div className="repeatwright-card">
					<h3>{ __( 'New vs returning revenue', 'repeatwright' ) }</h3>
					<Bars series={ [ { label: __( 'New', 'repeatwright' ), data: r.monthly.map( ( m ) => m.new ) }, { label: __( 'Returning', 'repeatwright' ), data: r.monthly.map( ( m ) => m.returning ) } ] } labels={ r.monthly.map( ( m ) => m.month.slice( 2 ) ) } colors={ [ '#c9b3e6', '#7f54b3' ] } format={ money } />
				</div>
				<div className="repeatwright-card">
					<h3>{ __( 'Top customers', 'repeatwright' ) }</h3>
					<table className="repeatwright-table repeatwright-table--compact">
						<tbody>
							{ r.top.map( ( c ) => (
								<tr key={ c.id }>
									<td><a href={ tabUrl( 'customers', { customer: c.id } ) } onClick={ ( e ) => { e.preventDefault(); go( 'customers', { customer: c.id } ); } }>{ ( c.first_name + ' ' + ( c.last_name || '' ) ).trim() || c.email }</a><br /><span className="repeatwright-muted">{ breakableEmail( c.email ) }</span></td>
									<td><span className={ 'repeatwright-badge repeatwright-badge--' + c.segment }>{ segmentLabel( c.segment ) }</span></td>
									<td className="repeatwright-num">{ c.orders }</td>
									<td className="repeatwright-num"><strong>{ money( c.total_spent ) }</strong></td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			</div>
			<p className="repeatwright-muted"><Button variant="link" onClick={ () => go( 'cohorts' ) }>{ __( 'Cohort retention →', 'repeatwright' ) }</Button></p>
		</div>
	);
}
