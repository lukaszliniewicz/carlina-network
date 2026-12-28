import * as api from './api';
import * as ui from './ui';
import * as utils from './utils';
import { __, sprintf } from './i18n';
import Sortable from 'sortablejs';

let isInitialized = false;
let categoryListEl, organiserListEl, activeTab;

function bindEvents() {
	const modal = document.getElementById( 'iarf-cal-taxonomy-modal' );
	if ( ! modal ) {
		return;
	}

	modal.addEventListener( 'click', async ( e ) => {
		const target = e.target;
		const itemEl = target.closest( '.iarf-cal-taxonomy-item' );

		if ( target.closest( '.iarf-cal-tab' ) ) {
			e.preventDefault();
			switchTab( target.closest( '.iarf-cal-tab' ).dataset.tab );
		}
		if ( target.closest( '.iarf-cal-add-taxonomy-btn' ) ) {
			e.preventDefault();
			await add(
				target.closest( '.iarf-cal-add-taxonomy-btn' ).dataset.type
			);
		}
		if ( target.closest( '.iarf-cal-taxonomy-delete' ) ) {
			e.preventDefault();
			if ( confirm( __( 'Are you sure? This cannot be undone.', 'iarf-network' ) ) ) {
				await remove( itemEl );
			}
		}
		if ( target.closest( '.iarf-cal-taxonomy-edit' ) ) {
			e.preventDefault();
			edit( itemEl );
		}
	} );
}

function switchTab( tab ) {
	const modal = document.getElementById( 'iarf-cal-taxonomy-modal' );
	modal
		.querySelectorAll( '.iarf-cal-tab, .iarf-cal-tab-content' )
		.forEach( ( el ) => el.classList.remove( 'active' ) );
	modal.querySelector( `[data-tab="${ tab }"]` ).classList.add( 'active' );
	modal.querySelector( `#iarf-cal-${ tab }-tab` ).classList.add( 'active' );
	modal.querySelectorAll( '.iarf-cal-tab' ).forEach( ( tabEl ) => {
		tabEl.setAttribute(
			'aria-selected',
			tabEl.dataset.tab === tab ? 'true' : 'false'
		);
	} );
	activeTab = tab;
	load( activeTab === 'categories' ? 'category' : 'organiser' );
}

async function load( type ) {
	const listEl = type === 'category' ? categoryListEl : organiserListEl;
	listEl.innerHTML =
		'<div class="iarf-cal-loading active" style="display: block; padding: 20px;"><span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span></div>';
	try {
		const items =
			type === 'category'
				? await api.getCategories()
				: await api.getOrganisers();
		render( type, items );
	} catch ( error ) {
		const typeLabel =
			type === 'category'
				? __( 'categories', 'iarf-network' )
				: __( 'organisers', 'iarf-network' );
		ui.showToast(
			sprintf( __( 'Error loading %1$s: %2$s', 'iarf-network' ), typeLabel, error.message ),
			'error'
		);
		listEl.innerHTML = `<p class="iarf-cal-error">${ __( 'Could not load items.', 'iarf-network' ) }</p>`;
	}
}

function render( type, items ) {
	const listEl = type === 'category' ? categoryListEl : organiserListEl;
	if ( items.length === 0 ) {
		listEl.innerHTML = `<p>${ __( 'No items found.', 'iarf-network' ) }</p>`;
		return;
	}

	let html = '';
	items.forEach( ( item ) => {
		const name =
			type === 'category' ? item.category_name : item.organiser_name;
		const safeName = utils.escapeHtml( name );
		html += `
            <div class="iarf-cal-taxonomy-item" data-id="${ item.id }">
                <span class="iarf-cal-taxonomy-drag" title="${ __( 'Drag to reorder', 'iarf-network' ) }" aria-hidden="true"><span class="iarf-cal-icon iarf-cal-icon--grip-vertical" aria-hidden="true"></span></span>
                <span class="iarf-cal-taxonomy-name">${ safeName }</span>
                <div class="iarf-cal-taxonomy-actions">
                    <button type="button" class="iarf-cal-taxonomy-edit" title="${ __( 'Edit', 'iarf-network' ) }" aria-label="${ sprintf( __( 'Edit %s', 'iarf-network' ), safeName ) }"><span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span></button>
                    <button type="button" class="iarf-cal-taxonomy-delete" title="${ __( 'Delete', 'iarf-network' ) }" aria-label="${ sprintf( __( 'Delete %s', 'iarf-network' ), safeName ) }"><span class="iarf-cal-icon iarf-cal-icon--trash" aria-hidden="true"></span></button>
                </div>
            </div>`;
	} );
	listEl.innerHTML = html;
}

function edit( itemEl ) {
	if ( itemEl.querySelector( '.iarf-cal-taxonomy-edit-input' ) ) {
		return;
	}

	const nameEl = itemEl.querySelector( '.iarf-cal-taxonomy-name' );
	const currentName = nameEl.textContent;
	nameEl.style.display = 'none';

	const input = document.createElement( 'input' );
	input.type = 'text';
	input.className = 'iarf-cal-taxonomy-edit-input';
	input.value = currentName;
	nameEl.after( input );
	input.focus();

	const saveHandler = async ( e ) => {
		if (
			e.type === 'blur' ||
			( e.type === 'keypress' && e.key === 'Enter' )
		) {
			input.removeEventListener( 'blur', saveHandler );
			input.removeEventListener( 'keypress', saveHandler );
			await save( itemEl );
		}
	};
	input.addEventListener( 'blur', saveHandler );
	input.addEventListener( 'keypress', saveHandler );
}

async function save( itemEl ) {
	const type = activeTab === 'categories' ? 'category' : 'organiser';
	const id = itemEl.dataset.id;
	const input = itemEl.querySelector( '.iarf-cal-taxonomy-edit-input' );
	const newName = input.value.trim();

	if ( ! newName ) {
		ui.showToast( __( 'Name cannot be empty.', 'iarf-network' ), 'error' );
		load( type ); // Reload to discard change
		return;
	}

	try {
		if ( type === 'category' ) {
			await api.updateCategory( id, newName );
		} else {
			await api.updateOrganiser( id, newName );
		}
		ui.showToast( __( 'Item updated.', 'iarf-network' ), 'success' );
		document.dispatchEvent(
			new CustomEvent( 'iarf-cal-taxonomies-updated' )
		);
	} catch ( error ) {
		ui.showToast( `Error: ${ error.message }`, 'error' );
	} finally {
		load( type );
	}
}

async function add( type ) {
	let name, organiserType;
	if ( type === 'category' ) {
		name = document.getElementById( 'iarf-cal-new-category' ).value.trim();
	} else {
		name = document.getElementById( 'iarf-cal-new-organiser' ).value.trim();
		organiserType = document.getElementById(
			'iarf-cal-new-organiser-type'
		).value;
	}

	if ( ! name ) {
		ui.showToast( __( 'Name cannot be empty.', 'iarf-network' ), 'error' );
		return;
	}

	try {
		if ( type === 'category' ) {
			await api.createCategory( name );
		} else {
			await api.createOrganiser( name, organiserType );
		}
		ui.showToast( __( 'Item added.', 'iarf-network' ), 'success' );
		document.dispatchEvent(
			new CustomEvent( 'iarf-cal-taxonomies-updated' )
		);
		load( type );
		if ( type === 'category' ) {
			document.getElementById( 'iarf-cal-new-category' ).value = '';
		} else {
			document.getElementById( 'iarf-cal-new-organiser' ).value = '';
		}
	} catch ( error ) {
		ui.showToast( `Error: ${ error.message }`, 'error' );
	}
}

async function remove( itemEl ) {
	const type = activeTab === 'categories' ? 'category' : 'organiser';
	const id = itemEl.dataset.id;

	try {
		if ( type === 'category' ) {
			await api.deleteCategory( id );
		} else {
			await api.deleteOrganiser( id );
		}
		ui.showToast( __( 'Item deleted.', 'iarf-network' ), 'success' );
		document.dispatchEvent(
			new CustomEvent( 'iarf-cal-taxonomies-updated' )
		);
		itemEl.remove();
	} catch ( error ) {
		ui.showToast( `Error: ${ error.message }`, 'error' );
	}
}

function initSortable() {
	if ( categoryListEl ) {
		new Sortable( categoryListEl, {
			animation: 150,
			handle: '.iarf-cal-taxonomy-drag',
			onEnd: async ( evt ) => {
				const ids = Array.from( evt.to.children ).map(
					( row ) => row.dataset.id
				);
				try {
					await api.reorderCategories( ids );
				} catch ( error ) {
					ui.showToast(
						sprintf( __( 'Reorder failed: %s', 'iarf-network' ), error.message ),
						'error'
					);
					load( 'category' );
				}
			},
		} );
	}
	if ( organiserListEl ) {
		new Sortable( organiserListEl, {
			animation: 150,
			handle: '.iarf-cal-taxonomy-drag',
			onEnd: async ( evt ) => {
				const ids = Array.from( evt.to.children ).map(
					( row ) => row.dataset.id
				);
				try {
					await api.reorderOrganisers( ids );
				} catch ( error ) {
					ui.showToast(
						sprintf( __( 'Reorder failed: %s', 'iarf-network' ), error.message ),
						'error'
					);
					load( 'organiser' );
				}
			},
		} );
	}
}

export function init() {
	ui.confirmBeforeClose( '#iarf-cal-taxonomy-modal' );
	if ( isInitialized ) {
		return;
	}
	categoryListEl = document.getElementById( 'iarf-cal-categories-list' );
	organiserListEl = document.getElementById( 'iarf-cal-organisers-list' );
	activeTab = 'categories';
	bindEvents();
	initSortable();
	isInitialized = true;
}
