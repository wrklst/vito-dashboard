<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Enums\BackupFileStatus;
use App\Enums\SiteStatus;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;

/**
 * Backups that failed, are missing or were never set up, from the plugin Backup Policies, and failed ones of Vito.
 */
class Backups extends Source
{
    protected const ?string PLUGIN = 'VitoBackupPolicies';

    public function label(): string
    {
        return 'Backups';
    }

    public function items(Viewer $viewer): array
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = Site::query()->whereIn('server_id', $viewer->serverIds())->where('status', SiteStatus::READY)->orderBy('domain')->get();
        $plans = SitePlan::query()->whereIn('site_id', $sites->pluck('id'))->get()->keyBy('site_id');
        $runs = SiteRun::query()->whereIn('site_id', $sites->pluck('id'))->where('trigger', '!=', SiteRun::BEFORE_RESTORE)->whereIn('status', [SiteRun::CREATED, SiteRun::FAILED])
            ->orderByDesc('id')->get(['id', 'site_id', 'status', 'message', 'finished_at', 'created_at'])->groupBy('site_id');
        $oldest = now()->subHours(max(1, (int) config('vito-dashboard.backup_max_age_hours', 36)));
        $items = [];
        $without = [];
        $safe = [];
        $off = 0;

        foreach ($sites as $site) {
            $server = $viewer->server($site->server_id);
            $plan = $plans->get($site->id);

            if ($plan === null) {
                $without[$site->server_id][] = $site->domain;
                $safe[] = false;

                continue;
            }

            // Switched off is somebody's decision.
            if (! $plan->enabled) {
                $off++;

                continue;
            }

            $last = $runs->get($site->id)?->first();
            $good = $runs->get($site->id)?->firstWhere('status', SiteRun::CREATED);
            // Without any good backup the plan itself has to be old enough to have had its night.
            $missing = ($good->created_at ?? $plan->getAttribute('created_at'))?->lt($oldest) ?? false;

            $safe[] = $good !== null && ! $missing;

            if ($last?->status === SiteRun::FAILED || $missing) {
                $items[] = new Item(
                    $missing ? Item::URGENT : Item::TODO,
                    $last?->status === SiteRun::FAILED ? "Backup of {$site->domain} failed" : "No new backup of {$site->domain}",
                    trim(($good === null ? 'There is no good backup.' : "The last good one is from {$good->created_at?->diffForHumans()}.").' '.($last?->status === SiteRun::FAILED ? self::line($last->message) : 'Nothing was tried since. Is the scheduler of Vito running?')),
                    $server, Urls::server($site->server_id, 'backups'), since: $last?->status === SiteRun::FAILED ? $last->finished_at : null,
                );
            }
        }

        foreach ($without as $serverId => $domains) {
            $items[] = new Item(Item::TODO, count($domains).' '.(count($domains) === 1 ? 'site is' : 'sites are').' not backed up', self::some($domains), $viewer->server($serverId), Urls::server($serverId, 'backups'));
        }

        $this->count($safe, count($safe) === 1 ? 'site backed up' : 'sites backed up', $off > 0 ? "{$off} switched off" : '');

        return [...$items, ...$this->native($viewer)];
    }

    /**
     * Vito's own backups, where there are any: the last file of each tells.
     *
     * @return list<Item>
     */
    private function native(Viewer $viewer): array
    {
        $backups = Backup::query()->whereIn('server_id', $viewer->serverIds())->where('enabled', true)->with('database')->get();
        $last = BackupFile::query()->whereIn('id', BackupFile::query()->selectRaw('max(id)')->whereIn('backup_id', $backups->pluck('id'))->groupBy('backup_id'))->get()->keyBy('backup_id');
        $items = [];

        foreach ($backups as $backup) {
            $file = $last->get($backup->id);

            if ($file?->status === BackupFileStatus::FAILED) {
                $items[] = new Item(Item::URGENT, 'Backup of '.($backup->database->name ?? $backup->path).' failed', self::line($file->message ?? 'One of Vito\'s own backups.'), $viewer->server($backup->server_id),
                    Urls::server($backup->server_id, "backups/{$backup->id}"), since: $file->getAttribute('created_at'));
            }
        }

        return $items;
    }
}
