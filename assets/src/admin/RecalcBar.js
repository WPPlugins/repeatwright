import { useEffect, useRef } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { api, relative, num } from './api';

export default function RecalcBar( { status, onChange, compact } ) {
	const timer = useRef();
	useEffect( () => {
		if ( ! status || ! status.running ) {
			return;
		}
		timer.current = setTimeout( async () => {
			try {
				onChange( await api.post( '/recalc/run-batch' ) );
			} catch ( e ) {
				onChange( await api.get( '/recalc/status' ) );
			}
		}, 1500 );
		return () => clearTimeout( timer.current );
	}, [ status ] );
	const start = async () => {
		try {
			onChange( await api.post( '/recalc' ) );
		} catch ( e ) {
			onChange( await api.get( '/recalc/status' ) );
		}
	};
	const cancel = async () => onChange( await api.del( '/recalc' ) );
	if ( ! status ) {
		return null;
	}
	if ( status.running ) {
		const pct = status.total ? Math.round( ( status.processed / status.total ) * 100 ) : 0;
		return (
			<div className="repeatwright-bar" role="status" aria-live="polite">
				<div className="repeatwright-bar__main">
					<div className="repeatwright-progress"><span style={ { width: pct + '%' } } /></div>
					<div className="repeatwright-muted">{ sprintf( __( 'Analysing orders: %1$s of %2$s…', 'repeatwright' ), num( status.processed ), num( status.total ) ) }</div>
				</div>
				<Button variant="secondary" isDestructive onClick={ cancel }>{ __( 'Cancel', 'repeatwright' ) }</Button>
			</div>
		);
	}
	// Until a full recalculation has completed there is nothing to show, whatever rows exist.
	if ( ( status.customers === 0 || status.built === false ) && ! compact ) {
		return (
			<div className="repeatwright-onboard">
				<h2>{ __( 'Build customer insights', 'repeatwright' ) }</h2>
				<p>{ sprintf( __( 'We will analyse %s orders to compute repeat rate, lifetime value, RFM segments and cohort retention. Everything stays on your server.', 'repeatwright' ), num( status.orders ) ) } { status.orders > 5000 ? __( 'Large stores take a few minutes. You can leave this page: the analysis continues in the background through Action Scheduler.', 'repeatwright' ) : __( 'This usually takes under a minute.', 'repeatwright' ) }</p>
				<Button variant="primary" onClick={ start }>{ __( 'Start', 'repeatwright' ) }</Button>
				{ ! status.queue_ok && <p className="repeatwright-muted">{ __( 'Action Scheduler is not available; the analysis runs through WP-Cron and while this tab is open.', 'repeatwright' ) }</p> }
			</div>
		);
	}
	return (
		<div className={ 'repeatwright-bar' + ( compact ? ' repeatwright-bar--compact' : '' ) }>
			<div className="repeatwright-bar__main repeatwright-muted">
				{ status.finished ? sprintf( __( 'Last recalculated %s · %s customers', 'repeatwright' ), relative( status.finished ), num( status.customers ) ) : sprintf( __( '%s customers', 'repeatwright' ), num( status.customers ) ) }
				{ status.status === 'cancelled' && ' · ' + __( 'last run was cancelled', 'repeatwright' ) }
			</div>
			<Button variant="secondary" size="small" onClick={ start }>{ __( 'Recalculate', 'repeatwright' ) }</Button>
		</div>
	);
}
