// Import SCSS files.
import './scss/admin.scss';

import * as ui from './js/modules/ui';
import * as api from './js/modules/api';
import * as utils from './js/modules/utils';
import { __, sprintf } from './js/modules/i18n';
import { occurrenceRestoreIdentity } from './js/modules/worship-occurrence-form';
import Sortable from 'sortablejs';

const errorText = ( message ) =>
	sprintf(
		/* translators: %s: the message of a failed request. */
		__( 'Error: %s', 'iarf-network' ),
		message
	);

const App = {
	setButtonLoading( button, isLoading ) {
		button.disabled = isLoading;
		const icon = button.querySelector( '.iarf-cal-icon' );
		if ( ! icon ) {
			return;
		}

		if ( isLoading ) {
			if ( ! button.dataset.originalIcon ) {
				button.dataset.originalIcon = icon.className;
			}
			icon.className = 'iarf-cal-icon iarf-cal-icon--spinner is-spinning';
		} else if ( button.dataset.originalIcon ) {
			icon.className = button.dataset.originalIcon;
			delete button.dataset.originalIcon;
		}
	},

	init() {
		const adminWrap =
			document.querySelector( '.wrap #wpbody-content' ) ||
			document.querySelector( '.wrap' );
		if ( ! adminWrap ) {
			return;
		}
		this.adminWrap = adminWrap;

		this.bindEvents();
		this.initSortable();

		if ( document.querySelector( '.iarf-cal-shortcode-generator' ) ) {
			this.initShortcodeGenerator();
		}
	},

	bindEvents() {
		this.adminWrap.addEventListener(
			'click',
			this.handleGlobalClick.bind( this )
		);
		this.adminWrap.addEventListener(
			'input',
			this.handleShortcodeGeneratorInput.bind( this )
		);
		this.adminWrap.addEventListener(
			'change',
			this.handleShortcodeGeneratorInput.bind( this )
		);

		const selectImageBtn = document.getElementById(
			'iarf_cal_select_default_image'
		);
		if ( selectImageBtn ) {
			selectImageBtn.addEventListener(
				'click',
				this.handleDefaultImageSelect.bind( this )
			);
			document
				.getElementById( 'iarf_cal_remove_default_image' )
				.addEventListener(
					'click',
					this.handleDefaultImageRemove.bind( this )
				);
		}

		const addCategoryForm = document.getElementById( 'add-category-form' );
		if ( addCategoryForm ) {
			addCategoryForm.addEventListener(
				'submit',
				this.handleAddTaxonomy.bind( this, 'category' )
			);
		}

		const addOrganiserForm =
			document.getElementById( 'add-organiser-form' );
		if ( addOrganiserForm ) {
			addOrganiserForm.addEventListener(
				'submit',
				this.handleAddTaxonomy.bind( this, 'organiser' )
			);
		}

		const addTypeForm = document.getElementById( 'add-type-form' );
		if ( addTypeForm ) {
			addTypeForm.addEventListener(
				'submit',
				this.handleAddTaxonomy.bind( this, 'type' )
			);
		}
	},

	async handleGlobalClick( e ) {
		const button = e.target.closest( 'button' );
		if ( ! button ) {
			return;
		}

		const eventId = button.dataset.eventId;
		const row = button.closest( 'tr' );

		if ( button.matches( '.approve-event' ) ) {
			this.updateEventStatus(
				button,
				eventId,
				'approved',
				__( 'Event approved!', 'iarf-network' ),
				__( 'Approve', 'iarf-network' ),
				row
			);
		} else if ( button.matches( '.reject-event' ) ) {
			const reason = prompt(
				__(
					'Reject this proposed event? It will move to Trash. Give the proposer a reason, or leave the box empty:',
					'iarf-network'
				)
			);
			if ( reason === null ) {
				return;
			}
			this.deleteEvent(
				button,
				eventId,
				__( 'Reject', 'iarf-network' ),
				__( 'Event rejected and moved to Trash.', 'iarf-network' ),
				false,
				false,
				reason.trim()
			);
		} else if ( button.matches( '.delete-event-admin' ) ) {
			if ( ! confirm( __( 'Move this event to Trash?', 'iarf-network' ) ) ) {
				return;
			}
			this.deleteEvent(
				button,
				eventId,
				__( 'Trash', 'iarf-network' ),
				__( 'Event moved to trash.', 'iarf-network' )
			);
		} else if ( button.matches( '.delete-event-permanent' ) ) {
			if ( button.dataset.seriesProtected === '1' ) {
				ui.showToast( __( 'This recurring record is protected. Permanent deletion is not available.', 'iarf-network' ), 'error' );
				return;
			}
			if (
				! confirm(
					__( 'Permanently delete this event? This cannot be undone.', 'iarf-network' )
				)
			) {
				return;
			}
			this.deleteEvent(
				button,
				eventId,
				__( 'Delete', 'iarf-network' ),
				__( 'Event permanently deleted!', 'iarf-network' ),
				false,
				true
			);
		} else if ( button.matches( '.restore-event' ) ) {
			await this.restoreEvent( button, eventId, row );
		} else if ( button.matches( '.delete-series-admin' ) ) {
			if (
				! confirm(
					__(
						'Are you sure you want to permanently delete this entire recurring series? This will delete all past and future occurrences.',
						'iarf-network'
					)
				)
			) {
				return;
			}
			this.deleteEvent(
				button,
				eventId,
				__( 'Delete Series', 'iarf-network' ),
				__( 'Event series deleted!', 'iarf-network' ),
				true,
				true
			);
		} else if ( button.matches( '.archive-event' ) ) {
			if (
				! confirm(
					__( 'Are you sure you want to archive this event? It will be hidden from public view.', 'iarf-network' )
				)
			) {
				return;
			}
			this.updateEventStatus(
				button,
				eventId,
				'archived',
				__( 'Event archived.', 'iarf-network' ),
				__( 'Archive', 'iarf-network' )
			);
		} else if ( button.matches( '.unarchive-event' ) ) {
			if (
				! confirm(
					__( 'Are you sure you want to unarchive this event? It will become publicly visible.', 'iarf-network' )
				)
			) {
				return;
			}
			this.updateEventStatus(
				button,
				eventId,
				'approved',
				__( 'Event unarchived.', 'iarf-network' ),
				__( 'Unarchive', 'iarf-network' )
			);
		} else if ( button.matches( '.highlight-event' ) ) {
			const newStatus = button.dataset.highlighted === '1' ? 0 : 1;
			this.updateEventHighlight( button, eventId, newStatus );
		} else if ( button.matches( '.delete-subscriber-admin' ) ) {
			if (
				! confirm(
					__( 'Are you sure you want to permanently delete this subscriber?', 'iarf-network' )
				)
			) {
				return;
			}
			this.deleteSubscriber( button, row.dataset.subscriberId );
		} else if ( button.matches( '.view-event' ) ) {
			this.viewEvent( button, eventId );
		}
		// Widgets & Shortcodes
		else if ( button.matches( '.copy-shortcode' ) ) {
			this.copyShortcodeText(
				document.getElementById( 'generated-shortcode' ).value,
				button
			);
		} else if ( button.matches( '.save-widget-btn' ) ) {
			this.saveWidget( button );
		} else if ( button.matches( '.load-widget-btn' ) ) {
			this.loadWidget( button );
		} else if ( button.matches( '.copy-widget-btn' ) ) {
			this.copyShortcodeText( button.dataset.shortcode, button );
		} else if ( button.matches( '.delete-widget-btn' ) ) {
			this.deleteWidget( button );
		}
		// Category actions
		else if ( button.matches( '.edit-category' ) ) {
			this.editTaxonomyRow( button, 'category' );
		} else if ( button.matches( '.cancel-edit-category' ) ) {
			this.cancelEditTaxonomyRow( button, 'category' );
		} else if ( button.matches( '.save-category' ) ) {
			this.saveTaxonomyRow( button, 'category' );
		} else if ( button.matches( '.delete-category' ) ) {
			this.deleteTaxonomyRow( button, 'category' );
		}
		// Organiser actions
		else if ( button.matches( '.edit-organiser' ) ) {
			this.editTaxonomyRow( button, 'organiser' );
		} else if ( button.matches( '.cancel-edit-organiser' ) ) {
			this.cancelEditTaxonomyRow( button, 'organiser' );
		} else if ( button.matches( '.save-organiser' ) ) {
			this.saveTaxonomyRow( button, 'organiser' );
		} else if ( button.matches( '.delete-organiser' ) ) {
			this.deleteTaxonomyRow( button, 'organiser' );
		}
		// Type actions
		else if ( button.matches( '.edit-type' ) ) {
			this.editTaxonomyRow( button, 'type' );
		} else if ( button.matches( '.cancel-edit-type' ) ) {
			this.cancelEditTaxonomyRow( button, 'type' );
		} else if ( button.matches( '.save-type' ) ) {
			this.saveTaxonomyRow( button, 'type' );
		} else if ( button.matches( '.delete-type' ) ) {
			this.deleteTaxonomyRow( button, 'type' );
		}
	},

	handleShortcodeGeneratorInput( e ) {
		const generator = e.target.closest( '.iarf-cal-shortcode-generator' );
		if ( generator ) {
			// Toggle visibility of past events per page setting
			const showPastCheckbox = generator.querySelector( '#sc-show-past' );
			const perPageRow = generator.querySelector(
				'#sc-past-events-per-page-row'
			);
			if ( showPastCheckbox && perPageRow ) {
				perPageRow.style.display = showPastCheckbox.checked
					? ''
					: 'none';
			}
			this.updateShortcode();
		}
	},

	// Trash is also the discovery surface when the last active date of a
	// managed series was cancelled. Never restore such a row as a generic
	// private event: its durable slot marker must change atomically.
	async restoreEvent( button, eventId, row ) {
		if ( button.dataset.seriesProtected === '1' ) {
			this.setButtonLoading( button, true );
			try {
				const event = await api.getEvent( eventId, 'edit' );
				const identity = occurrenceRestoreIdentity( event );
				if ( ! identity ) {
					throw new Error( __( 'This cancelled worship date cannot currently be restored safely.', 'iarf-network' ) );
				}
				if ( ! confirm( __( 'Restore this original service date to the Calendar? Confirm that it will take place. No announcement will be sent.', 'iarf-network' ) ) ) {
					return;
				}
				const receipt = await api.restoreWorshipOccurrence( identity.id, identity.revision );
				if ( receipt?.restored !== true || Number( receipt.id ) !== identity.id ) {
					throw new Error( __( 'Restoration could not be confirmed. Reload to inspect the current state.', 'iarf-network' ) );
				}
				ui.showToast( __( 'This worship occurrence was restored.', 'iarf-network' ), 'success' );
				location.reload();
				return;
			} catch ( error ) {
				ui.showToast( error.message, 'error' );
				return;
			} finally {
				this.setButtonLoading( button, false );
			}
		}
		await this.updateEventStatus(
			button,
			eventId,
			'private',
			__( 'Event restored to Private.', 'iarf-network' ),
			__( 'Restore', 'iarf-network' ),
			row
		);
	},

	async updateEventStatus(
		button,
		eventId,
		status,
		successMessage,
		originalText,
		row
	) {
		this.setButtonLoading( button, true );
		try {
			await api.updateEvent( eventId, { status } );
			ui.showToast( successMessage, 'success' );
			// For approve/reject, we remove the row. For archive/unarchive, we reload to move it between tabs.
			if ( status === 'approved' ) {
				row.style.opacity = '0';
				setTimeout( () => row.remove(), 500 );
			} else {
				location.reload();
			}
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
			this.setButtonLoading( button, false );
		}
	},

	async deleteEvent(
		button,
		eventId,
		originalText,
		successMessage,
		deleteSeries = false,
		force = false,
		reason = ''
	) {
		this.setButtonLoading( button, true );
		try {
			await api.deleteEvent( eventId, reason, deleteSeries, force );
			ui.showToast( successMessage, 'success' );
			const row = button.closest( 'tr' );
			row.style.opacity = '0';
			setTimeout( () => row.remove(), 500 );
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
			this.setButtonLoading( button, false );
		}
	},

	handleDefaultImageSelect( e ) {
		e.preventDefault();
		if ( this.mediaFrame ) {
			this.mediaFrame.open();
			return;
		}

		this.mediaFrame = wp.media( {
			title: __( 'Select Default Event Image', 'iarf-network' ),
			button: { text: __( 'Use this image', 'iarf-network' ) },
			multiple: false,
		} );

		this.mediaFrame.on( 'select', () => {
			const attachment = this.mediaFrame
				.state()
				.get( 'selection' )
				.first()
				.toJSON();
			document.getElementById( 'iarf_cal_default_image_id' ).value =
				attachment.id;

			const preview = document.getElementById(
				'iarf_cal_default_image_preview'
			);
			const url =
				attachment.sizes && attachment.sizes.thumbnail
					? attachment.sizes.thumbnail.url
					: attachment.url;
			preview.innerHTML = `<img src="${ url }" style="max-width: 150px; height: auto; border: 1px solid #ddd; padding: 3px;">`;

			document.getElementById(
				'iarf_cal_remove_default_image'
			).style.display = 'inline-block';
		} );

		this.mediaFrame.open();
	},

	handleDefaultImageRemove( e ) {
		e.preventDefault();
		document.getElementById( 'iarf_cal_default_image_id' ).value = '';
		document.getElementById( 'iarf_cal_default_image_preview' ).innerHTML =
			'';
		e.target.style.display = 'none';
	},

	async updateEventHighlight( button, eventId, newStatus ) {
		this.setButtonLoading( button, true );
		try {
			await api.updateEvent( eventId, { highlighted: newStatus } );
			ui.showToast( __( 'Highlight status updated.', 'iarf-network' ), 'success' );
			location.reload();
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
			this.setButtonLoading( button, false );
		}
	},

	async deleteSubscriber( button, subscriberId ) {
		button.disabled = true;
		try {
			await api.deleteSubscriber( subscriberId );
			ui.showToast( __( 'Subscriber deleted.', 'iarf-network' ), 'success' );
			const row = button.closest( 'tr' );
			row.style.opacity = '0';
			setTimeout( () => row.remove(), 500 );
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
			button.disabled = false;
		}
	},

	async viewEvent( button, eventId ) {
		this.setButtonLoading( button, true );
		try {
			const event = await api.getEvent( eventId, 'edit' );
			let dateText = __( 'TBA', 'iarf-network' );
			if ( event.start_date_local ) {
				dateText = event.all_day
					? String( event.start_date_local ).slice( 0, 10 )
					: `${ event.start_date_local } (${ event.event_timezone })`;
			}
			const previewContent = `
                <h2>${ utils.escapeHtml( event.title ) }</h2>
                <p><strong>Date:</strong> ${ utils.escapeHtml( dateText ) }</p>
                <p><strong>Organiser:</strong> ${ utils.escapeHtml(
					event.organiser_detail
				) }</p>
                <hr>
                <div>${ utils.sanitizeHtml( event.description ) }</div>
            `;
			const previewEl = document.getElementById(
				'event-preview-content'
			);
			if ( previewEl ) {
				previewEl.innerHTML = previewContent;
				ui.openModal( '#event-preview-modal' );
			} else {
				ui.showToast( __( 'Preview container not found.', 'iarf-network' ), 'error' );
			}
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
		} finally {
			this.setButtonLoading( button, false );
		}
	},

	editTaxonomyRow( button, type ) {
		const row = button.closest( 'tr' );
		row.querySelector( `.${ type }-name` ).style.display = 'none';
		const input = row.querySelector( `.${ type }-edit-input` );
		input.style.display = 'inline-block';
		input.focus();
		if ( type === 'category' ) {
			row.querySelector( '.category-kind-name' ).style.display = 'none';
			row.querySelector( '.category-edit-kind' ).style.display =
				'inline-block';
		}
		button.style.display = 'none';
		row.querySelector( `.save-${ type }` ).style.display = 'inline-block';
		row.querySelector( `.cancel-edit-${ type }` ).style.display =
			'inline-block';
	},

	cancelEditTaxonomyRow( button, type ) {
		const row = button.closest( 'tr' );
		const nameSpan = row.querySelector( `.${ type }-name` );
		const input = row.querySelector( `.${ type }-edit-input` );
		input.style.display = 'none';
		nameSpan.style.display = 'inline-block';
		input.value = nameSpan.textContent;
		if ( type === 'category' ) {
			const kindSelect = row.querySelector( '.category-edit-kind' );
			kindSelect.value = row.dataset.kind;
			kindSelect.style.display = 'none';
			row.querySelector( '.category-kind-name' ).style.display =
				'inline-block';
		}
		button.style.display = 'none';
		row.querySelector( `.save-${ type }` ).style.display = 'none';
		row.querySelector( `.edit-${ type }` ).style.display = 'inline-block';
	},

	async saveTaxonomyRow( button, type ) {
		const row = button.closest( 'tr' );
		let id = row.dataset.organiserId;
		if ( type === 'category' ) {
			id = row.dataset.categoryId;
		} else if ( type === 'type' ) {
			id = row.dataset.typeId;
		}
		const newName = row
			.querySelector( `.${ type }-edit-input` )
			.value.trim();

		if ( ! newName ) {
			ui.showToast(
				`${
					type.charAt( 0 ).toUpperCase() + type.slice( 1 )
				} name cannot be empty.`,
				'error'
			);
			return;
		}

		button.disabled = true;
		try {
			if ( type === 'category' ) {
				await api.updateCategory(
					id,
					newName,
					row.querySelector( '.category-edit-kind' ).value
				);
			} else if ( type === 'type' ) {
				await api.updateOrganiserType( id, newName );
			} else {
				await api.updateOrganiser( id, newName );
			}
			ui.showToast( __( 'Item updated.', 'iarf-network' ), 'success' );
			location.reload();
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
			button.disabled = false;
		}
	},

	async deleteTaxonomyRow( button, type ) {
		if ( ! confirm( __( 'Are you sure? This cannot be undone.', 'iarf-network' ) ) ) {
			return;
		}
		const row = button.closest( 'tr' );
		let id = row.dataset.organiserId;
		if ( type === 'category' ) {
			id = row.dataset.categoryId;
		} else if ( type === 'type' ) {
			id = row.dataset.typeId;
		}

		button.disabled = true;
		try {
			if ( type === 'category' ) {
				await api.deleteCategory( id );
			} else if ( type === 'type' ) {
				await api.deleteOrganiserType( id );
			} else {
				await api.deleteOrganiser( id );
			}
			ui.showToast( __( 'Item deleted.', 'iarf-network' ), 'success' );
			row.style.opacity = '0';
			setTimeout( () => row.remove(), 500 );
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
			button.disabled = false;
		}
	},

	async handleAddTaxonomy( type, e ) {
		e.preventDefault();
		const form = e.target;
		const name = form.querySelector( 'input[type="text"]' ).value.trim();
		if ( ! name ) {
			return ui.showToast( __( 'Name is required.', 'iarf-network' ), 'error' );
		}

		try {
			if ( type === 'category' ) {
				await api.createCategory(
					name,
					form.querySelector( '#new-category-kind' ).value
				);
			} else if ( type === 'type' ) {
				await api.createOrganiserType( name );
			} else {
				const organiserType = form.querySelector( 'select' ).value;
				await api.createOrganiser( name, organiserType );
			}
			ui.showToast( `${ type } added.`, 'success' );
			location.reload();
		} catch ( error ) {
			ui.showToast( errorText( error.message ), 'error' );
		}
	},

	initSortable() {
		const categoryTable = document.querySelector(
			'#iarf-cal-admin-categories-table tbody'
		);
		if ( categoryTable ) {
			new Sortable( categoryTable, {
				animation: 150,
				onEnd: async ( evt ) => {
					const ids = Array.from( evt.to.children ).map(
						( row ) => row.dataset.categoryId
					);
					try {
						await api.reorderCategories( ids );
						ui.showToast( __( 'Categories reordered.', 'iarf-network' ), 'success' );
					} catch ( error ) {
						ui.showToast( errorText( error.message ), 'error' );
						// Revert sort on failure
						// Note: SortableJS v1 doesn't have a simple revert. Reloading is a safe fallback.
						location.reload();
					}
				},
			} );
		}

		const organiserTables = document.querySelectorAll(
			'.iarf-cal-admin-taxonomies table[id^="iarf-cal-admin-organisers-table"] tbody'
		);
		organiserTables.forEach( ( table ) => {
			if ( table.querySelectorAll( 'tr' ).length > 1 ) {
				// Only make sortable if there's something to sort
				new Sortable( table, {
					animation: 150,
					onEnd: async ( evt ) => {
						const ids = Array.from( evt.to.children ).map(
							( row ) => row.dataset.organiserId
						);
						try {
							await api.reorderOrganisers( ids );
							ui.showToast( __( 'Organisers reordered.', 'iarf-network' ), 'success' );
						} catch ( error ) {
							ui.showToast(
								errorText( error.message ),
								'error'
							);
							location.reload();
						}
					},
				} );
			}
		} );
	},

	initShortcodeGenerator() {
		const generator = document.querySelector(
			'.iarf-cal-shortcode-generator'
		);
		if ( ! generator ) {
			return;
		}

		generator.addEventListener( 'input', ( e ) => {
			if ( ! e.target.matches( '#widget-name-input' ) ) {
				this.updateShortcode();
			}
		} );
		generator.addEventListener( 'change', () => this.updateShortcode() );
		this.updateShortcode();
	},

	getWidgetConfig() {
		const mode = document.getElementById( 'sc-mode' ).value;
		const atts = { mode };

		if ( mode === 'normal' ) {
			const view = document.getElementById( 'sc-view' ).value;
			if ( view !== 'cards' ) {
				atts.view = view;
			}
		}

		if ( mode !== 'ribbon' ) {
			const number = document.getElementById( 'sc-number' ).value;
			if ( number && number !== '-1' ) {
				atts.number = number;
			}
			const category = document.getElementById( 'sc-category' ).value;
			if ( category ) {
				atts.category = category;
			}
			const organiser = document.getElementById( 'sc-organiser' ).value;
			if ( organiser ) {
				atts.organiser = organiser;
			}
			const working_group =
				document.getElementById( 'sc-working-group' )?.value;
			if ( working_group ) {
				atts.working_group = working_group;
			}
			if ( document.getElementById( 'sc-hide-menu' ).checked ) {
				atts.hide_menu = 'true';
			}
		}

		if (
			mode === 'normal' &&
			document.getElementById( 'sc-show-past' ).checked
		) {
			atts.show_past_events = 'true';
			const pastsPerPage = document.getElementById(
				'sc-past-events-per-page'
			).value;
			if ( pastsPerPage && pastsPerPage !== '6' ) {
				atts.past_events_per_page = pastsPerPage;
			}
		}

		if ( mode === 'ribbon' ) {
			const organiser_type =
				document.getElementById( 'sc-organiser-type' ).value;
			if ( organiser_type ) {
				atts.organiser_type = organiser_type;
			}
			const before_text =
				document.getElementById( 'sc-before-text' ).value;
			if ( before_text ) {
				atts.before_text = before_text;
			}
		}
		return atts;
	},

	updateShortcode() {
		const mode = document.getElementById( 'sc-mode' ).value;
		document
			.querySelectorAll( '.sc-normal-mode-option' )
			.forEach(
				( el ) => ( el.style.display = mode === 'normal' ? '' : 'none' )
			);
		document
			.querySelectorAll( '.sc-ribbon-mode-option' )
			.forEach(
				( el ) => ( el.style.display = mode === 'ribbon' ? '' : 'none' )
			);
		document
			.querySelectorAll( '.sc-general-option' )
			.forEach(
				( el ) => ( el.style.display = mode !== 'ribbon' ? '' : 'none' )
			);

		if ( mode === 'normal' ) {
			const showPastCheckbox = document.getElementById( 'sc-show-past' );
			const perPageRow = document.getElementById(
				'sc-past-events-per-page-row'
			);
			if ( showPastCheckbox && perPageRow ) {
				perPageRow.style.display = showPastCheckbox.checked
					? ''
					: 'none';
			}
		}

		const atts = this.getWidgetConfig();
		const attsString = Object.entries( atts )
			.map( ( [ key, value ] ) => ` ${ key }="${ value }"` )
			.join( '' );
		document.getElementById(
			'generated-shortcode'
		).value = `[iarf-calendar${ attsString }]`;
	},

	async saveWidget( button ) {
		const nameInput = document.getElementById( 'widget-name-input' );
		const name = nameInput.value.trim();
		if ( ! name ) {
			return ui.showToast( __( 'Please enter a widget name.', 'iarf-network' ), 'error' );
		}

		button.disabled = true;
		button.textContent = 'Saving...';
		try {
			await api.createWidget( {
				name,
				shortcode: document.getElementById( 'generated-shortcode' )
					.value,
				config: this.getWidgetConfig(),
			} );
			ui.showToast( __( 'Widget saved!', 'iarf-network' ), 'success' );
			location.reload();
		} catch ( e ) {
			ui.showToast( e.message, 'error' );
			button.disabled = false;
			button.textContent = __( 'Save as Widget', 'iarf-network' );
		}
	},

	async deleteWidget( button ) {
		if ( ! confirm( __( 'Delete this widget?', 'iarf-network' ) ) ) {
			return;
		}
		const id = button.closest( '.saved-widget-item' ).dataset.id;
		button.disabled = true;
		try {
			await api.deleteWidget( id );
			ui.showToast( __( 'Widget deleted!', 'iarf-network' ), 'success' );
			button.closest( '.saved-widget-item' ).remove();
		} catch ( e ) {
			ui.showToast( e.message, 'error' );
			button.disabled = false;
		}
	},

	loadWidget( button ) {
		const config = JSON.parse( button.dataset.config );
		document.getElementById( 'sc-mode' ).value = config.mode || 'normal';
		document.getElementById( 'sc-view' ).value = config.view || 'cards';
		document.getElementById( 'sc-number' ).value = config.number || '-1';
		document.getElementById( 'sc-category' ).value = config.category || '';
		document.getElementById( 'sc-organiser' ).value =
			config.organiser || '';
		if ( document.getElementById( 'sc-working-group' ) ) {
			document.getElementById( 'sc-working-group' ).value =
				config.working_group || '';
		}
		document.getElementById( 'sc-hide-menu' ).checked = !! config.hide_menu;
		document.getElementById( 'sc-show-past' ).checked =
			!! config.show_past_events;
		document.getElementById( 'sc-past-events-per-page' ).value =
			config.past_events_per_page || '6';
		document.getElementById( 'sc-organiser-type' ).value =
			config.organiser_type || '';
		document.getElementById( 'sc-before-text' ).value =
			config.before_text || '';

		this.updateShortcode();
		window.scrollTo( { top: 0, behavior: 'smooth' } );
		ui.showToast( __( 'Widget config loaded into generator.', 'iarf-network' ), 'success' );
	},

	copyShortcodeText( text, button ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( () => {
				const original = button.textContent;
				button.textContent = 'Copied!';
				setTimeout( () => ( button.textContent = original ), 2000 );
			} );
		} else {
			const ta = document.createElement( 'textarea' );
			ta.value = text;
			document.body.appendChild( ta );
			ta.select();
			document.execCommand( 'copy' );
			document.body.removeChild( ta );
			const original = button.textContent;
			button.textContent = 'Copied!';
			setTimeout( () => ( button.textContent = original ), 2000 );
		}
	},
};

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', () => App.init() );
} else {
	App.init();
}
