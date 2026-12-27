import './bootstrap';

// Alpine is NOT started here on purpose: Livewire 3 bundles and starts its
// own Alpine instance (the engine behind every wire:* directive). Starting a
// second instance from the app bundle made Alpine's "multiple instances"
// warning fire and silently broke Livewire's directive registration in real
// browsers — wire:submit forms stopped firing requests entirely (invisible
// to the Pest suite, which exercises Livewire without browser JS).
//
// No Blade view used a manual Alpine directive (x-data / x-show / $persist:
// zero occurrences in resources/views), so the manual import was pure dead
// weight. Session 4.4 records this fix with the browser-verification notes.

// The manual @alpinejs/persist registration that used to sit below is GONE
// (the CURRENT-STATUS debt, CLOSED): Livewire 3.7 bundles the persist plugin
// and registers $persist during its own Alpine boot — a second registration
// from here lost that race and threw "Uncaught TypeError: Cannot redefine
// property: $persist" on every page load (the owner's console log). The
// layout's $persist(false) sidebar state keeps working: it resolves against
// the plugin Livewire already registered. Nothing in resources/ imports
// @alpinejs/persist anymore; the package.json entry stays for now (inert) to
// avoid a stale package-lock — regenerating it is optional owner cleanup.
