<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Console;

use App\Actions\Plugins\Github\CheckForUpdates;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDashboard\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class TickCommand extends Command
{
    protected $signature = 'vito-dashboard:tick';

    protected $description = 'Ask the servers that are due what they need (runs every five minutes; each server is asked once an hour)';

    public function handle(): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $checks = ServerCheck::query()->get()->keyBy('server_id');
        $due = Server::query()->where('status', ServerStatus::READY)->get()
            ->filter(fn (Server $server): bool => $checks->get($server->id)?->isDue($server) ?? true);

        $due->each(fn (Server $server) => InspectServerJob::start($server));

        // Servers that were deleted in Vito leave the list.
        ServerCheck::query()->whereNotIn('server_id', Server::query()->select('id'))->delete();

        // Vito only asks for new versions of its plugins when somebody presses the button.
        if (config('vito-dashboard.check_plugin_updates', true) && Cache::add('vito-dashboard:plugin-updates', true, now()->addHours(12))) {
            rescue(fn () => app(CheckForUpdates::class)->handle());
        }

        $this->info("Asked {$due->count()} servers.");

        return self::SUCCESS;
    }
}
