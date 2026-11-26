import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const data = window.repeatwrightData || {};

apiFetch.use( apiFetch.createRootURLMiddleware( data.restUrl ? data.restUrl.replace( /repeatwright\/v1\/?$/, '' ) : '/wp-json/' ) );
apiFetch.use( apiFetch.createNonceMiddleware( data.nonce || '' ) );

const base = "/repeatwright/v1";

function qs( query ) {
	if ( ! query ) {
		return '';
	}
	const params = new URLSearchParams();
	Object.entries( query ).forEach( ( [ k, v ] ) => {
		if ( v === undefined || v === null || v === '' || ( Array.isArray( v ) && ! v.length ) ) {
			return;
		}
		params.set( k, Array.isArray( v ) ? v.join( ',' ) : v );
	} );
	const s = params.toString();
	return s ? '?' + s : '';
}

export const api = {
	get: ( path, query ) => apiFetch( { path: base + path + qs( query ) } ),
	post: ( path, body ) => apiFetch( { path: base + path, method: 'POST', data: body || {} } ),
	patch: ( path, body ) => apiFetch( { path: base + path, method: 'PATCH', data: body || {} } ),
	del: ( path ) => apiFetch( { path: base + path, method: 'DELETE' } ),
	// CSV downloads go through admin-post.php (nonce + capability checked server-side), not REST.
	segmentExportUrl: ( id ) => data.adminPostUrl + qs( { action: 'repeatwright_export_segment', segment: id, _wpnonce: data.exportNonce } ),
	exportUrl: ( query ) => data.adminPostUrl + qs( { ...query, action: 'repeatwright_export_customers', _wpnonce: data.exportNonce } ),
};

export function relative( datetime ) {
	if ( ! datetime ) {
		return '';
	}
	const then = typeof datetime === 'number' ? datetime * 1000 : new Date( /[TZ]/.test( datetime ) ? datetime : datetime.replace( ' ', 'T' ) + 'Z' ).getTime();
	const diff = Math.max( 0, Date.now() - then ) / 1000;
	if ( diff < 60 ) {
		return 'just now';
	}
	if ( diff < 3600 ) {
		return Math.round( diff / 60 ) + ' min ago';
	}
	if ( diff < 86400 ) {
		return Math.round( diff / 3600 ) + ' h ago';
	}
	return Math.round( diff / 86400 ) + ' d ago';
}

export default data;


export function money( value ) {
	const n = Number( value || 0 );
	const d = Number( data.decimals ?? 2 );
	return ( data.symbol || '$' ) + n.toLocaleString( undefined, { minimumFractionDigits: d, maximumFractionDigits: d } );
}
export function num( value ) {
	return Number( value || 0 ).toLocaleString();
}
export function segmentLabel( key ) {
	return ( data.segments || {} )[ key ] || key || '—';
}
export function tabUrl( tab, extra ) {
	const u = new URL( data.pageUrl, window.location.origin );
	u.searchParams.set( 'tab', tab );
	Object.entries( extra || {} ).forEach( ( [ k, v ] ) => u.searchParams.set( k, v ) );
	return u.toString();
}

/**
 * Copy text to the clipboard. The Clipboard API only exists on HTTPS (and localhost), so plain-HTTP admins fall back
 * to a hidden textarea and execCommand.
 *
 * @param {string} text Text to copy.
 */
export async function copyText( text ) {
	if ( window.isSecureContext && navigator.clipboard ) {
		try {
			await navigator.clipboard.writeText( text );
			return;
		} catch ( e ) {
			// Permission denied or document not focused: try the fallback below.
		}
	}
	const el = document.createElement( 'textarea' );
	el.value = text;
	el.setAttribute( 'readonly', '' );
	el.style.position = 'fixed';
	el.style.opacity = '0';
	document.body.appendChild( el );
	el.select();
	let copied = false;
	try {
		copied = document.execCommand( 'copy' );
	} catch ( e ) {
		copied = false;
	}
	document.body.removeChild( el );
	if ( ! copied ) {
		throw new Error( __( 'Your browser did not allow copying to the clipboard. Export the list as CSV instead.', 'repeatwright' ) );
	}
}
