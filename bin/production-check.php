<?php

// Run inside a VitoDeploy checkout whose routes and configuration are cached, as on a production instance:
// php artisan tinker --execute 'require "app/Vito/Plugins/Wrklst/VitoDashboard/bin/production-check.php";'
//
// Routes added by a plugin are not part of Vito's route cache and cannot be found by name there, and Vito switches
// a plugin off whose start throws. The tests run without caches and cannot see either.

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoDashboard\Plugin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (! app()->routesAreCached() || ! app()->configurationIsCached()) {
    throw new RuntimeException('Routes and configuration have to be cached for this check.');
}

(new Plugin)->boot();
(new Plugin)->boot(); // Starting twice must not fail either.

// Vito asks every action for its form on each page that lists servers.
foreach (config('server.features.vito-dashboard.actions') as $action) {
    (new $action['handler'](new Server))->form()?->toArray();
}

// The round that asks the servers is on the schedule.
$scheduled = array_filter(app(Schedule::class)->events(), fn ($event): bool => str_contains((string) $event->command, 'vito-dashboard:tick'));

if ($scheduled === []) {
    throw new RuntimeException('vito-dashboard:tick is not on the schedule.');
}

// The sign-in page still renders, carries the navigation script, and the script is served.
$page = app(Kernel::class)->handle(Request::create('/login'));

if ($page->getStatusCode() !== 200 || ! str_contains((string) $page->getContent(), InjectNavigation::MARKER)) {
    throw new RuntimeException('The sign-in page answered '.$page->getStatusCode().' or lacks the navigation script.');
}

preg_match('/<script src="([^"]+attention[^"]+navigation\.js)"/', (string) $page->getContent(), $match);

$script = app(Kernel::class)->handle(Request::create($match[1] ?? '/missing'));

if ($script->getStatusCode() !== 200) {
    throw new RuntimeException('The navigation script answered '.$script->getStatusCode().'.');
}

// Without a token the endpoint has to be there and refuse, not be missing.
$request = Request::create('/api/projects/1/attention');
$request->headers->set('Accept', 'application/json');
$answer = app(Kernel::class)->handle($request);

if ($answer->getStatusCode() !== 401) {
    throw new RuntimeException('The API answered '.$answer->getStatusCode().' without a token, expected 401.');
}

echo 'production-ok';
