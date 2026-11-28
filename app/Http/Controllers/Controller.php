<?php

namespace App\Http\Controllers;

/**
 * The abstract base controller for the (modular) API controllers.
 *
 * Laravel 11 ships this as part of the default install; the modular
 * refactor (Phase 0) removed app/Http/Controllers entirely while the
 * Identity module's AuthController still extends it — which broke
 * `php artisan route:list` (the command resolves every controller class
 * to determine middleware), even though no route actually references it.
 * Restored in Session 3.12.12 so route verification runs clean.
 */
abstract class Controller
{
    //
}
