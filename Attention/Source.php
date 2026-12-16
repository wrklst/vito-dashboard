<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention;

use App\Models\Plugin;
use Illuminate\Support\Str;

/**
 * A part of Vito, or a plugin, that knows of things that need attention.
 */
abstract class Source
{
    /** The plugin the findings come from, by the name of its directory. Null: from Vito or this plugin itself. */
    protected const ?string PLUGIN = null;

    /** @var list<Stat> Counted while the items are put together. */
    private array $stats = [];

    abstract public function label(): string;

    /**
     * @return list<Item>
     */
    abstract public function items(Viewer $viewer): array;

    /**
     * Whether this is anything for the person at all.
     */
    public function concerns(Viewer $viewer): bool
    {
        return true;
    }

    /**
     * The plugin that has to be installed and switched on before anything is known here, or null when nothing is
     * missing. The findings of a plugin that was switched off are left alone: they get older by the day.
     */
    public function missing(): ?string
    {
        if (static::PLUGIN === null) {
            return null;
        }

        $class = 'App\\Vito\\Plugins\\Wrklst\\'.static::PLUGIN.'\\Plugin';

        return class_exists($class) && Plugin::query()->where('namespace', $class)->where('is_enabled', true)->exists()
            ? null
            : Str::headline(Str::after(static::PLUGIN, 'Vito'));
    }

    /**
     * How many are as they should be. Known once the items were asked for.
     *
     * @return list<Stat>
     */
    public function stats(): array
    {
        return $this->stats;
    }

    protected function stat(Stat $stat): void
    {
        $this->stats[] = $stat;
    }

    /**
     * @param  array<string, bool>|list<bool>  $each  For each one whether it is as it should be.
     */
    protected function count(array $each, string $what, string $note = '', bool $complete = true): void
    {
        if ($each !== []) {
            $this->stats[] = new Stat(count(array_filter($each)), count($each), $what, $note, $complete);
        }
    }

    /**
     * The first few names of a list, and how many more there are.
     *
     * @param  array<array-key, string>  $names
     */
    protected static function some(array $names, int $show = 4): string
    {
        $names = array_values($names);
        $more = count($names) - $show;

        return $more > 1 ? implode(', ', array_slice($names, 0, $show))." and {$more} more" : implode(', ', $names);
    }

    protected static function line(?string $text, int $length = 220): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) $text)), $length);
    }
}
