/**
 * Jet Service Creator — Interactivity API store.
 * Initial state is provided server-side via wp_interactivity_state().
 */
import { store, getElement, getContext } from '@wordpress/interactivity';

// Shared Laxmiloka Popup Notifications store (namespace only — no import
// needed; the lpn-popups module is enqueued globally and declared as a
// dependency of this script module so it is always present).
const popups = store( 'laxmiloka/popups' );

const slugify = ( value ) =>
	value
		.toLowerCase()
		.trim()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' );

const PAGES = 5;

/* Page fade. Keep in sync with the .jsc-page transition in frontend.css. */
const FADE_MS = 150;

/* Time selector: canonical values are always 24h "HH:MM"; only the
   displayed labels switch between 24h and 12h (am/pm). Fixed-step
   <select> options make the picker work identically in every browser,
   including Safari (which has no reliable native <input type="time">). */
const TIME_STEP = 15; // minutes between options

const pad2 = ( n ) => String( n ).padStart( 2, '0' );

function formatTime( hhmm, use12 ) {
	if ( ! hhmm ) {
		return '';
	}
	const [ h, m ] = hhmm.split( ':' ).map( Number );
	if ( ! use12 ) {
		return pad2( h ) + ':' + pad2( m );
	}
	const period = h < 12 ? 'AM' : 'PM';
	const hour12 = h % 12 || 12;
	return hour12 + ':' + pad2( m ) + ' ' + period;
}

/**
 * Page-level rules that can't be expressed with a `required` attribute.
 * Return '' when valid, an error message otherwise.
 */
const CUSTOM_RULES = {
	4: () =>
		Object.values( state.form.days ).some( ( d ) => d.enabled )
			? ''
			: 'Enable at least one working day.',
};

/**
 * Validate one page using the HTML `required` attributes of its fields
 * (native checkValidity, so min/step/type constraints count too), then
 * any custom rule for that page. Marks invalid fields with .is-invalid.
 * Returns '' when valid, an error message otherwise.
 */
function validatePage( page, root ) {
	const section =
		root && root.querySelector( `.jsc-page[data-page="${ page }"]` );

	if ( ! section ) {
		return '';
	}

	const missing = [];

	section.querySelectorAll( '[required]' ).forEach( ( el ) => {
		const emptyText =
			typeof el.value === 'string' && el.value.trim() === '';
		const invalid = ! el.checkValidity() || emptyText;

		el.classList.toggle( 'is-invalid', invalid );

		if ( invalid ) {
			const label = el
				.closest( '.jsc-field' )
				?.querySelector( '.jsc-field__label' );
			missing.push(
				label ? label.textContent.trim() : el.dataset.field || 'field'
			);
		}
	} );

	if ( missing.length ) {
		section.querySelector( '.is-invalid' )?.focus();
		return (
			'Please fill in the required field' +
			( missing.length > 1 ? 's' : '' ) +
			': ' +
			missing.join( ', ' ) +
			'.'
		);
	}

	const custom = CUSTOM_RULES[ page ];
	return custom ? custom() : '';
}

/**
 * Move to another page, fading the current one out and the next one in.
 *
 * Pages are toggled with `hidden` (display:none), which can't be
 * transitioned — so the swap happens while everything is at opacity 0.
 * The two rAFs matter: they let the browser paint the incoming page at
 * opacity 0 before .is-fading is dropped. Clear it any sooner and the page
 * is already opaque on first paint, so it pops in instead of fading.
 */
function fadeToPage( target ) {
	if ( state.fading || target === state.page ) {
		return;
	}

	state.fading = true;

	setTimeout( () => {
		state.page = target;
		requestAnimationFrame( () =>
			requestAnimationFrame( () => {
				state.fading = false;
			} )
		);
	}, FADE_MS );
}

const { state, actions, callbacks } = store( 'jet-service-creator', {
	state: {
		/* ---- page flags (used by data-wp-bind / data-wp-class) ---- */
		get isPage1() { return state.page === 1; },
		get isPage2() { return state.page === 2; },
		get isPage3() { return state.page === 3; },
		get isPage4() { return state.page === 4; },
		get isPage5() { return state.page === 5; },

		get isDone1() { return state.page > 1; },
		get isDone2() { return state.page > 2; },
		get isDone3() { return state.page > 3; },
		get isDone4() { return state.page > 4; },
		get isDone5() { return state.created; },

		get progress() {
			return ( ( state.page - 1 ) / ( PAGES - 1 ) ) * 100 + '%';
		},

		/* ---- time format switcher ---- */
		get is12h() { return state.timeFormat === '12'; },
		get is24h() { return state.timeFormat !== '12'; },

		/* Options for every day's time <select>, relabelled on format change. */
		get timeSlots() {
			const use12 = state.timeFormat === '12';
			const slots = [];
			for ( let mins = 0; mins < 24 * 60; mins += TIME_STEP ) {
				const value = pad2( Math.floor( mins / 60 ) ) + ':' + pad2( mins % 60 );
				slots.push( { value, label: formatTime( value, use12 ) } );
			}
			return slots;
		},

		/* ---- dual list helpers ---- */
		get filteredAvailable() {
			const q = state.search.trim().toLowerCase();
			if ( ! q ) {
				return state.available;
			}
			return state.available.filter( ( t ) =>
				t.name.toLowerCase().includes( q )
			);
		},
		get availableCount() { return state.filteredAvailable.length; },
		get selectedCount() { return state.selected.length; },
		get availableEmpty() { return state.filteredAvailable.length === 0; },
		get selectedEmpty() { return state.selected.length === 0; },
		get availableEmptyText() {
			if ( ! state.specsLoaded ) {
				return 'Loading…';
			}
			if ( state.search && state.available.length ) {
				return 'No matches for "' + state.search + '".';
			}
			return 'No more terms available.';
		},

		/* ---- review page ---- */
		get reviewShortDesc() { return state.form.shortDesc || '—'; },
		get reviewLongDesc() { return state.form.longDesc || '—'; },
		get reviewSpecialities() {
			return state.selected.map( ( t ) => t.name ).join( ', ' ) || '—';
		},
		get reviewPrice() { return state.form.price !== '' ? state.form.price : '—'; },
		get reviewDuration() {
			return Math.round( Number( state.form.duration ) / 60 ) + ' min';
		},
		get reviewBookingRange() { return state.form.bookingRange + ' days'; },
		get reviewDays() {
			const use12 = state.timeFormat === '12';
			const parts = Object.values( state.form.days )
				.filter( ( d ) => d.enabled )
				.map(
					( d ) =>
						`${ d.label } ${ formatTime( d.from, use12 ) }–${ formatTime( d.to, use12 ) }`
				);
			return parts.join( ', ' ) || '—';
		},
		get reviewDaysOff() { return state.form.daysOff.join( ', ' ) || '—'; },
	},

	actions: {
		/* ---- navigation ---- */
		next() {
			state.error = '';

			const { ref } = getElement();
			const err = validatePage( state.page, ref.closest( '.jsc-form' ) );

			if ( err ) {
				state.error = err;
				return;
			}

			fadeToPage( Math.min( PAGES, state.page + 1 ) );
		},

		prev() {
			state.error = '';
			fadeToPage( Math.max( 1, state.page - 1 ) );
		},

		reset() {
			state.created = false;
			state.createdLink = '';
			state.createdEdit = '';
			state.page = 1;
			state.slugTouched = false;
			state.search = '';
			state.form.name = '';
			state.form.slug = '';
			state.form.shortDesc = '';
			state.form.longDesc = '';
			state.form.price = '';
			state.form.daysOff = [];
			state.available = [ ...state.available, ...state.selected ].sort( ( a, b ) =>
				a.name.localeCompare( b.name )
			);
			state.selected = [];
		},

		/* ---- generic field handlers ---- */
		updateField() {
			const { ref } = getElement();
			state.form[ ref.dataset.field ] = ref.value;
			ref.classList.remove( 'is-invalid' );

			// Auto-slug from the name until the slug is edited manually.
			if ( ref.dataset.field === 'name' && ! state.slugTouched ) {
				state.form.slug = slugify( ref.value );
			}
		},

		updateSlug() {
			const { ref } = getElement();
			state.slugTouched = true;
			state.form.slug = slugify( ref.value ) || ref.value;
			ref.classList.remove( 'is-invalid' );
		},

		/* ---- speciality dual list ---- */
		updateSearch() {
			const { ref } = getElement();
			state.search = ref.value;
		},

		clearSearch() {
			state.search = '';
		},

		selectTerm() {
			const { term } = getContext();
			state.available = state.available.filter( ( t ) => t.id !== term.id );
			state.selected = [ ...state.selected, term ];
		},

		deselectTerm() {
			const { term } = getContext();
			state.selected = state.selected.filter( ( t ) => t.id !== term.id );
			state.available = [ ...state.available, term ].sort( ( a, b ) =>
				a.name.localeCompare( b.name )
			);
		},

		/* ---- schedule ---- */
		setTimeFormat() {
			const { ref } = getElement();
			state.timeFormat = ref.dataset.format;

			// Reset every day back to the 09:00–17:00 default on format change.
			Object.values( state.form.days ).forEach( ( d ) => {
				d.from = '09:00';
				d.to = '17:00';
			} );
		},

		toggleDay() {
			const { ref } = getElement();
			state.form.days[ ref.dataset.day ].enabled = ref.checked;
		},

		updateDayTime() {
			const { ref } = getElement();
			state.form.days[ ref.dataset.day ][ ref.dataset.bound ] = ref.value;
		},

		updateNewDayOff() {
			const { ref } = getElement();
			state.newDayOff = ref.value;
		},

		addDayOff() {
			const date = state.newDayOff;
			if ( ! date || state.form.daysOff.includes( date ) ) {
				return;
			}
			// Only future dates: reject anything before today. ISO date strings
			// (YYYY-MM-DD) compare chronologically as plain strings.
			if ( date < state.minDayOff ) {
				state.error = 'Days off must be a future date.';
				return;
			}
			state.error = '';
			state.form.daysOff = [ ...state.form.daysOff, date ].sort();
			state.newDayOff = '';
		},

		removeDayOff() {
			const { dayoff } = getContext();
			state.form.daysOff = state.form.daysOff.filter( ( d ) => d !== dayoff );
		},

		/* ---- submit (admin-ajax: jsc_create_service) ---- */
		async submit() {
			state.error = '';

			// Re-validate every page before sending; jump to the first invalid one.
			const root = getElement().ref.closest( '.jsc-form' );
			for ( let p = 1; p < PAGES; p++ ) {
				const err = validatePage( p, root );
				if ( err ) {
					fadeToPage( p );
					state.error = err;
					return;
				}
			}

			state.loading = true;

			const payload = {
				name: state.form.name,
				slug: state.form.slug,
				shortDesc: state.form.shortDesc,
				longDesc: state.form.longDesc,
				price: state.form.price,
				duration: Number( state.form.duration ),
				bookingRange: Number( state.form.bookingRange ),
				days: state.form.days,
				daysOff: state.form.daysOff,
				specialities: state.selected.map( ( t ) => t.id ),
			};

			const body = new FormData();
			body.append( 'action', 'jsc_create_service' );
			body.append( 'nonce', state.nonce );
			body.append( 'payload', JSON.stringify( payload ) );

			try {
				const res = await fetch( state.ajaxUrl, { method: 'POST', body } );
				const json = await res.json();

				if ( json.success ) {
					state.created = true;
					state.createdLink = json.data.link || '#';
					state.createdEdit = json.data.edit || '#';
					popups.actions.success(
						( json.data && json.data.message ) ||
							'Service created successfully.'
					);
				} else {
					state.error =
						( json.data && json.data.message ) || 'Something went wrong.';
					popups.actions.error( state.error );
				}
			} catch ( e ) {
				state.error = 'Request failed. Please try again.';
				popups.actions.error( state.error );
			} finally {
				state.loading = false;
			}
		},
	},

	callbacks: {
		/*
		 * Keep a time <select> showing what state actually holds.
		 *
		 * Switching the format rebuilds every <option> (the labels change),
		 * and a <select> whose options are replaced falls back to the first
		 * one — 00:00. data-wp-bind--value can't recover from that on its
		 * own: the bound string is the same before and after ("09:00"), so
		 * it sees no change to react to. Re-assert it here, which runs
		 * after the options have been re-rendered.
		 */
		syncTime() {
			const { ref } = getElement();
			const value = state.form.days[ ref.dataset.day ][ ref.dataset.bound ];

			void state.timeFormat; // Dependency: re-run when the format switches.

			if ( ref.value !== value ) {
				ref.value = value;
			}
		},

		/*
		 * Runs once on hydration. Adds .is-ready (via data-wp-class) — the
		 * actual reveal is done by rules in frontend.css, so the form only
		 * appears when BOTH the JS module and the stylesheet are loaded.
		 * No async/await here: Interactivity callbacks lose their scope
		 * after an await, so everything below is synchronous.
		 */
		init() {
			const { ref } = getElement(); // .jsc-form root

			state.ready = true;

			// Fallback: if frontend.css still isn't applied after 3s
			// (blocked/404), force-reveal with inline styles so the
			// skeleton can never stay on screen forever.
			setTimeout( () => {
				const cssLoaded =
					getComputedStyle( ref )
						.getPropertyValue( '--jsc-accent' )
						.trim() !== '';

				if ( ! cssLoaded ) {
					const ui = ref.querySelector( '.jsc-ui' );
					const sk = ref.querySelector( '.jsc-skeleton' );
					if ( ui ) {
						ui.style.display = 'block';
					}
					if ( sk ) {
						sk.style.display = 'none';
					}
				}
			}, 3000 );

			// Kick off the speciality terms request.
			callbacks.loadSpecialities();
		},

		/* Load Speciality terms via admin-ajax on init. */
		async loadSpecialities() {
			const url = new URL( state.ajaxUrl );
			url.searchParams.set( 'action', 'jsc_get_specialities' );
			url.searchParams.set( 'nonce', state.nonce );

			try {
				const res = await fetch( url );
				const json = await res.json();

				if ( json.success ) {
					state.available = json.data.terms;
				} else {
					state.error =
						( json.data && json.data.message ) ||
						'Could not load specialities.';
				}
			} catch ( e ) {
				state.error = 'Could not load specialities.';
			} finally {
				state.specsLoaded = true;
			}
		},
	},
} );
