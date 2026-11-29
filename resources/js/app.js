import './bootstrap';

// Alpine is NOT started here on purpose: Livewire 3 bundles and starts its
// own Alpine instance (the engine behind every wire:* directive). Starting a
// second instance from the app bundle made Alpine's "multiple instances"
// warning fire and silently broke Livewire's directive registration in real
// browsers — wire:submit forms stopped firing requests entirely (invisible
// to the Pest suite, which exercises Livewire without browser JS).
//
// No Blade view uses a manual Alpine directive (x-data / x-show / $persist:
// zero occurrences in resources/views), so the manual import was pure dead
// weight. Session 4.4 records this fix with the browser-verification notes.
