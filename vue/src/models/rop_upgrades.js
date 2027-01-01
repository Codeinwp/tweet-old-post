/* global ropApiSettings */
import { sprintf } from 'sprintf-js'

/**
 * The plan that unlocks a place, and the link to it.
 *
 * @param {string} place A place, such as "custom-schedule" or "network-gmb".
 * @returns {{plan: string, link: string}|undefined} Undefined when the current plan includes it.
 */
export const getUpgrade = ( place ) => ropApiSettings.upgrades.places[ place ]

/**
 * The sentence that names the plan for a locked feature.
 *
 * @param {string} place   A place.
 * @param {string} feature The feature name shown to the user.
 * @returns {string}
 */
export const getUpgradeText = ( place, feature ) => sprintf( ropApiSettings.labels.upgrades.line, feature, getUpgrade( place )?.plan )

/**
 * Track an upgrade message, on sites that agreed to usage tracking.
 *
 * @param {'upgrade-message-opened'|'upgrade-link-clicked'} feature What happened.
 * @param {string}                                          place   Where it happened.
 */
export const trackUpgrade = ( feature, place ) => {
	window.tiTrk?.with( 'tweet' )?.add( { feature, featureComponent: place, featureValue: ropApiSettings.license_type } )
	window.tiTrk?.uploadEvents()
}
