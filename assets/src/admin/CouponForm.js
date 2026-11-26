import { useState } from '@wordpress/element';
import { Button, SelectControl, TextControl, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import data from './api';

export default function CouponForm( { count, onSubmit } ) {
	const [ c, setC ] = useState( { code: '', type: 'percent', amount: 10, expires: '', free_shipping: false, usage_limit_per_user: 1 } );
	const set = ( k, v ) => setC( ( x ) => ( { ...x, [ k ]: v } ) );
	return (
		<div className="repeatwright-coupon-form">
			<p className="repeatwright-muted">{ sprintf( __( 'A WooCommerce coupon restricted to the email addresses of these %1$d customers. Repeatwright adds at most %2$d addresses to one coupon.', 'repeatwright' ), count, data.couponEmailLimit || 500 ) }</p>
			<TextControl label={ __( 'Code (blank = generated)', 'repeatwright' ) } value={ c.code } onChange={ ( v ) => set( 'code', v ) } __nextHasNoMarginBottom />
			<SelectControl label={ __( 'Type', 'repeatwright' ) } value={ c.type } onChange={ ( v ) => set( 'type', v ) } options={ [ { label: __( 'Percentage', 'repeatwright' ), value: 'percent' }, { label: __( 'Fixed cart amount', 'repeatwright' ), value: 'fixed_cart' } ] } __nextHasNoMarginBottom />
			<TextControl type="number" label={ __( 'Amount', 'repeatwright' ) } value={ c.amount } onChange={ ( v ) => set( 'amount', v ) } __nextHasNoMarginBottom />
			<TextControl type="date" label={ __( 'Expires', 'repeatwright' ) } value={ c.expires } onChange={ ( v ) => set( 'expires', v ) } __nextHasNoMarginBottom />
			<ToggleControl label={ __( 'Free shipping', 'repeatwright' ) } checked={ c.free_shipping } onChange={ ( v ) => set( 'free_shipping', v ) } __nextHasNoMarginBottom />
			<Button variant="primary" onClick={ () => onSubmit( c ) }>{ __( 'Create coupon', 'repeatwright' ) }</Button>
		</div>
	);
}
