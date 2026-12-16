<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring\Alerter;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Settings;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Urls;

/**
 * Sites that do not answer and certificates that expire, from the plugin Site Monitor.
 */
class Sites extends Source
{
    protected const ?string PLUGIN = 'VitoSiteMonitor';

    public function label(): string
    {
        return 'Sites';
    }

    public function items(Viewer $viewer): array
    {
        app(SchemaManager::class)->ensureInstalled();

        $items = [];
        $waiting = [];
        $online = [];
        $certificates = [];
        // Three rounds without a look at a site: the monitor itself stands still.
        $late = now()->subSeconds(max(1800, 3 * Settings::intervalSeconds()));

        foreach (Monitor::query()->whereIn('server_id', $viewer->serverIds())->where('paused', false)->with('site')->orderBy('domain')->get() as $monitor) {
            $server = $viewer->server($monitor->server_id);

            if ($monitor->site?->status !== SiteStatus::READY || $server === null) {
                continue;
            }

            $days = $monitor->certificateDaysLeft();

            $unchecked = ($monitor->last_checked_at ?? $monitor->getAttribute('created_at'))?->lt($late) ?? true;
            // One check that failed is not an outage yet.
            $online[] = in_array($monitor->state(), ['up', 'failing'], true) && ! $unchecked;

            if ($days !== null) {
                $certificates[] = $days > (int) config('vito-dashboard.certificate_warning_days', 14);
            }

            if ($monitor->state() === 'down') {
                $items[] = new Item(Item::URGENT, "{$monitor->domain} is down", self::line(Alerter::reason($monitor).' '.Alerter::origin($monitor), 400), $server, Urls::inVito(), since: $monitor->failing_since);
            } elseif ($days !== null && $days <= (int) config('vito-dashboard.certificate_warning_days', 14)) {
                $items[] = new Item(
                    $days <= (int) config('vito-dashboard.certificate_urgent_days', 3) ? Item::URGENT : Item::TODO,
                    "Certificate of {$monitor->domain} ".($days < 0 ? 'has expired' : ($days === 0 ? 'expires today' : "expires in {$days} ".($days === 1 ? 'day' : 'days'))),
                    'It was not renewed by itself.', $server, Urls::inVito(),
                );
            }

            if ($server->status === ServerStatus::READY && $unchecked) {
                $waiting[] = $monitor->domain;
            }
        }

        if ($waiting !== []) {
            $items[] = new Item(Item::TODO, count($waiting).' '.(count($waiting) === 1 ? 'site is' : 'sites are').' not being checked', self::some($waiting).'. Are the scheduler and the queue of Vito running?', url: Urls::inVito());
        }

        $paused = Monitor::query()->whereIn('server_id', $viewer->serverIds())->where('paused', true)->count();
        $this->count($online, 'online', $paused > 0 ? "{$paused} paused" : '');
        $this->count($certificates, count($certificates) === 1 ? 'certificate fine' : 'certificates fine');

        return $items;
    }
}
