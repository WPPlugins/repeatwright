import { money, num } from './api';

export function Bars( { series, labels, colors, height = 160, format = num, stacked = true } ) {
	const n = labels.length;
	if ( ! n ) {
		return <p className="repeatwright-muted">—</p>;
	}
	const totals = labels.map( ( _, i ) => ( stacked ? series.reduce( ( s, ser ) => s + Number( ser.data[ i ] || 0 ), 0 ) : Math.max( ...series.map( ( ser ) => Number( ser.data[ i ] || 0 ) ) ) ) );
	const max = Math.max( 1, ...totals );
	const w = 100 / n;
	return (
		<div className="repeatwright-chart">
			<svg viewBox={ `0 0 100 ${ height }` } preserveAspectRatio="none" role="img" aria-label={ labels.join( ', ' ) }>
				{ labels.map( ( label, i ) => {
					let y = height;
					return series.map( ( ser, j ) => {
						const v = Number( ser.data[ i ] || 0 );
						const h = ( v / max ) * ( height - 4 );
						y -= h;
						const rect = <rect key={ j } x={ i * w + w * 0.15 } y={ y } width={ w * 0.7 } height={ h } fill={ colors[ j ] }><title>{ `${ label} · ${ ser.label }: ${ format( v ) }` }</title></rect>;
						if ( ! stacked ) {
							y = height;
						}
						return rect;
					} );
				} ) }
			</svg>
			<div className="repeatwright-chart__labels">{ labels.map( ( l, i ) => <span key={ i } style={ { width: w + '%' } }>{ l }</span> ) }</div>
			<div className="repeatwright-legend">{ series.map( ( ser, j ) => <span key={ j }><i style={ { background: colors[ j ] } } /> { ser.label }</span> ) }</div>
		</div>
	);
}

export function Histogram( { buckets } ) {
	return <Bars series={ [ { label: 'Customers', data: buckets.map( ( b ) => b.count ) } ] } labels={ buckets.map( ( b ) => b.label ) } colors={ [ '#7f54b3' ] } height={ 120 } />;
}

export function moneyFormat( v ) {
	return money( v );
}
