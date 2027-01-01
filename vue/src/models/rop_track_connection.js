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
		await window.tiTrk?.uploadEvents()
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
 * Identify the connected accounts of a network, with the time of their sign-in.
 *
 * @param {Object} services The authenticated services.
 * @param {string} network  The network key.
 * @returns {string[]}
 */
const signedInAccounts = ( services, network ) => Object.entries( services )
	.filter( ( [ , service ] ) => service.service === network )
	.flatMap( ( [ id, service ] ) => Object.values( service.available_accounts ?? {} ).map( ( account ) => `${ id } ${ account.id } ${ account.created }` ) )

/**
 * Remember a sign-in that leaves the dashboard, to count its result when the user is back.
 *
 * @param {string} network  The network key.
 * @param {Object} services The authenticated services.
 */
export const rememberSignIn = ( network, services ) => {
	if ( ! ropApiSettings.tracking ) {
		return
	}
	try {
		window.sessionStorage.setItem( PENDING_SIGN_IN_KEY, JSON.stringify( { network, before: signedInAccounts( services, network ) } ) )
	} catch ( e ) {
		console.warn( e )
	}
}

/**
 * Count the result of a sign-in that left the dashboard.
 *
 * @param {Object} services The authenticated services, as the server has them now.
 */
export const trackReturnFromSignIn = ( services ) => {
	try {
		const pending = JSON.parse( window.sessionStorage.getItem( PENDING_SIGN_IN_KEY ) )
		if ( ! pending ) {
			return
		}
		window.sessionStorage.removeItem( PENDING_SIGN_IN_KEY )
		if ( signedInAccounts( services, pending.network ).some( ( account ) => ! pending.before.includes( account ) ) ) {
			trackAddedAccount( pending.network )
		} else {
			trackFailedAccount( pending.network, 'refused' )
		}
	} catch ( e ) {
		console.warn( e )
	}
}
