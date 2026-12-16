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
    /** @var list<bool> */
    private array $running = [];

    /** @var list<bool> */
    private array $current = [];

    private int $byHand = 0;

    private int $unknown = 0;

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
        $unread = 0;

        foreach (DockerServer::query()->whereIn('server_id', $viewer->serverIds())->get() as $record) {
            $server = $viewer->server($record->server_id);

            // A server that is away is told of once, not with every container it has.
            if ($server === null || $server->status !== ServerStatus::READY) {
                $unread += $record->hasDocker() ? 1 : 0;

                continue;
            }

            if ($record->status === DockerServer::FAILED) {
                $unread++;
                $items[] = new Item(Item::TODO, 'Docker could not be asked', self::line($record->error), $server, Urls::inVito($server->id));

                continue;
            }

            if ($record->hasDocker() && $record->checked_at !== null && $record->isStale()) {
                $unread++;
                $items[] = new Item(Item::TODO, 'Containers not checked since '.$record->checked_at->diffForHumans(), 'Are the scheduler and the queue "ssh" of Vito running?', $server, Urls::inVito($server->id));
            }

            foreach (Listing::server($server, $record, $actions, $viewer->canManage($server))['groups'] as $group) {
                array_push($items, ...$this->group($server, $group));
            }
        }

        $note = $unread > 0 ? $unread.' '.Str::plural('server', $unread).' not checked' : '';
        $this->count($this->running, count($this->running) === 1 ? 'container fine' : 'containers fine', $note, $unread === 0);
        $this->count($this->current, count($this->current) === 1 ? 'project up to date' : 'projects up to date', implode(', ', array_filter([$this->byHand > 0 ? "{$this->byHand} updated by hand" : null, $this->unknown > 0 ? "{$this->unknown} not known" : null])), $unread === 0);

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

        foreach ($group['shown'] as $container) {
            // One that did its work, or was stopped on the Docker page, is not missing.
            if (! DockerServer::hasFinished($container) && ! ($container['state'] === 'exited' && $container['action']?->action === 'stop')) {
                $this->running[] = $container['state'] === 'running' && ! $container['problem'];
            }
        }

        if ($project !== null) {
            // An image no registry could be asked about is not known to be the newest.
            $known = ! in_array(null, array_column($group['shown'], 'update'), true) && ! in_array(DockerServer::UNKNOWN, array_column($group['shown'], 'update'), true);
            $this->unknown += $known || $group['waiting'] ? 0 : 1;
            $this->current[] = $known && ! $group['waiting'];
            $this->byHand += $group['manual'] && $group['waiting'] ? 1 : 0;
        }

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

        if ($project !== null && ! $group['manual'] && $group['waiting']) {
            $moves = array_unique(array_map(fn (array $move): string => Str::afterLast($move['image'], '/')." {$move['from']} → {$move['to']}", $group['moves']));
            $items[] = new Item(Item::TODO, "{$project} has an update", self::some($moves !== [] ? $moves : $group['outdated']), $server, $url);
        } elseif ($project === null && $group['outdated'] !== []) {
            $items[] = new Item(Item::TODO, count($group['outdated']).' single '.Str::plural('container', count($group['outdated'])).' with a newer image', self::some($group['outdated']), $server, $url);
        }

        return $items;
    }
}
