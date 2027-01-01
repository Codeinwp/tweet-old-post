<template>
  <div
    v-if="upgrade"
    class="columns"
  >
    <div class="column text-center">
      <p class="upsell">
        <i class="fa fa-lock" /> {{ text }} <a
          :href="upgrade.link"
          target="_blank"
          @click="trackClick"
        >{{ linkText }}</a>
      </p>
    </div>
  </div>
</template>

<script>
	import { sprintf } from 'sprintf-js'
	import { getUpgrade, getUpgradeText, trackUpgrade } from '../../models/rop_upgrades.js'

	// The places counted on each open screen, so that a line that comes and goes counts once per visit.
	const counted = new WeakMap()

	export default {
		name: 'UpgradeLine',
		props: {
			place: {
				type: String,
				required: true
			},
			feature: {
				type: String,
				required: true
			}
		},
		computed: {
			upgrade() {
				return getUpgrade( this.place )
			},
			text() {
				return getUpgradeText( this.place, this.feature )
			},
			linkText() {
				return sprintf( this.$store.state.labels.upgrades.link, this.upgrade.plan )
			}
		},
		mounted() {
			const places = counted.get( this.$parent ) || new Set()
			if ( ! this.upgrade || places.has( this.place ) ) {
				return
			}
			counted.set( this.$parent, places.add( this.place ) )
			trackUpgrade( 'upgrade-message-opened', this.place )
		},
		methods: {
			trackClick() {
				trackUpgrade( 'upgrade-link-clicked', this.place )
			}
		}
	}
</script>
