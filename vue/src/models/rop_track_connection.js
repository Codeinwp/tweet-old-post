// Remembers a sign-in that leaves the dashboard, until the user is back.
const PENDING_SIGN_IN_KEY = 'rop_pending_sign_in'

/**
 * Send a tracking event about connecting an account. The tracker only exists with the user's permission.
 *
 * @param {Object} event The event.
 * @returns {Promise<void>}
 */
const track = async ( event ) => {
	try {
		window.tiTrk?.with( 'tweet' )?.add( { featureComponent: 'sign-in-btn', ...event } )
		// The dashboard reloads after this, so a slow tracking server must not hold it up.
		await Promise.race( [ window.tiTrk?.uploadEvents(), new Promise( ( resolve ) => setTimeout( resolve, 2000 ) ) ] )
	} catch ( e ) {
		console.warn( e )
	}
}

/**
 * Track a connected account.
 *
 * @param {string} network The network name.
 * @returns {Promise<void>}
 */
export const trackAddedAccount = ( network ) => track( { feature: 'add-account', featureValue: network.toLowerCase() } )

/**
 * Track a failed connection. Never add the error text of the network, it can hold names or keys.
 *
 * @param {string}                                                            network The network name.
 * @param {'window_closed'|'refused'|'no_page'|'missing_field'|'server_error'} reason  The general reason.
 * @returns {Promise<void>}
 */
export const trackFailedAccount = ( network, reason ) => track( { feature: 'add-account-failed', featureValue: network.toLowerCase(), featureData: { reason } } )

/**
 * Remember a sign-in that leaves the dashboard, to count its result when the user is back.
 *
 * @param {string} network The network key.
 */
export const rememberSignIn = ( network ) => {
	try {
		if ( window.tiTrk?.getProductConsent( 'tweet' ) ) {
			window.sessionStorage.setItem( PENDING_SIGN_IN_KEY, network )
		}
	} catch ( e ) {
		console.warn( e )
	}
}

/**
 * Count the result of a sign-in that left the dashboard. The server adds rop_connected to the address when it stored the account.
 */
export const trackReturnFromSignIn = () => {
	try {
		const network = window.sessionStorage.getItem( PENDING_SIGN_IN_KEY )
		if ( ! network ) {
			return
		}
		window.sessionStorage.removeItem( PENDING_SIGN_IN_KEY )
		if ( new URLSearchParams( window.location.search ).has( 'rop_connected' ) ) {
			trackAddedAccount( network )
		} else {
			trackFailedAccount( network, 'refused' )
		}
	} catch ( e ) {
		console.warn( e )
	}
}
