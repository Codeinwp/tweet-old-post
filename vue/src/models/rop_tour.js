/* global jQuery, ajaxurl, ropApiSettings */
import Vue from 'vue'

/**
 * Remember for this user that a pointer was closed.
 *
 * @param {string} pointer Pointer name.
 */
const dismiss = ( pointer ) => jQuery.post( ajaxurl, { action: 'dismiss-wp-pointer', pointer } )

/**
 * Show the tour of a new site: connect an account, choose how often to share, start sharing.
 *
 * @param {import('vuex').Store} store The dashboard store.
 */
export default function startTour( store ) {
	if ( ! ropApiSettings.tour ) {
		return
	}

	const $ = jQuery
	const tour = Vue.observable( { over: false, ...ropApiSettings.tour } )
	const places = {
		connect: { target: '#rop-add-account-button', position: { edge: 'bottom', align: 'left' } },
		interval: {
			tab: tour.interval_tab,
			target: 'schedule' === tour.interval_tab ? '#interval_r' : '#default_interval',
			position: { edge: 'top', align: 'left' }
		},
		start: { target: '#rop_start_stop_btn', position: { edge: 'right', align: 'left' } }
	}
	const has = ( values ) => Object.keys( values ).length > 0
	const isLoaded = ( state ) => has( state.generalSettings ) && ( 'schedule' !== tour.interval_tab || has( state.activeSchedule ) )
	let step = ''
	let opened = null

	const findStep = ( state ) => {
		if ( tour.over || ! state.hide_preloading ) {
			return ''
		}
		if ( ! has( state.authenticatedServices ) ) {
			return 'connect'
		}
		if ( ! has( state.activeAccounts ) ) {
			return '' // The next steps need an account that is switched on.
		}
		return tour.interval_seen ? 'start' : 'interval'
	}

	const finish = () => {
		tour.over = true
		dismiss( 'rop-tour' )
	}

	const next = () => {
		// The tour leaves the tab, so keep the time that was entered.
		$( '#rop_core .panel-footer .btn-primary' ).trigger( 'click' )
		tour.interval_seen = true
		dismiss( 'rop-tour-interval' )
	}

	const show = () => {
		opened?.pointer( 'destroy' )
		opened = null

		const place = places[ step ]
		const target = $( place?.target )
		if ( ! target.length || ( 'interval' === step && ! isLoaded( store.state ) ) ) {
			return // Another tab is open, or its values are still loading.
		}

		const { title, text } = tour.steps[ step ]
		const number = Object.keys( places ).indexOf( step ) + 1
		const button = ( label, className, onClick ) => $( '<a href="#" />' ).addClass( className ).text( label ).on( 'click', ( event ) => {
			event.preventDefault()
			onClick()
		} )
		opened = target.pointer( {
			pointerClass: 'wp-pointer rop-pointer',
			position: place.position,
			content: $( '<div />' ).append( $( '<h3 />' ).text( title ), $( '<p />' ).text( text ), $( '<p />' ).text( `${ number } / 3` ) ).html(),
			buttons: () => $( '<div class="rop-pointer-buttons" />' ).append(
				button( tour.dismiss, 'close', finish ),
				'interval' === step ? button( tour.next, 'button button-primary next', next ) : ''
			)
		} )
		opened.pointer( 'open' )
		target[ 0 ].scrollIntoView( { block: 'center' } )
	}

	store.watch(
		( state ) => [ findStep( state ), state.page.view, isLoaded( state ) ].join(),
		() => {
			const previous = step
			step = findStep( store.state )
			if ( step !== previous && places[ step ]?.tab ) {
				store.commit( 'setTabView', places[ step ].tab )
			}
			Vue.nextTick( show )
		}
	)
	store.watch( ( state ) => state.cron_status.current_status, ( sharing ) => sharing && ! tour.over && finish() )
}
