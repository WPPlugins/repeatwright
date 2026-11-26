import { useEffect, useState } from '@wordpress/element';
import { Button, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { api, money, num } from './api';

export default function Cohorts( { recalc } ) {
	const [ m, setM ] = useState( null );
	const [ mode, setMode ] = useState( 'percent' );
	useEffect( () => {
		api.get( '/cohorts' ).then( setM );
	}, [ recalc && recalc.finished ] );
	if ( ! m ) {
		return <Spinner />;
	}
	const offsets = Array.from( { length: m.offsets + 1 }, ( _, i ) => i );
	const cell = ( c ) => {
		if ( ! c ) {
			return '';
		}
		if ( mode === 'percent' ) {
			return c.percent + '%';
		}
		if ( mode === 'revenue' ) {
			return money( c.revenue );
		}
		return num( c.customers );
	};
	const shade = ( c, i ) => {
		if ( ! c || i === 0 ) {
			return {};
		}
		const a = Math.min( 1, c.percent / 60 );
		return { background: `rgba(127,84,179,${ 0.08 + a * 0.6 })`, color: a > 0.6 ? '#fff' : '#1e1e1e' };
	};
	const csv = () => {
		const lines = [ [ 'cohort', 'size', ...offsets.map( ( o ) => 'm' + o ) ].join( ',' ) ];
		m.rows.forEach( ( r ) => lines.push( [ r.month, r.size, ...offsets.map( ( o ) => ( r.cells[ o ] ? ( mode === 'percent' ? r.cells[ o ].percent : mode === 'revenue' ? r.cells[ o ].revenue : r.cells[ o ].customers ) : '' ) ) ].join( ',' ) ) );
		const blob = new Blob( [ lines.join( '\n' ) ], { type: 'text/csv' } );
		const a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = 'repeatwright-cohorts.csv';
		a.click();
	};
	return (
		<div className="repeatwright-card">
			<div className="repeatwright-card__head">
				<h2>{ __( 'Cohort retention', 'repeatwright' ) } <span className="repeatwright-muted">{ __( 'rows: month of first order · columns: months since', 'repeatwright' ) }</span></h2>
				<div>
					{ [ [ 'percent', __( '% retained', 'repeatwright' ) ], [ 'count', __( 'Customers', 'repeatwright' ) ], [ 'revenue', __( 'Revenue', 'repeatwright' ) ] ].map( ( [ k, l ] ) => <Button key={ k } size="small" variant={ mode === k ? 'primary' : 'secondary' } onClick={ () => setMode( k ) }>{ l }</Button> ) }
					<Button size="small" variant="tertiary" onClick={ csv }>{ __( 'Export CSV', 'repeatwright' ) }</Button>
				</div>
			</div>
			{ m.rows.length === 0 && <p className="repeatwright-muted">{ __( 'No cohorts yet. Cohorts appear after the first recalculation for customers whose first order is within the last 12 months.', 'repeatwright' ) }</p> }
			{ m.rows.length > 0 && (
				<table className="repeatwright-table repeatwright-cohorts">
					<thead><tr><th>{ __( 'Cohort', 'repeatwright' ) }</th><th className="repeatwright-num">{ __( 'Size', 'repeatwright' ) }</th>{ offsets.map( ( o ) => <th key={ o } className="repeatwright-num">+{ o }</th> ) }</tr></thead>
					<tbody>
						{ m.rows.map( ( r ) => (
							<tr key={ r.month }>
								<th>{ r.month }</th>
								<td className="repeatwright-num">{ num( r.size ) }</td>
								{ offsets.map( ( o ) => <td key={ o } className="repeatwright-num repeatwright-cohort-cell" style={ shade( r.cells[ o ], o ) }>{ cell( r.cells[ o ] ) }</td> ) }
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</div>
	);
}
