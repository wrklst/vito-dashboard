<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;

/**
 * Sites whose last deployment failed, and sites Vito could not set up.
 */
class Deployments extends Source
{
    public function label(): string
    {
        return 'Deployments';
    }

    public function items(Viewer $viewer): array
    {
        $sites = Site::query()->whereIn('server_id', $viewer->serverIds())->orderBy('domain')->get();
        $last = Deployment::query()->whereIn('id', Deployment::query()->selectRaw('max(id)')->whereIn('site_id', $sites->pluck('id'))->groupBy('site_id'))->get()->keyBy('site_id');
        $items = [];

        foreach ($sites as $site) {
            $server = $viewer->server($site->server_id);
            $deployment = $last->get($site->id);
            $url = Urls::server($site->server_id, "sites/{$site->id}");

            if ($site->status === SiteStatus::INSTALLATION_FAILED) {
                $items[] = new Item(Item::TODO, "{$site->domain} could not be set up", '', $server, $url);
            } elseif ($deployment?->status === DeploymentStatus::FAILED) {
                $items[] = new Item(Item::TODO, "Deployment of {$site->domain} failed", self::line($deployment->commit_data['message'] ?? ''), $server, $url, since: $deployment->getAttribute('created_at'));
            }
        }

        return $items;
    }
}
