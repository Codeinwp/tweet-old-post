<template>
  <div class="tab-view rop-queue-tab-container">
    <div
      class="panel-body"
      :class="'rop-tab-state-'+is_loading"
    >
      <div
        v-if="! start_status"
        class="columns"
      >
        <div class="column col-12 text-center empty-container">
          <div class="empty-icon">
            <i class="fa fa-3x fa-info-circle" />
          </div>
          <p class="empty-title h5">
            {{ labels.sharing_not_started }}
          </p>
          <p class="empty-subtitle">
            {{ labels.sharing_not_started_desc }}
          </p>
        </div>
      </div>

      <div v-else-if="start_status && queueCount > 0 ">
        <div
          v-if="! is_business_and_higher"
          class="columns py-2"
        >
          <div class="column text-center">
            <p class="upsell">
              <i class="fa fa-lock" /> <span v-html="labels.business_or_higher_only" />
            </p>
          </div>
        </div>

        <!-- When sharing is started but we  have the business plan. -->
        <div class="d-inline-block mt-2 column col-8">
          <p class="text-gray info-paragraph">
            <i class="fa fa-info-circle" /> {{ labels.queue_desc }}
          </p>
        </div>
        <div
          v-if="start_status"
          class="d-inline-block mt-2 column col-4 float-right text-right"
        >
          <button
            class="btn btn-secondary"
            @click="refreshQueue(true)"
          >
            <i
              v-if="!is_loading"
              class="fa fa-refresh"
            />
            <i
              v-else
              class="fa fa-spinner fa-spin"
            />
            {{ labels.refresh_btn }}
          </button>
        </div>
      </div>
      <div
        v-else-if="start_status && queueCount === 0"
        class="empty"
      >
        <div class="empty-icon">
          <i class="fa fa-3x fa-info-circle" />
        </div>
        <p class="empty-title h5">
          {{ labels.no_posts }}
        </p>
        <p
          class="empty-subtitle"
          v-html="labels.no_posts_desc"
        />
      </div>
      <div
        v-if="start_status && queueCount > 0"
        class="columns"
      >
        <div class="column col-12 text-left">
          <template v-for="( { data, key, heading }, index ) in lines">
            <h4
              v-if="heading"
              :key="'time-' + key"
              class="rop-queue-time"
              :class="{ 'rop-queue-next': index === 0 }"
            >
              {{ data.post_data.date }}
              <span
                v-if="index === 0"
                class="label label-rounded label-primary"
              >{{ labels.next_share }}</span>
              <small>{{ heading }}</small>
            </h4>
            <queue-card
              :key="key"
              :card_data="data.post_data"
              :enabled="is_business_and_higher"
            />
          </template>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
	import QueueCard from './reusables/queue-card.vue'
	import { describeGroup, groupByTime } from '../models/rop_queue_groups.js'

	export default {
		name: 'QueueView',
		components: {
			QueueCard
		},
		data: function () {
			return {
				is_loading: false,
				labels: this.$store.state.labels.queue,
				upsell_link: ropApiSettings.upsell_link,
			}
		},
		computed: {
			queueCount: function () {
				return Object.keys(this.$store.state.queue).length
			},
			queue: function () {
				return this.$store.state.queue
			},
			/**
			 * The entries in their order. The first one of each share time has the heading of its group.
			 *
			 * The keys follow an entry when the queue changes, so that an open editor keeps its draft.
			 *
			 * @return {{data: {time: number, post_id: number, post_data: Object}, key: string, heading: string}[]}
			 */
			lines: function () {
				/** @type {Record<string, number>} */
				const seen = {};
				const lines = [];
				for (const group of groupByTime(Object.values(this.queue))) {
					group.forEach((data, index) => {
						const key = data.post_data.account_id + '-' + data.post_id + '-' + data.time;
						seen[key] = (seen[key] || 0) + 1;
						lines.push({data, key: key + '-' + seen[key], heading: index ? '' : describeGroup(group, this.labels)});
					});
				}
				return lines;
			},
			start_status: function () {
				return this.$store.state.cron_status.current_status
			},
			is_business_and_higher: function () {
				return (this.$store.state.license > 1 && this.$store.state.license !== 7)
			},
		},
		watch: {
			start_status: function (new_val) {
				this.refreshQueue();
			}
		},
		mounted: function () {
			if (this.start_status) {
				this.refreshQueue( false );
			}
		},
		methods: {
			refreshQueue: function (force) {
				if (this.is_loading) {
					this.$log.warn('Request in progress...Bail');
					return;
				}
				this.$store.state.queue = [];
				this.is_loading = true;
				this.$store.dispatch('fetchAJAXPromise', {req: 'get_queue', data: {force: force}}).then(response => {
					this.is_loading = false;
					this.$store.dispatch('fetchAJAX', {req: 'manage_cron'});
				}, error => {
					this.is_loading = false;
					this.$log.error('Got nothing from server. Prompt user to check internet connection and try again', error)
				})
			}
		}
	}
</script>

<style scoped>
	#rop_core .rop-queue-time {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 4px 12px;
		margin: 28px 0 0;
		padding-bottom: 10px;
		border-bottom: 2px solid #1d2327;
		font-size: 16px;
		font-weight: 600;
	}

	#rop_core .rop-queue-time.rop-queue-next {
		border-color: #135e96;
	}

	#rop_core .rop-queue-time .label {
		background: #135e96;
		font-size: 13px;
	}

	.rop-queue-time small {
		font-size: 14px;
		font-weight: 400;
	}
</style>
