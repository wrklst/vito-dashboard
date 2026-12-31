<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Vito\Plugins\Wrklst\VitoDashboard\Console\TickCommand;
use App\Vito\Plugins\Wrklst\VitoDashboard\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDashboard\Http\Controllers\ApiController;
use App\Vito\Plugins\Wrklst\VitoDashboard\Http\Controllers\PageController;
use App\Vito\Plugins\Wrklst\VitoDashboard\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use App\Vito\Plugins\Wrklst\VitoDashboard\ServerFeatures\OpenDashboard;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

class Plugin extends AbstractPlugin
{
    /** Vito from 4.4 on. */
    private const string NAVIGATION_ITEM = 'App\\Plugins\\RegisterNavigationItem';

    public const string FEATURE = 'vito-dashboard';

    protected string $name = 'Dashboard';

    protected string $description = 'Everything that needs attention on one page: updates, restarts, backups, sites and containers that are down.';

    public function boot(): void
    {
        config(['vito-dashboard' => array_replace(require __DIR__.'/config.php', config('vito-dashboard', []))]);

        in_array(TickCommand::class, RegisterCommand::get(), true) || RegisterCommand::make(TickCommand::class)->register();

        $this->registerRoutes();
        $this->registerNavigation();

        // Vito refuses a feature that is registered twice, and it switches a plugin off whose start fails. The feature
        // is already there when the configuration was cached while the plugin was running.
        if (config('server.features.'.self::FEATURE) === null) {
            RegisterServerFeature::make(self::FEATURE)->label('Dashboard')->description('Everything that needs attention, on all servers')->register();
            RegisterServerFeatureAction::make(self::FEATURE, 'open')->label('Open')->handler(OpenDashboard::class)->register();
        }

        // Every five minutes a round looks which servers are due; each one is asked once an hour.
        $register = static function (Schedule $schedule): void {
            $schedule->command('vito-dashboard:tick')->everyFiveMinutes()->withoutOverlapping(10);
        };

        app()->resolved(Schedule::class) ? $register(app(Schedule::class)) : app()->afterResolving(Schedule::class, $register);
    }

    public function install(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function enable(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function uninstall(): void
    {
        app(SchemaManager::class)->uninstall();
    }

    /**
     * Whether Vito lists plugin entries in its own navigation (from 4.4 on). Up to 4.3 the navigation script adds the
     * entries itself.
     */
    public static function hasNativeNavigation(): bool
    {
        return class_exists(self::NAVIGATION_ITEM);
    }

    /**
     * The entry "Dashboard" at the top of Vito's main navigation. It leads to the plugin's own page; the navigation script adds the plugin's icon and the number of things to do and opens the page inside Vito's layout instead.
     */
    private function registerNavigation(): void
    {
        if (! self::hasNativeNavigation() || ! config('vito-dashboard.vito_navigation', true)) {
            return;
        }

        $item = self::NAVIGATION_ITEM;
        // Vito starts its plugins anew with an empty list, but a plugin that is started twice must not fail.
        $registered = $item::get();

        if (! array_key_exists('vito-dashboard', $registered)) {
            $item::make('vito-dashboard')->label('Dashboard')->url('/'.Urls::PREFIX)->icon('layout-dashboard')->order(0)->register();
        }
    }

    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'has-project'])->prefix(Urls::PREFIX)->group(function (): void {
            Route::get('/', [PageController::class, 'index']);
            Route::get('/summary', [PageController::class, 'summary']);
            Route::post('/check', [PageController::class, 'check']);
            Route::post('/servers/{server}/{action}', [PageController::class, 'act'])->whereNumber('server')->whereIn('action', ServerCheck::ACTIONS);
        });

        // The same middleware and abilities as the endpoints of Vito's own API.
        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])
            ->get(Urls::API, [ApiController::class, 'index'])->middleware('ability:read');

        // The navigation script is also loaded on the sign-in page (see InjectNavigation), so it is served without
        // a session. It is the same file as in the public repository.
        Route::middleware(['web'])
            ->get(Urls::PREFIX.'/assets/{stamp}/{file}', [PageController::class, 'asset'])
            ->where(['stamp' => '[a-f0-9]{10}', 'file' => '[a-z-]+\.js']);

        app('router')->pushMiddlewareToGroup('web', InjectNavigation::class);

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }
}
