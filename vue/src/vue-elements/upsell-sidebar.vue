<template>
  <div id="rop-upsell-box">
    <div
      v-if="license < 1 "
      class="card rop-upsell-pro-card"
    >
      <a
        :href="upgradeLink"
        target="_blank"
        @click="trackClick"
      >
        <img
          class="img-responsive"
          :src="to_pro_upsell"
          :alt="labels.upgrade_pro_cta"
        >
      </a>
    </div>
    <div
      v-if="license === 1 || license === 7 "
      class="card rop-upsell-business-card"
    >
      <a
        :href="upgradeLink"
        target="_blank"
        @click="trackClick"
      >
        <img
          class="img-responsive"
          :src="to_business_upsell"
          :alt="labels.upgrade_biz_cta"
        >
      </a>
    </div>
  </div>
</template>

<script>
	import { getUpgrade, trackUpgrade } from '../models/rop_upgrades.js'

	export default {
		name: "UpsellSidebar",
		data: function () {
			return {
				license: this.$store.state.license,
				upgradeLink: getUpgrade( 'sidebar' )?.link,
				to_pro_upsell: ROP_ASSETS_URL + 'img/to_pro.png',
				labels: this.$store.state.labels.general,
				to_business_upsell: ROP_ASSETS_URL + 'img/to_business.png',
			}
		},
		methods: {
			trackClick() {
				trackUpgrade( 'upgrade-link-clicked', 'sidebar' )
			}
		}
	}
</script>

<style scoped>
	#rop-upsell-box{
		margin-top:20px;
	}
	#rop_core .rop-upsell-business-card,
	#rop_core .rop-upsell-pro-card {
		padding: 0;
	}
</style>