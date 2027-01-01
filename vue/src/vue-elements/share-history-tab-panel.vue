<template>
  <div class="tab-view rop-share-history">
    <div class="panel-body">
      <p class="text-gray info-paragraph mt-2">
        <i class="fa fa-info-circle" /> {{ labels.description }}
      </p>

      <p
        v-if="failed"
        class="toast toast-error"
        role="alert"
      >
        {{ labels.load_error }}
        <button
          class="btn btn-sm btn-secondary"
          @click="load(nextPage)"
        >
          {{ labels.try_again }}
        </button>
      </p>

      <div
        v-if="!loaded && !failed"
        class="empty"
      >
        <div class="empty-icon">
          <i class="fa fa-3x fa-spinner fa-spin" />
        </div>
      </div>

      <div
        v-else-if="loaded && !hasShares"
        class="empty"
      >
        <div class="empty-icon">
          <i class="fa fa-3x fa-info-circle" />
        </div>
        <p class="empty-title h5">
          {{ labels.no_shares }}
        </p>
        <p class="empty-subtitle">
          {{ labels.no_shares_desc }}
        </p>
      </div>

      <template v-else-if="loaded">
        <div class="rop-share-history-filters">
          <select
            v-model="account"
            class="form-select"
            :aria-label="labels.account"
            @change="load(1)"
          >
            <option value="">
              {{ labels.all_accounts }}
            </option>
            <option
              v-for="item in accounts"
              :key="item.id"
              :value="item.id"
            >
              {{ item.name }}
            </option>
          </select>
          <select
            v-model="result"
            class="form-select"
            :aria-label="labels.result"
            @change="load(1)"
          >
            <option value="">
              {{ labels.all_results }}
            </option>
            <option value="success">
              {{ labels.success }}
            </option>
            <option value="error">
              {{ labels.error }}
            </option>
          </select>
        </div>

        <div class="rop-share-history-scroll">
          <table class="table rop-share-history-accounts">
            <thead>
              <tr>
                <th>{{ labels.account }}</th>
                <th>{{ labels.success }}</th>
                <th>{{ labels.error }}</th>
                <th>{{ labels.last_success }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="item in accounts"
                :key="item.id"
              >
                <td><b>{{ item.name }}</b></td>
                <td>{{ item.shared }}</td>
                <td>{{ item.failed }}</td>
                <td>{{ item.last_success || '–' }}</td>
              </tr>
            </tbody>
          </table>

          <p
            v-if="records.length === 0 && !isLoading && !failed"
            class="empty-title h5 text-center"
          >
            {{ labels.no_matches }}
          </p>
          <table
            v-else-if="records.length"
            class="table rop-share-history-records"
          >
            <thead>
              <tr>
                <th>{{ labels.when }}</th>
                <th>{{ labels.post }}</th>
                <th>{{ labels.account }}</th>
                <th>{{ labels.how }}</th>
                <th>{{ labels.result }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(record, index) in records"
                :key="index"
              >
                <td>{{ record.when }}</td>
                <td>{{ record.post }}</td>
                <td>{{ record.account }}</td>
                <td>{{ labels.sources[record.source] }}</td>
                <td>
                  <span
                    class="rop-share-result"
                    :class="record.success ? 'is-success' : 'is-error'"
                  >{{ record.success ? labels.success : labels.error }}</span>
                  {{ record.error }}
                  <a
                    v-if="record.url"
                    :href="record.url"
                    target="_blank"
                    rel="noopener noreferrer"
                  >{{ labels.view_post }}</a>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div
          v-if="hasMore"
          class="text-center my-2 py-2"
        >
          <button
            class="btn btn-secondary"
            :disabled="isLoading"
            @click="load(page + 1)"
          >
            <i
              v-if="isLoading"
              class="fa fa-spinner fa-spin"
            />
            {{ labels.show_more }}
          </button>
        </div>
      </template>
    </div>
  </div>
</template>

<script>
	export default {
		name: 'ShareHistoryView',
		data: function () {
			return {
				labels: this.$store.state.labels.share_history,
				account: '',
				result: '',
				page: 1,
				nextPage: 1,
				accounts: [],
				records: [],
				hasMore: false,
				loaded: false,
				failed: false,
				isLoading: false,
				lastRequest: 0,
			}
		},
		computed: {
			hasShares: function () {
				return this.accounts.some(item => item.shared + item.failed > 0 || item.last_success);
			},
		},
		mounted: function () {
			this.load(1);
		},
		methods: {
			/**
			 * Load a page of shares: the first one replaces the list, the next ones are added to it.
			 *
			 * @param {number} page The page, from 1.
			 */
			load(page) {
				const request = ++this.lastRequest;
				this.isLoading = true;
				this.failed = false;
				this.nextPage = page;
				if (1 === page) {
					// The rows of the old filter must not stay under the new one.
					this.records = [];
					this.hasMore = false;
				}
				this.$store.dispatch('fetchAJAXPromise', {
					req: 'get_share_history',
					updateState: false,
					data: {account: this.account, result: this.result, page},
				}).then(response => {
					// A filter was changed in the meantime, so this answer is for the old one.
					if (request !== this.lastRequest) {
						return;
					}
					this.page = page;
					this.accounts = response.accounts;
					this.records = 1 === page ? response.records : this.records.concat(response.records);
					this.hasMore = response.has_more;
					this.loaded = true;
					this.isLoading = false;
				}, () => {
					if (request === this.lastRequest) {
						this.isLoading = false;
						this.failed = true;
					}
				});
			},
		},
	}
</script>

<style scoped>
	.rop-share-history-filters {
		display: flex;
		flex-wrap: wrap;
		gap: 10px;
		margin: 10px 0 20px;
	}

	#rop_core .rop-share-history-filters .form-select {
		width: auto;
		min-width: 180px;
		max-width: 100%;
	}

	.rop-share-history-scroll {
		overflow-x: auto;
	}

	.rop-share-history-accounts {
		margin-bottom: 30px;
	}

	.rop-share-result {
		display: inline-block;
		padding: 0 10px;
		border-radius: 12px;
	}

	.rop-share-result.is-success {
		background-color: #d9efd9;
		color: #1e5c1e;
	}

	.rop-share-result.is-error {
		background-color: #f9dcdc;
		color: #8a1f1f;
	}
</style>
