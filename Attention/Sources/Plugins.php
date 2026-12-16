<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Models\Plugin;
use App\Models\PluginError;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;

/**
 * Plugins of Vito with a new version, and those Vito switched off because they failed. For administrators only.
 */
class Plugins extends Source
{
    public function label(): string
    {
        return 'Vito plugins';
    }

    public function concerns(Viewer $viewer): bool
    {
        return $viewer->user->isAdmin();
    }

    public function items(Viewer $viewer): array
    {
        $items = [];
        $current = [];

        foreach (Plugin::query()->where('is_installed', true)->orderBy('name')->get() as $plugin) {
            $current[] = ! $plugin->updates_available;
            $name = $plugin->name ?? $plugin->folder;
            $error = $plugin->is_enabled ? null : PluginError::query()->where('plugin_id', $plugin->id)->latest('id')->first();

            // Vito switches a plugin off in the moment it fails. One that was switched off later was by a person.
            if ($error !== null && abs($error->occurred_at->diffInSeconds($plugin->getAttribute('updated_at'))) < 60) {
                $items[] = new Item(Item::URGENT, "{$name} was switched off by an error", self::line($error->error_message), url: url('/admin/plugins'), since: $error->occurred_at);
            }

            if ($plugin->updates_available) {
                $items[] = new Item(Item::TODO, "{$name} has a new version", "Installed is {$plugin->version}.", url: url('/admin/plugins'));
            }
        }

        $this->count($current, 'up to date');

        return $items;
    }
}
