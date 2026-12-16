<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Versions;

use App\Models\Plugin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Which versions of Vito and its plugins are installed, and which are the newest.
 */
class Versions
{
    public const string CACHE = 'vito-dashboard:versions';

    public const string CURRENT = 'current';

    public const string OUTDATED = 'outdated';

    /** A release is out, the image for this machine is not there yet: nothing to do for now. */
    public const string PENDING = 'pending';

    public const string UNKNOWN = 'unknown';

    /** A plugin that did not come from GitHub. */
    public const string LOCAL = 'local';

    public function __construct(private readonly Installation $installation) {}

    /**
     * Ask GitHub for the newest releases, and Docker Hub for the image of Vito. What cannot be asked keeps the last
     * answer, which counts for three days.
     */
    public function check(): void
    {
        $known = $this->known();

        try {
            $known['vito'] = $this->newestVito() ?? $known['vito'] ?? null;
        } catch (Throwable $exception) {
            report($exception);
        }

        foreach (Plugin::query()->whereNotNull('repo')->get() as $plugin) {
            try {
                if (preg_match('#^https://github\.com/([\w.-]+)/([\w.-]+?)(?:\.git)?/?$#', (string) $plugin->repo, $match) !== 1) {
                    continue;
                }

                $release = $this->get("https://api.github.com/repos/{$match[1]}/{$match[2]}/releases/latest");

                if (! is_string($release['tag_name'] ?? null)) {
                    continue;
                }

                $known['plugins'][$plugin->id] = ['latest' => $release['tag_name'], 'url' => $this->link($release), 'checked_at' => now()->toIso8601String()];
                // What the button "Check for updates" in Admin → Plugins writes down, so that page knows, too.
                Plugin::query()->whereKey($plugin->id)->toBase()->update(['updates_available' => $this->newer($release['tag_name'], (string) $plugin->version)]);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        Cache::forever(self::CACHE, $known);
    }

    /**
     * @return array{name: string, installed: string, latest: ?string, state: string, url: ?string, tag: ?string}
     */
    public function vito(): array
    {
        $known = $this->known()['vito'] ?? null;
        $installed = $this->installation->version();
        $latest = $known['latest'] ?? null;

        $state = match (true) {
            $latest !== null && $this->newer($latest, $installed) => $this->installation->inDocker() && ($known['image'] ?? null) === false ? self::PENDING : self::OUTDATED,
            $this->fresh($known) => self::CURRENT,
            default => self::UNKNOWN,
        };

        return ['name' => 'Vito', 'installed' => $installed, 'latest' => $latest, 'state' => $state, 'url' => $known['url'] ?? null,
            'tag' => $latest !== null && $this->installation->inDocker() ? Installation::IMAGE.':'.$this->installation->tag($latest) : null];
    }

    /**
     * @return list<array{name: string, installed: string, latest: ?string, state: string, url: ?string, enabled: bool}>
     */
    public function plugins(): array
    {
        $known = $this->known()['plugins'] ?? [];
        $rows = [];

        foreach (Plugin::query()->where('is_installed', true)->orderBy('name')->get() as $plugin) {
            $last = $known[$plugin->id] ?? null;
            $newer = $last !== null && $this->newer($last['latest'], (string) $plugin->version);

            $rows[] = [
                'name' => $plugin->name ?? $plugin->folder,
                'installed' => ltrim((string) $plugin->version, 'v'),
                // Vito may know of a newer version than the one that was looked up here.
                'latest' => $newer ? ltrim($last['latest'], 'v') : null,
                'state' => match (true) {
                    $plugin->updates_available || $newer => self::OUTDATED,
                    blank($plugin->repo) => self::LOCAL,
                    $this->fresh($last) => self::CURRENT,
                    default => self::UNKNOWN,
                },
                'url' => $last['url'] ?? null,
                'enabled' => $plugin->is_enabled,
            ];
        }

        return $rows;
    }

    /**
     * @return array{latest: string, url: ?string, image: ?bool, checked_at: string}|null
     */
    private function newestVito(): ?array
    {
        // Who runs a pre-release is told of the next one; everybody else only of stable versions.
        $early = preg_match('/[a-z]/i', $this->installation->version()) === 1;
        $newest = null;

        foreach ($this->get('https://api.github.com/repos/vitodeploy/vito/releases?per_page=30') as $release) {
            if (! is_string($release['tag_name'] ?? null) || ($release['draft'] ?? false) || (($release['prerelease'] ?? false) && ! $early)) {
                continue;
            }

            if ($newest === null || $this->newer($release['tag_name'], $newest['tag_name'])) {
                $newest = $release;
            }
        }

        if ($newest === null) {
            return null;
        }

        $latest = ltrim($newest['tag_name'], 'v');

        return ['latest' => $latest, 'url' => $this->link($newest), 'image' => $this->installation->inDocker() ? $this->imageExists($latest) : null, 'checked_at' => now()->toIso8601String()];
    }

    private function imageExists(string $version): ?bool
    {
        $status = rescue(fn (): int => Http::timeout(15)->get('https://hub.docker.com/v2/repositories/'.Installation::IMAGE.'/tags/'.rawurlencode($this->installation->tag($version)))->status(), 0);

        return match ($status) {
            200 => true,
            404 => false,
            default => null,
        };
    }

    /**
     * @return array<array-key, mixed>
     */
    private function get(string $url): array
    {
        return (array) Http::timeout(15)->withUserAgent('vito-dashboard')->acceptJson()->get($url)->throw()->json();
    }

    /**
     * @param  array<string, mixed>  $release
     */
    private function link(array $release): ?string
    {
        $url = $release['html_url'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://github.com/') ? $url : null;
    }

    private function newer(string $version, string $than): bool
    {
        return version_compare(ltrim($version, 'v'), ltrim($than, 'v'), '>');
    }

    /**
     * @param  array<string, mixed>|null  $entry
     */
    private function fresh(?array $entry): bool
    {
        return $entry !== null && Carbon::parse($entry['checked_at'])->gt(now()->subDays(3));
    }

    /**
     * @return array<string, mixed>
     */
    private function known(): array
    {
        $known = Cache::get(self::CACHE);

        return is_array($known) ? $known : [];
    }
}
