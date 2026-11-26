import { createRoot, render } from '@wordpress/element';
import App from './App';

const mount = document.getElementById( 'repeatwright-app' );
if ( mount ) {
	if ( createRoot ) {
		createRoot( mount ).render( <App initialTab={ mount.dataset.tab } /> );
	} else {
		render( <App initialTab={ mount.dataset.tab } />, mount );
	}
}
