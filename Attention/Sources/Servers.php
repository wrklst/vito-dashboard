<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\WorkerStatus;
use App\Models\Server;
use App\Models\Service;
use App\Models\Worker;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Updates, restarts, services, processes and disks of the servers.
 */
class Servers extends Source
{
    public function label(): string
    {
        return 'Servers';
    }

    public function items(Viewer $viewer): array
    {
        $checks = ServerCheck::query()->whereIn('server_id', $viewer->serverIds())->get()->keyBy('server_id');
        $services = Service::query()->whereIn('server_id', $viewer->serverIds())->get()->groupBy('server_id');
        $workers = Worker::query()->whereIn('server_id', $viewer->serverIds())->with('site')->get()->keyBy('id');
        $items = [];
        $reachable = [];
        $current = [];

        foreach ($viewer->servers as $server) {
            $check = $checks->get($server->id);

            if ($server->status !== ServerStatus::INSTALLING) {
                $reachable[] = in_array($server->status, [ServerStatus::READY, ServerStatus::UPDATING], true);
                $current[] = $server->status === ServerStatus::READY && $check !== null && $check->isCurrent();
            }

            if ($server->status === ServerStatus::READY) {
                array_push(
                    $items,
                    ...$this->services($server, $services->get($server->id, collect())),
                    ...$this->workers($server, $check, $workers),
                    ...($check === null ? [] : $this->needs($server, $check)),
                    ...($server->auto_update ? [] : [new Item(Item::TODO, 'Automatic updates are off', 'Security updates wait for somebody to install them.', $server, Urls::server($server->id, 'security'))]),
                );

                continue;
            }

            $item = match ($server->status) {
                ServerStatus::UPDATING => new Item(Item::BUSY, 'Being updated', '', $server, Urls::server($server->id)),
                ServerStatus::INSTALLATION_FAILED => new Item(Item::URGENT, 'The installation failed', '', $server, Urls::server($server->id)),
                ServerStatus::DISCONNECTED => $check?->isBusy()
                    ? new Item(Item::BUSY, 'Restarting', 'Vito looks every five minutes whether the server is back.', $server, Urls::server($server->id))
                    : new Item(Item::URGENT, 'Not reachable', 'Vito cannot connect to the server over SSH.', $server, Urls::server($server->id)),
                default => null,
            };

            $item === null || $items[] = $item;
        }

        $this->count($reachable, 'reachable');
        $this->count($current, 'up to date');

        return $items;
    }

    /**
     * @return list<Item>
     */
    private function needs(Server $server, ServerCheck $check): array
    {
        $url = Urls::server($server->id);
        $items = [];

        if ($check->error !== null) {
            $items[] = new Item(Item::TODO, 'Could not be asked what it needs', self::line($check->error).' It is asked again in a few minutes.', $server, $url);
        } elseif ($check->isStale()) {
            $items[] = new Item(Item::TODO, 'Not asked since '.$check->checked_at?->diffForHumans(), 'Are the scheduler and the queue "ssh" of Vito running?', $server, $url);
        }

        foreach ($check->warnings ?? [] as $warning) {
            $items[] = new Item(Item::TODO, 'Updates cannot be read', self::line($warning), $server, $url);
        }

        foreach ($check->units ?? [] as $unit) {
            $items[] = new Item(Item::URGENT, "Service {$unit['name']} failed", self::line($unit['description']), $server, Urls::server($server->id, 'services'));
        }

        foreach ($check->disks ?? [] as $disk) {
            $percent = max($disk['percent'], $disk['inodes']);

            if ($percent >= (int) config('vito-dashboard.disk_warning_percent', 80)) {
                $items[] = new Item(
                    $percent >= (int) config('vito-dashboard.disk_urgent_percent', 90) ? Item::URGENT : Item::TODO,
                    "Disk {$percent} % full",
                    ($disk['inodes'] > $disk['percent'] ? 'Too many files, not too much data' : '').($disk['mount'] === '/' ? '' : " {$disk['mount']}"),
                    $server, $url,
                );
            }
        }

        if ($check->isBusy()) {
            return [...$items, new Item(Item::BUSY, $check->action === ServerCheck::RESTART ? 'Restarting' : 'Being updated', 'The server is asked again in a few minutes.', $server, $url)];
        }

        // "Update" leaves out what needs new packages, above all a new kernel. That is an update of its own in Vito,
        // which restarts the server.
        foreach ([ServerCheck::UPDATE => false, ServerCheck::KERNEL => true] as $action => $extra) {
            $packages = array_filter($check->packages ?? [], fn (array $package): bool => $package['extra'] === $extra);
            $security = count(array_filter($packages, fn (array $package): bool => $package['security']));
            $count = count($packages);

            if ($count > 0) {
                $items[] = new Item(
                    Item::TODO,
                    ($security > 0 ? "{$security} security ".Str::plural('update', $security).($count > $security ? ' and '.($count - $security).' more' : '') : "{$count} ".Str::plural('update', $count)).($extra ? ', with a restart' : ''),
                    self::some(array_column($packages, 'name')),
                    $server, $url, $action,
                );
            }
        }

        // An update that restarts the server takes care of this, too.
        if ($check->reboot_required && ! in_array(true, array_column($check->packages ?? [], 'extra'), true)) {
            $items[] = new Item(Item::TODO, 'Restart needed', $check->reboot_packages ? 'Updated, but not in use yet: '.self::some($check->reboot_packages) : 'Updates that are installed are not in use yet.', $server, $url, ServerCheck::RESTART);
        }

        return $items;
    }

    /**
     * What Vito itself knows of its services.
     *
     * @param  Collection<int, Service>  $services
     * @return list<Item>
     */
    private function services(Server $server, Collection $services): array
    {
        $items = [];

        foreach ($services as $service) {
            $name = trim("{$service->name} ".($service->version === 'latest' ? '' : $service->version));
            [$level, $what] = match ($service->status) {
                ServiceStatus::FAILED => [Item::URGENT, 'failed'],
                ServiceStatus::INSTALLATION_FAILED => [Item::URGENT, 'could not be installed'],
                ServiceStatus::STOPPED => [Item::TODO, 'is stopped'],
                default => [null, ''],
            };

            $level === null || $items[] = new Item($level, "{$name} {$what}", '', $server, Urls::server($server->id, 'services'));
        }

        return $items;
    }

    /**
     * Background processes: those Vito calls failed, and those supervisor gave up on since.
     *
     * @param  Collection<int, Worker>  $workers
     * @return list<Item>
     */
    private function workers(Server $server, ?ServerCheck $check, Collection $workers): array
    {
        $failed = [];

        foreach ($workers as $worker) {
            if ($worker->server_id === $server->id && $worker->status === WorkerStatus::FAILED) {
                $failed[(string) $worker->id] = '';
            }
        }

        foreach ($check->programs ?? [] as $program) {
            // Vito names its programs by the ID of the worker: "12:12_00".
            $failed[Str::before($program['name'], ':')] = $program['detail'];
        }

        $items = [];

        foreach ($failed as $name => $detail) {
            $worker = $workers->get((int) $name);
            $worker = $worker?->server_id === $server->id ? $worker : null;

            $items[] = new Item(
                Item::URGENT,
                'Process '.($worker->name ?? $name).' does not run',
                self::line(implode(' · ', array_filter([$worker?->site?->domain, $worker?->command, $detail]))),
                $server, Urls::server($server->id, 'workers'),
            );
        }

        return $items;
    }
}
