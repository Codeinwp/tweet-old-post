<template>
  <div class="rop-queue-line">
    <p class="rop-queue-account">
      <i
        class="service fa fa-fw"
        :class="iconClass( card_data.account_id )"
        aria-hidden="true"
      />
      <b>{{ accountName }}</b>
    </p>

    <div
      v-if="!edit"
      class="rop-queue-post-content"
    >
      <template v-if="content.post_with_image || is_instagram_account">
        <img
          v-if="content.post_image"
          :src="( content.mimetype.type.indexOf('image') > -1 ? content.post_image : video_placeholder )"
          class="rop-queue-picture"
          alt=""
        >
        <span
          v-else
          class="rop-queue-picture text-gray"
        >{{ labels.queue_no_image }}</span>
      </template>
      <div class="rop-queue-text">
        <p
          ref="text"
          class="rop-queue-content"
          :class="{ 'rop-queue-short': ! show_all }"
        >
          <span>{{ content.content }}</span>
          <strong v-if="content.hashtags"> {{ content.hashtags }}</strong>
        </p>
        <button
          v-if="is_long"
          type="button"
          class="btn btn-link btn-sm rop-queue-show-all"
          :aria-expanded="String( show_all )"
          @click="show_all = ! show_all"
        >
          {{ show_all ? labels.show_less : labels.show_all }}
        </button>
      </div>
    </div>

    <div
      v-if="!edit"
      ref="actions"
      class="rop-queue-actions"
      @keydown.esc="closeMenu( true )"
      @focusout="leaveMenu"
    >
      <button
        ref="more"
        type="button"
        class="btn btn-link btn-sm rop-queue-more"
        :aria-label="labelFor( labels.more_actions_for )"
        :aria-expanded="String( menu )"
        @click="menu = ! menu"
      >
        <i
          class="fa"
          :class="is_loading ? 'fa-spinner fa-spin' : 'fa-ellipsis-h'"
          aria-hidden="true"
        /> {{ labels.more }}
      </button>
      <ul
        v-if="menu"
        class="rop-queue-menu"
      >
        <li>
          <button
            type="button"
            :disabled="! enabled"
            @click="openEditor"
          >
            <i
              class="fa fa-fw fa-pencil"
              aria-hidden="true"
            />
            <span>{{ labels.edit_share }}</span>
          </button>
        </li>
        <li>
          <button
            type="button"
            :disabled="! enabled"
            @click="skipPost(card_data.account_id, card_data.post_id)"
          >
            <i
              class="fa fa-fw fa-step-forward"
              aria-hidden="true"
            />
            <span>{{ labels.skip_btn_queue }} <small>{{ labels.skip_desc }}</small></span>
          </button>
        </li>
        <li>
          <button
            type="button"
            :disabled="! enabled"
            @click="blockPost(card_data.account_id, card_data.post_id)"
          >
            <i
              class="fa fa-fw fa-ban"
              aria-hidden="true"
            />
            <span>{{ labels.block_btn_queue }} <small>{{ labels.block_desc }}</small></span>
          </button>
        </li>
        <li v-if="card_data.post_id">
          <a
            :href="editPostLink"
            target="_blank"
            rel="noopener noreferrer"
          >
            <i
              class="fa fa-fw fa-external-link"
              aria-hidden="true"
            />
            <span>{{ labels.open_post }}</span>
          </a>
        </li>
        <li v-if="content.post_url">
          <a
            :href="content.post_url"
            target="_blank"
            rel="noopener noreferrer"
          >
            <i
              class="fa fa-fw fa-link"
              aria-hidden="true"
            />
            <span>{{ labels.link_title }} <small>{{ labels.link_shortned_start }} {{ content.short_url_service || 'permalink' }}</small></span>
          </a>
        </li>
      </ul>
    </div>

    <div
      v-else
      ref="editor"
      class="form-group rop-queue-editor"
      role="group"
      :aria-label="labelFor( labels.edit_share_for )"
    >
      <div
        v-if="content.post_with_image || is_instagram_account"
        class="mb-2"
      >
        <label
          class="form-label"
          :for="'rop-queue-image-' + _uid"
        >{{ labels.queue_image }}</label>
        <div class="input-group">
          <span class="input-group-addon"><i class="fa fa-file-image-o" /></span>
          <input
            :id="'rop-queue-image-' + _uid"
            type="text"
            class="form-input"
            :value="content.post_image"
            readonly
          >
          <button
            class="btn btn-primary input-group-btn tooltip"
            :data-tooltip="labels.upload_image"
            @click="uploadImage"
          >
            <i
              class="fa fa-upload"
              aria-hidden="true"
            />
          </button>
          <button
            class="btn btn-danger input-group-btn tooltip"
            :data-tooltip="labels.remove_image"
            @click="removeImage"
          >
            <i
              class="fa fa-remove"
              aria-hidden="true"
            />
          </button>
        </div>
      </div>
      <div class="mb-2">
        <label
          class="form-label"
          :for="'rop-queue-text-' + _uid"
        >{{ labels.queue_content }}</label>
        <textarea
          :id="'rop-queue-text-' + _uid"
          ref="caption"
          class="form-input"
          placeholder=""
          rows="3"
          @input="checkCount"
        >{{ content.content }}</textarea>
      </div>
      <button
        type="button"
        class="btn btn-sm btn-primary"
        :disabled="! enabled"
        @click="saveChanges(card_data.account_id, card_data.post_id)"
      >
        <i
          class="fa"
          :class="is_loading === 'edit' ? 'fa-spinner fa-spin' : 'fa-check'"
          aria-hidden="true"
        />
        {{ labels.save_edit }}
      </button>
      <button
        type="button"
        class="btn btn-sm btn-secondary"
        @click="closeEditor"
      >
        {{ labels.cancel_edit }}
      </button>
    </div>
  </div>
</template>

<script>
	/* global wp */

	export default {
		name: 'QueueCard',
		props: {
			enabled: {
				default: false,
				type: Boolean
			},
			card_data: {
				default: {},
				type: Object
			}
		},
		data: function () {
			return {
				edit: false,
				menu: false,
				show_all: false,
				is_long: false,
				labels: this.$store.state.labels.queue,
				video_placeholder: ROP_ASSETS_URL + 'img/video_placeholder.jpg',
				is_loading: false,
				post_edit: {}
			}
		},
		computed: {
			content: function () {
				if (typeof this.card_data.content !== 'undefined') {
					return this.card_data.content
				}
				return {}
			},
			editPostLink: function () {
				const base = (ropApiSettings.dashboard || '').split('admin.php')[0];
				return base + 'post.php?post=' + this.card_data.post_id + '&action=edit';
			},
			active_accounts: function () {
				return this.$store.state.activeAccounts
			},
			allAccounts: function(){

                    const all_accounts = {};
                                
                    const services = this.$store.state.authenticatedServices;

                        for (const key in services) {
                            if (!services.hasOwnProperty(key)) {
                                continue;
                            }
                            const service = services[key];

                            for (const account_id in service.available_accounts) {
                                if (!service.available_accounts.hasOwnProperty(account_id)) {
                                    continue;
                                }
                                all_accounts[account_id] = service.available_accounts[account_id];
                            }
                        }
                    return all_accounts;
            },
            is_instagram_account: function(){
                return this.allAccounts[this.card_data.account_id]?.account_type === 'instagram_account';
            },
			accountName: function () {
				return this.active_accounts[this.card_data.account_id]?.user || '';
			},
		},
		watch: {
			menu: function (open) {
				document[open ? 'addEventListener' : 'removeEventListener']('click', this.clickOutside);
			}
		},
		mounted: function () {
			// Also when only the WordPress menu or a neighbour changes its width.
			this.resizeObserver = new ResizeObserver(() => this.measureText());
			this.resizeObserver.observe(this.$el);
		},
		updated: function () {
			this.measureText();
		},
		beforeDestroy: function () {
			document.removeEventListener('click', this.clickOutside);
			this.resizeObserver.disconnect();
		},
		methods: {
			/**
			 * Put the account name into a label.
			 *
			 * @param {string} label A label with a place for the name.
			 * @return {string}
			 */
			labelFor: function (label) {
				return window.wp.i18n.sprintf(label, this.accountName);
			},
			/**
			 * Offer "Show all" only when the text does not fit. The full text keeps its "Show less".
			 */
			measureText: function () {
				const text = this.$refs.text;
				if (text && !this.show_all) {
					this.is_long = text.scrollHeight > text.clientHeight + 1;
				}
			},
			/**
			 * Close the menu.
			 *
			 * @param {boolean} [focus] Whether to go back to the button.
			 */
			closeMenu: function (focus = false) {
				if (this.menu && focus) {
					this.$refs.more.focus();
				}
				this.menu = false;
			},
			clickOutside: function (event) {
				if (!this.$refs.actions?.contains(event.target)) {
					this.closeMenu();
				}
			},
			/**
			 * Close the menu when the keyboard leaves it. Safari gives no target for a click on a button.
			 *
			 * @param {FocusEvent} event The focus event.
			 */
			leaveMenu: function (event) {
				if (event.relatedTarget && !this.$refs.actions.contains(event.relatedTarget)) {
					this.closeMenu();
				}
			},
			openEditor: function () {
				this.closeMenu();
				this.edit = true;
				this.$nextTick(() => this.$refs.caption.focus());
			},
			skipPost: function (account, post_id) {
				if (this.is_loading) {
					this.$log.warn('Request in progress...Bail');
					return;
				}
				this.closeMenu(true);
				this.is_loading = 'skip';
				this.$store.dispatch('fetchAJAXPromise', {
					req: 'skip_queue_event',
					data: {account_id: account, post_id: post_id}
				}).then(response => {
					this.is_loading = false;
				}, error => {
					this.is_loading = false;
					this.$log.error('Got nothing from server. Prompt user to check internet connection and try again', error)
				})
			},
			blockPost: function (account, post_id) {
				if (this.is_loading) {
					this.$log.warn('Request in progress...Bail');
					return;
				}
				this.closeMenu(true);
				this.is_loading = 'block';
				this.$store.dispatch('fetchAJAXPromise', {
					req: 'block_queue_event',
					data: {account_id: account, post_id: post_id}
				}).then(response => {
					this.is_loading = false;
				}, error => {
					this.is_loading = false;
					this.$log.error('Got nothing from server. Prompt user to check internet connection and try again', error)
				})
			},
			checkCount: function (evt) {
				this.post_edit.text = ''
				if (this.post_edit.text !== evt.srcElement.value) {
					this.post_edit.text = evt.srcElement.value
				}
			},
			saveChanges: function (account, post_id) {
				if (this.is_loading) {
					this.$log.warn('Request in progress...Bail');
					return;
				}
				this.is_loading = 'edit';
				const draft = this.post_edit;
				const done = () => {
					this.is_loading = false;
					// Canceled in the meantime, and maybe opened again with a new draft.
					if (this.post_edit === draft) {
						this.closeEditor();
					}
				};
				this.$store.dispatch('fetchAJAXPromise', {
					req: 'update_queue_event',
					data: {
						account_id: account,
						post_id: post_id,
						custom_data: this.post_edit
					}
				}).then(done, error => {
					done();
					this.$log.error('Got nothing from server. Prompt user to check internet connection and try again', error)
				})
			},
			/**
			 * Close the editor without its draft, and go back to the button when the user was in it.
			 */
			closeEditor: function () {
				const active = document.activeElement;
				// Safari does not focus a button that is clicked.
				const wasInside = active === document.body || this.$refs.editor?.contains(active);
				this.post_edit = {};
				this.edit = false;
				if (wasInside) {
					this.$nextTick(() => this.$refs.more?.focus());
				}
			},
			uploadImage: function () {
				let window = wp.media({
					title: this.labels.insert_media_title,
					library: {
						type: 'image'
					},
					multiple: false,
					button: {text: this.labels.insert_media_btn}
				})

				let self = this
				window.on('select', function () {
					let first = window.state().get('selection').first().toJSON()
					self.content.post_image = first.url;
					self.post_edit.image = first.url;
				})

				window.open()
			},
			removeImage: function () {
				let self = this;
				self.content.post_image = null;
				self.post_edit.image = null;
			},
			iconClass: function (accountId) {
				const service = this.is_instagram_account ? 'instagram' : this.active_accounts[accountId]?.service;
				if (!service) {
					return 'fa-user';
				}
				// The networks whose icon has another name, or that this icon font does not have.
				const icon = {gmb: 'google', bluesky: 'cloud', mastodon: 'share-alt', webhook: 'link'}[service] || service;
				return 'fa-' + icon + ' ' + icon;
			},
		}
	}
</script>

<style scoped>
	.fa {
		background: transparent;
	}

	.rop-queue-line {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 8px 16px;
		padding: 12px 0;
		border-bottom: 1px solid #e7e9ed;
	}

	#rop_core .rop-queue-line p {
		margin: 0;
	}

	#rop_core .rop-queue-account {
		display: flex;
		gap: 4px;
		flex: 0 0 180px;
		overflow-wrap: anywhere;
	}

	.rop-queue-post-content {
		display: flex;
		flex: 1 1 240px;
		align-items: center;
		gap: 12px;
		min-width: 0;
	}

	.rop-queue-picture {
		display: flex;
		flex: 0 0 48px;
		align-items: center;
		justify-content: center;
		width: 48px;
		height: 48px;
		border-radius: 4px;
		background: #f0f0f1;
		font-size: 11px;
		line-height: 1.2;
		text-align: center;
		object-fit: cover;
	}

	.rop-queue-text {
		min-width: 0;
	}

	.rop-queue-content {
		overflow-wrap: anywhere;
		white-space: pre-wrap;
	}

	.rop-queue-short {
		display: -webkit-box;
		overflow: hidden;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
	}

	#rop_core .rop-queue-show-all {
		height: auto;
		padding: 0;
		color: #135e96;
	}

	#rop_core .rop-queue-more {
		color: #135e96;
	}

	.rop-queue-actions {
		position: relative;
		display: flex;
		align-items: center;
		gap: 8px;
		margin-left: auto;
	}

	#rop_core .rop-queue-menu {
		position: absolute;
		z-index: 10;
		top: 100%;
		right: 0;
		width: 270px;
		margin: 4px 0 0;
		padding: 4px 8px;
		border: 1px solid #c3c4c7;
		border-radius: 4px;
		background: #fff;
		box-shadow: 0 4px 16px rgba(0, 0, 0, .15);
		list-style: none;
	}

	#rop_core .rop-queue-menu li {
		margin: 0;
		list-style: none;
	}

	#rop_core .rop-queue-menu li + li {
		border-top: 1px solid #e7e9ed;
	}

	#rop_core .rop-queue-menu button,
	#rop_core .rop-queue-menu a {
		display: flex;
		gap: 10px;
		width: 100%;
		padding: 10px 4px;
		border: 0;
		background: none;
		color: #1d2327;
		font: inherit;
		text-align: left;
		text-decoration: none;
		cursor: pointer;
	}

	#rop_core .rop-queue-menu button:disabled {
		opacity: .5;
		cursor: not-allowed;
	}

	#rop_core .rop-queue-menu button:not(:disabled):hover,
	#rop_core .rop-queue-menu a:hover {
		background: #f6f7f7;
	}

	.rop-queue-account .fa {
		flex: none;
		margin-top: 5px;
	}

	.rop-queue-menu .fa {
		margin-top: 3px;
	}

	.rop-queue-menu small {
		display: block;
		color: #646970;
	}

	.rop-queue-editor {
		flex: 1 1 100%;
	}
</style>
