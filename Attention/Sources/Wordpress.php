<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Enums\ServerStatus;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Illuminate\Support\Str;

/**
 * WordPress sites with updates, from the plugin WordPress Overview.
 */
class Wordpress extends Source
{
    protected const ?string PLUGIN = 'VitoWordpressOverview';

    public function label(): string
    {
        return 'WordPress';
    }

    public function items(Viewer $viewer): array
    {
        app(SchemaManager::class)->ensureInstalled();

        $items = [];
        $stale = [];
        $current = [];

        $records = WordpressSite::query()->whereIn('server_id', $viewer->serverIds())->with('site')->get()
            ->sortBy(fn (WordpressSite $record): string => (string) $record->site?->domain);

        foreach ($records as $record) {
            $server = $viewer->server($record->server_id);

            if ($record->site !== null && $record->isWordpress()) {
                $current[] = $server?->status === ServerStatus::READY && $record->status !== WordpressSite::FAILED && ! $record->isStale() && ! $record->isUpdating() && $record->waiting() === [];
            }

            if ($record->site === null || $server === null || $server->status !== ServerStatus::READY) {
                continue;
            }

            $domain = $record->site->domain;

            if ($record->isUpdating()) {
                $items[] = new Item(Item::BUSY, "{$domain} is being updated", '', $server, Urls::inVito());

                continue;
            }

            // A site that was never seen to run WordPress is not one that fails to answer.
            if ($record->status === WordpressSite::FAILED && $record->wp_version !== null) {
                $items[] = new Item(Item::TODO, "{$domain} could not be checked", self::line($record->error), $server, Urls::inVito());

                continue;
            }

            if (! $record->isWordpress()) {
                continue;
            }

            if ($record->isStale()) {
                $stale[] = $domain;
            }

            // Older versions of the plugin do not look at images and have no such attribute.
            $images = $record->getAttribute('images');
            $broken = is_array($images) ? (int) ($images['count'] ?? 0) : 0;

            if ($broken > 0) {
                $items[] = new Item(Item::TODO, "{$domain}: {$broken} article ".Str::plural('image', $broken).' incomplete',
                    'A page that shows one of them may fail. "Repair images" makes the missing sizes.', $server, Urls::inVito());
            }

            // From WordPress Overview 0.5.1 on: images whose file is gone, which no repair brings back.
            $lost = is_array($images) ? (int) ($images['lost'] ?? 0) : 0;

            if ($lost > 0) {
                $items[] = new Item(Item::TODO, "{$domain}: {$lost} article ".Str::plural('image', $lost).' without file',
                    'The file is no longer on the server. Upload the image again, or choose another one for the article.', $server, Urls::inVito());
            }

            $waiting = $record->waiting();

            if ($waiting !== []) {
                $failed = $record->update_status === WordpressSite::UPDATE_FAILED;
                $items[] = new Item($failed ? Item::URGENT : Item::TODO, $domain.': '.($failed ? 'the update failed, ' : '').count($waiting).' '.Str::plural('update', count($waiting)).($failed ? ' waiting' : ''),
                    self::some($waiting), $server, Urls::inVito(), since: $failed ? $record->update_finished_at : null);
            }
        }

        if ($stale !== []) {
            $items[] = new Item(Item::TODO, count($stale).' WordPress '.Str::plural('site', count($stale)).' not checked lately', self::some($stale), url: Urls::inVito());
        }

        $this->count($current, count($current) === 1 ? 'site up to date' : 'sites up to date');

        return $items;
    }
}
