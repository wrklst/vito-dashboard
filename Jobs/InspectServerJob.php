<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Jobs;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class InspectServerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly int $serverId)
    {
        $this->onQueue('ssh');
    }

    public static function start(Server $server): void
    {
        ServerCheck::query()->updateOrCreate(['server_id' => $server->id], ['queued_at' => now()]);

        self::dispatch($server->id);
    }

    public function handle(ServerInspector $inspector): void
    {
        $server = Server::query()->find($this->serverId);

        // Between the order and its turn the server may have been deleted, or an update or a restart begun.
        if ($server === null || $server->status !== ServerStatus::READY) {
            ServerCheck::query()->where('server_id', $this->serverId)->update(['queued_at' => null]);

            return;
        }

        $inspector->inspect($server);
    }

    public function failed(): void
    {
        ServerCheck::query()->where('server_id', $this->serverId)
            ->update(['queued_at' => null, 'error' => 'The check did not finish.', 'checked_at' => now(), 'recheck_after' => now()->addMinutes(10)]);
    }
}
