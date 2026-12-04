/**
 * The OpenGunstore admin: one script on Home, Features and Settings; the page
 * says which view (data-view on the mount point).
 */
import { createRoot } from '@wordpress/element';
import Home from './home';
import Features from './features';
import Settings from './settings';
import './index.scss';

const VIEWS = { home: Home, features: Features, settings: Settings };

const mount = document.getElementById( 'opengunstore-admin' );
if ( mount ) {
	const View = VIEWS[ mount.dataset.view ] || Settings;
	createRoot( mount ).render( <View /> );
}
