<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention;

use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Backups;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Deployments;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Docker;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Plugins;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Servers;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Sites;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Sources\Wordpress;
use Throwable;

/**
 * Everything that needs attention, put together from all sources.
 */
final class Report
{
    /** @var list<class-string<Source>> In the order of the page. */
    public const array SOURCES = [Sites::class, Servers::class, Backups::class, Docker::class, Wordpress::class, Deployments::class, Plugins::class];

    /** @var array<string, list<Item>> By the label of the source. */
    public array $sections = [];

    /** @var array<string, list<Stat>> By the label of the source. Areas with nothing to count are left out. */
    public array $stats = [];

    /** @var array<string, string> What is not watched, by label, with the plugin that would. */
    public array $missing = [];

    public static function for(Viewer $viewer): self
    {
        $report = new self;

        foreach (self::SOURCES as $class) {
            $source = app($class);
            $label = $source->label();

            try {
                if (! $source->concerns($viewer)) {
                    continue;
                }

                if (($plugin = $source->missing()) !== null) {
                    $report->missing[$label] = $plugin;

                    continue;
                }

                $report->sections[$label] = $source->items($viewer);

                if ($source->stats() !== []) {
                    $report->stats[$label] = $source->stats();
                }
            } catch (Throwable $exception) {
                // One source that fails must neither take the others along nor look as if all were well.
                report($exception);
                $report->sections[$label] = [new Item(Item::URGENT, "{$label}: cannot be read", 'What needs attention here is not known. Is the plugin it comes from up to date? '.$exception->getMessage())];
            }
        }

        return $report;
    }

    /**
     * The items of a level, by the label of their source. Sources without any are left out.
     *
     * @return array<string, list<Item>>
     */
    public function level(string ...$levels): array
    {
        return array_filter(array_map(
            fn (array $items): array => array_values(array_filter($items, fn (Item $item): bool => in_array($item->level, $levels, true))),
            $this->sections,
        ));
    }

    public function count(string $level): int
    {
        return array_sum(array_map(count(...), $this->level($level)));
    }
}
