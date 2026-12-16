<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Support\Listing;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Support\Str;

/**
 * Containers that are down or ill and projects with an update, from the plugin Docker Overview. It is asked for the
 * same listing its own page shows, so both always say the same.
 */
class Docker extends Source
{
    protected const ?string PLUGIN = 'VitoDockerOverview';

    public function label(): string
    {
        return 'Docker';
    }

    public function items(Viewer $viewer): array
    {
        app(SchemaManager::class)->ensureInstalled();

        $actions = Listing::lastActions($viewer->serverIds());
        $items = [];

        foreach (DockerServer::query()->whereIn('server_id', $viewer->serverIds())->get() as $record) {
            $server = $viewer->server($record->server_id);

            // A server that is away is told of once, not with every container it has.
            if ($server === null || $server->status !== ServerStatus::READY) {
                continue;
            }

            if ($record->status === DockerServer::FAILED) {
                $items[] = new Item(Item::TODO, 'Docker could not be asked', self::line($record->error), $server, Urls::inVito($server->id));

                continue;
            }

            if ($record->hasDocker() && $record->checked_at !== null && $record->isStale()) {
                $items[] = new Item(Item::TODO, 'Containers not checked since '.$record->checked_at->diffForHumans(), 'Are the scheduler and the queue "ssh" of Vito running?', $server, Urls::inVito($server->id));
            }

            foreach (Listing::server($server, $record, $actions, $viewer->canManage($server))['groups'] as $group) {
                array_push($items, ...$this->group($server, $group));
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $group
     * @return list<Item>
     */
    private function group(Server $server, array $group): array
    {
        $url = Urls::inVito($server->id);
        $project = $group['project'];

        if ($group['action']?->isRunning()) {
            return [new Item(Item::BUSY, "{$project}: ".$group['action']->action.' is running', '', $server, $url)];
        }

        $items = [];

        if ($group['failure'] !== null) {
            $items[] = new Item(Item::URGENT, "{$project}: {$group['failure']->action} failed", self::line(Str::afterLast(trim((string) $group['failure']->log), "\n")), $server, $url, since: $group['failure']->finished_at);
        }

        foreach ($group['shown'] as $container) {
            $name = $project !== null && $container['service'] ? "{$project} · {$container['service']}" : $container['name'];

            if ($container['busy']) {
                continue;
            }

            if ($container['problem']) {
                $items[] = new Item(Item::URGENT, $name.match (true) {
                    $container['state'] === 'restarting' => ' keeps restarting',
                    $container['health'] === 'unhealthy' => ' is unhealthy',
                    ($container['oom_killed'] ?? false) === true => ' was killed: out of memory',
                    default => " crashed (exit code {$container['exit_code']})",
                }, 'A restart may help; the log says why.', $server, $url);
            } elseif (in_array($container['state'], ['exited', 'created', 'paused'], true) && ! DockerServer::hasFinished($container) && $container['action']?->action !== 'stop') {
                // One that was stopped on the Docker page is meant to be.
                $items[] = new Item(Item::TODO, "{$name} is ".($container['state'] === 'paused' ? 'paused' : 'stopped'), '', $server, $url);
            }
        }

        if (! $group['manual'] && $group['canUpdate'] && $group['waiting']) {
            $moves = array_unique(array_map(fn (array $move): string => Str::afterLast($move['image'], '/')." {$move['from']} → {$move['to']}", $group['moves']));
            $items[] = new Item(Item::TODO, "{$project} has an update", self::some($moves !== [] ? $moves : $group['outdated']), $server, $url);
        } elseif ($project === null && $group['outdated'] !== []) {
            $items[] = new Item(Item::TODO, count($group['outdated']).' single '.Str::plural('container', count($group['outdated'])).' with a newer image', self::some($group['outdated']), $server, $url);
        }

        return $items;
    }
}
