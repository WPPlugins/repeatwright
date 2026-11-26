import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, SelectControl, Spinner, TextControl, TextareaControl, ToggleControl, Notice, TabPanel } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { api } from './api';

export default function Settings( { meta } ) {
	const [ s, setS ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	useEffect( () => {
		api.get( '/settings' ).then( setS ).catch( ( e ) => setNotice( { status: 'error', text: e.message } ) );
	}, [] );
	if ( ! s ) {
		return notice ? <Notice status="error" isDismissible={ false }>{ notice.text }</Notice> : <Spinner />;
	}
	const set = ( k, v ) => setS( ( x ) => ( { ...x, [ k ]: v } ) );
	const setFixed = ( k, i, v ) => set( k, s[ k ].map( ( x, j ) => ( j === i ? Number( v ) : x ) ) );
	const save = async () => {
		setSaving( true );
		try {
			const r = await api.patch( '/settings', s );
			setS( r );
			setNotice( { status: 'success', text: __( 'Settings saved. Changes to counted statuses or thresholds apply after the next recalculation.', 'repeatwright' ) } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setSaving( false );
	};
	const statuses = Object.fromEntries( ( meta.statuses || [] ).map( ( s ) => [ s.slug, s.label ] ) );
	const roles = Object.fromEntries( ( meta.roles || [] ).map( ( r ) => [ r.slug, r.label ] ) );
	const th = s.thresholds || {};
	const fmt = ( arr ) => ( arr || [] ).map( ( v ) => Number( v ).toFixed( 0 ) ).join( ' · ' );
	const tabs = [
		{ name: 'data', title: __( 'Data', 'repeatwright' ) },
		{ name: 'rfm', title: __( 'RFM', 'repeatwright' ) },
		{ name: 'consent', title: __( 'Consent', 'repeatwright' ) },
		{ name: 'recalc', title: __( 'Recalculation', 'repeatwright' ) },
		{ name: 'advanced', title: __( 'Advanced', 'repeatwright' ) },
	];
	return (
		<div className="repeatwright-card repeatwright-settings">
			{ notice && <Notice status={ notice.status } isDismissible onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			<TabPanel tabs={ tabs }>
				{ ( tab ) => (
					<div className="repeatwright-settings__panel">
						{ tab.name === 'data' && <>
							<h3>{ __( 'Counted order statuses', 'repeatwright' ) }</h3>
							{ Object.entries( statuses ).map( ( [ k, l ] ) => <CheckboxControl key={ k } label={ l } checked={ s.statuses.includes( k ) } onChange={ ( v ) => set( 'statuses', v ? [ ...s.statuses, k ] : s.statuses.filter( ( x ) => x !== k ) ) } __nextHasNoMarginBottom /> ) }
							<h3>{ __( 'Exclude roles', 'repeatwright' ) }</h3>
							{ Object.entries( roles ).map( ( [ k, l ] ) => <CheckboxControl key={ k } label={ l } checked={ s.exclude_roles.includes( k ) } onChange={ ( v ) => set( 'exclude_roles', v ? [ ...s.exclude_roles, k ] : s.exclude_roles.filter( ( x ) => x !== k ) ) } __nextHasNoMarginBottom /> ) }
							<TextareaControl label={ __( 'Exclude emails (one per line, @domain.com excludes a domain)', 'repeatwright' ) } value={ s.exclude_emails } onChange={ ( v ) => set( 'exclude_emails', v ) } rows={ 3 } __nextHasNoMarginBottom />
							<ToggleControl label={ __( 'Merge guest orders with registered accounts by email', 'repeatwright' ) } help={ s.merge_guests ? __( 'Guest orders and account orders with the same billing email are one customer.', 'repeatwright' ) : __( 'Accounts only include orders placed while logged in; a guest order placed with the email address of a registered account is not counted. Run a recalculation after changing this.', 'repeatwright' ) } checked={ s.merge_guests } onChange={ ( v ) => set( 'merge_guests', v ) } __nextHasNoMarginBottom />
							<ToggleControl label={ __( 'Count fully refunded orders (spend is always net of refunds)', 'repeatwright' ) } checked={ s.count_refunded_orders } onChange={ ( v ) => set( 'count_refunded_orders', v ) } __nextHasNoMarginBottom />
							{ meta.subscriptions === true && <ToggleControl label={ __( 'Count subscription renewal orders', 'repeatwright' ) } checked={ s.count_renewals } onChange={ ( v ) => set( 'count_renewals', v ) } __nextHasNoMarginBottom /> }
							{ meta.subscriptions === false && <p className="repeatwright-muted">{ __( 'Subscription renewal orders can be counted or left out when WooCommerce Subscriptions is active.', 'repeatwright' ) }</p> }
							<ToggleControl label={ __( 'Repeat rate counts only customers whose first order is inside the selected date range', 'repeatwright' ) } checked={ s.repeat_rate_window } onChange={ ( v ) => set( 'repeat_rate_window', v ) } __nextHasNoMarginBottom />
						</> }
						{ tab.name === 'rfm' && <>
							<SelectControl label={ __( 'Scoring method', 'repeatwright' ) } value={ s.rfm_method } onChange={ ( v ) => set( 'rfm_method', v ) } options={ [ { label: __( 'Quintiles (relative to your customer base)', 'repeatwright' ), value: 'quintile' }, { label: __( 'Fixed thresholds', 'repeatwright' ), value: 'fixed' } ] } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Recency window (days). Customers with no order inside it are “Lost” and excluded from quintiles.', 'repeatwright' ) } value={ s.recency_window } onChange={ ( v ) => set( 'recency_window', Number( v ) ) } __nextHasNoMarginBottom />
							{ s.rfm_method === 'quintile' && th.method === 'quintile' && th.n > 0 && (
								<p className="repeatwright-muted">{ sprintf( __( 'Current cut points from %d customers — recency (days): %s · frequency (orders): %s · monetary: %s', 'repeatwright' ), th.n, fmt( th.r ), fmt( th.f ), fmt( th.m ) ) }</p>
							) }
							{ s.rfm_method === 'fixed' && [ [ 'fixed_recency', __( 'Recency cut points (days since last order, ascending: score 5 ≤ first)', 'repeatwright' ) ], [ 'fixed_frequency', __( 'Frequency cut points (orders, ascending)', 'repeatwright' ) ], [ 'fixed_monetary', __( 'Monetary cut points (lifetime spend, ascending)', 'repeatwright' ) ] ].map( ( [ k, l ] ) => (
								<div key={ k } className="repeatwright-fixed"><label>{ l }</label>{ s[ k ].map( ( v, i ) => <TextControl key={ i } type="number" value={ v } onChange={ ( x ) => setFixed( k, i, x ) } __nextHasNoMarginBottom /> ) }</div>
							) ) }
						</> }
						{ tab.name === 'consent' && <>
							<ToggleControl label={ __( 'Require marketing opt-in before sending segment emails', 'repeatwright' ) } help={ __( 'Enabled by default when the store’s base country is in the EEA (the EU plus Iceland, Liechtenstein and Norway), the United Kingdom or Switzerland. The opt-in is read from the order meta key mailchimp_woocommerce_is_subscribed (written by Mailchimp for WooCommerce), from the keys _wc_marketing_optin and marketing_optin (not written by WooCommerce itself; a checkout field plugin or custom code can write them) or from the repeatwright_order_optin filter.', 'repeatwright' ) } checked={ s.require_optin } onChange={ ( v ) => set( 'require_optin', v ) } __nextHasNoMarginBottom />
							<TextControl label={ __( 'Unsubscribe confirmation text', 'repeatwright' ) } placeholder={ s.unsubscribe_text_default } help={ __( 'Shown after a customer clicks the unsubscribe link. Leave empty for the default.', 'repeatwright' ) } value={ s.unsubscribe_text } onChange={ ( v ) => set( 'unsubscribe_text', v ) } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Emails per minute', 'repeatwright' ) } value={ s.emails_per_minute } onChange={ ( v ) => set( 'emails_per_minute', Number( v ) ) } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Keep email logs and recipient lists for (days)', 'repeatwright' ) } value={ s.log_retention_days } onChange={ ( v ) => set( 'log_retention_days', Number( v ) ) } __nextHasNoMarginBottom />
						</> }
						{ tab.name === 'recalc' && <>
							<TextControl type="time" label={ __( 'Nightly recalculation time (site timezone)', 'repeatwright' ) } value={ s.nightly_time } onChange={ ( v ) => set( 'nightly_time', v ) } __nextHasNoMarginBottom />
							<TextControl type="number" label={ __( 'Orders per batch', 'repeatwright' ) } value={ s.batch_size } onChange={ ( v ) => set( 'batch_size', Number( v ) ) } __nextHasNoMarginBottom />
							<p className="repeatwright-muted">{ meta.next_nightly ? sprintf( __( 'Next nightly run: %s', 'repeatwright' ), meta.next_nightly ) : __( 'Nightly run not scheduled.', 'repeatwright' ) } { meta.queue_stale === true && __( 'Action Scheduler has stale jobs — WP-Cron may not be running.', 'repeatwright' ) }</p>
							<p className="repeatwright-muted">{ __( 'WP-CLI: wp repeatwright recalc run · wp repeatwright segments list · wp repeatwright export --segment=ID --file=out.csv (written to the repeatwright folder in the uploads directory, with a random suffix added to the file name; the command prints the full path. The file contains personal data, delete it when done).', 'repeatwright' ) }</p>
						</> }
						{ tab.name === 'advanced' && <>
							<ToggleControl label={ __( 'Keep customer stats, segments and emails when the plugin is uninstalled', 'repeatwright' ) } checked={ s.keep_data } onChange={ ( v ) => set( 'keep_data', v ) } __nextHasNoMarginBottom />
							<p className="repeatwright-muted">{ __( 'Filters: repeatwright_order_amount, repeatwright_count_order, repeatwright_counted_statuses, repeatwright_order_source, repeatwright_order_optin, repeatwright_segment_key, repeatwright_segment_fields, repeatwright_segment_rules, repeatwright_merge_tags, repeatwright_email_allowed, repeatwright_capability, repeatwright_ltv_buckets, repeatwright_coupon_email_limit. Actions: repeatwright_stats_computed, repeatwright_customer_updated, repeatwright_segment_entered, repeatwright_segment_left, repeatwright_email_sent, repeatwright_unsubscribed. Helper: repeatwright_customer_segment( $email_or_user_id ).', 'repeatwright' ) }</p>
						</> }
					</div>
				) }
			</TabPanel>
			<Button variant="primary" isBusy={ saving } disabled={ saving } onClick={ save }>{ __( 'Save settings', 'repeatwright' ) }</Button>
		</div>
	);
}
