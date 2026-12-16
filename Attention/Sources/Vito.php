<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources;

use App\Models\Plugin;
use App\Models\PluginError;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Source;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Stat;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Installation;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Versions;

/**
 * New versions of Vito and its plugins, and plugins Vito switched off because they failed. For administrators only.
 */
class Vito extends Source
{
    public function __construct(private readonly Versions $versions, private readonly Installation $installation) {}

    public function label(): string
    {
        return 'Vito';
    }

    public function concerns(Viewer $viewer): bool
    {
        return $viewer->user->isAdmin();
    }

    public function items(Viewer $viewer): array
    {
        $items = [...$this->vito(), ...$this->failed()];
        $current = [];

        foreach ($this->versions->plugins() as $plugin) {
            // Nobody can say whether a plugin that came from nowhere is the newest.
            if ($plugin['state'] !== Versions::LOCAL) {
                $current[] = $plugin['state'] === Versions::CURRENT;
            }

            if ($plugin['state'] === Versions::OUTDATED) {
                $items[] = new Item(Item::TODO, $plugin['name'].($plugin['latest'] === null ? ' has a new version' : " {$plugin['latest']} is out"), "Installed is {$plugin['installed']}.", url: url('/admin/plugins'));
            }
        }

        $this->count($current, count($current) === 1 ? 'plugin up to date' : 'plugins up to date');

        return $items;
    }

    /**
     * @return list<Item>
     */
    private function vito(): array
    {
        $vito = $this->versions->vito();
        $items = [];

        $this->stat(match ($vito['state']) {
            Versions::CURRENT => new Stat(1, 1, label: "{$vito['installed']} up to date"),
            Versions::PENDING => new Stat(1, 1, note: "{$vito['latest']} is out, its image is not there yet", label: "{$vito['installed']} up to date"),
            Versions::OUTDATED => new Stat(0, 1, label: "{$vito['installed']}, {$vito['latest']} is out"),
            default => new Stat(0, 1, label: "{$vito['installed']}, newest not known"),
        });

        if ($vito['state'] === Versions::OUTDATED) {
            $items[] = new Item(Item::TODO, "Vito {$vito['latest']} is out", "Installed is {$vito['installed']}. ".($vito['tag'] !== null
                ? "Pull {$vito['tag']} and recreate the container."
                : 'Run scripts/update.sh as the user vito.'), url: $vito['url']);
        }

        if ($this->installation->keepsPlugins() === false) {
            $items[] = new Item(Item::TODO, 'The plugins are lost when the Vito container is replaced', 'Their directory is not in a volume. Copy it out and mount a volume at '.app_path('Vito/Plugins').' before the next update.', url: 'https://github.com/wrklst/vito-dashboard#vito-in-docker');
        }

        return $items;
    }

    /**
     * @return list<Item>
     */
    private function failed(): array
    {
        $items = [];

        foreach (Plugin::query()->where('is_installed', true)->where('is_enabled', false)->orderBy('name')->get() as $plugin) {
            $error = PluginError::query()->where('plugin_id', $plugin->id)->latest('id')->first();

            // Vito switches a plugin off in the moment it fails. One that was switched off later was by a person.
            if ($error !== null && $error->occurred_at->diffInSeconds($plugin->getAttribute('updated_at'), true) < 60) {
                $items[] = new Item(Item::URGENT, ($plugin->name ?? $plugin->folder).' was switched off by an error', self::line($error->error_message), url: url('/admin/plugins'), since: $error->occurred_at);
            }
        }

        return $items;
    }
}
