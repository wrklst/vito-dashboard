<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Inspector;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use Throwable;

/**
 * Asks a server what it needs: one SSH session that only reads.
 *
 * Vito knows how many packages have a newer version, but neither which of them are security updates nor which the
 * next update would leave out (Ubuntu hands updates out in phases). So apt is asked to simulate an update. Whether
 * a restart is due Vito only knows where its monitoring is installed.
 */
class ServerInspector
{
    private const string MARKER = '###attention:';

    public function inspect(Server $server): ServerCheck
    {
        $check = ServerCheck::query()->firstOrNew(['server_id' => $server->id]);
        $started = now();

        try {
            // No server log is written: with hourly checks of every server the logs would drown in them.
            $check->fill([...$this->parse($server->ssh()->exec($this->script(), timeout: 120)), 'recheck_after' => null]);
        } catch (Throwable $exception) {
            // What was known stays, and the server is asked again soon.
            $check->fill(['error' => mb_substr($exception->getMessage(), 0, 1000), 'recheck_after' => now()->addMinutes(10)]);
        }

        // The moment it was asked, not the moment it answered: what was started in between is not in the answer.
        $check->fill(['checked_at' => $started, 'queued_at' => null])->save();

        return $check;
    }

    public function script(): string
    {
        $marker = self::MARKER;

        return <<<BASH
        export LC_ALL=C
        echo "{$marker}reboot"
        if [ -f /var/run/reboot-required ]; then echo yes; sort -u /var/run/reboot-required.pkgs 2>/dev/null || true; fi
        simulate() {
            if OUT=\$(apt-get -s "\$2" 2>&1); then echo "{$marker}\$1"; printf '%s\\n' "\$OUT" | grep '^Inst ' || true
            else echo "{$marker}apt_failed"; printf '%s\\n' "\$OUT" | tail -n 5; fi
        }
        if command -v apt-get >/dev/null 2>&1; then simulate upgrade upgrade; simulate full dist-upgrade; fi
        echo "{$marker}units"
        systemctl list-units --failed --no-legend --plain --full 2>/dev/null || true
        echo "{$marker}programs"
        sudo -n supervisorctl status 2>/dev/null || true
        echo "{$marker}disks"
        df -Pk 2>/dev/null || true
        echo "{$marker}inodes"
        df -Pi 2>/dev/null || true
        echo "{$marker}end"
        BASH;
    }

    /**
     * @return array<string, mixed>
     */
    public function parse(string $output): array
    {
        $sections = $this->sections($output);

        if (! isset($sections['end'])) {
            return ['error' => 'The answer of the server was cut off before its end.', 'recheck_after' => now()->addMinutes(10)];
        }

        $reboot = $sections['reboot'] ?? [];

        return [
            'reboot_required' => ($reboot[0] ?? '') === 'yes',
            'reboot_packages' => array_slice($reboot, 1, 30),
            'packages' => $this->packages($sections['upgrade'] ?? [], $sections['full'] ?? []),
            'units' => $this->units($sections['units'] ?? []),
            'programs' => $this->programs($sections['programs'] ?? []),
            'disks' => $this->disks($sections['disks'] ?? [], $sections['inodes'] ?? []),
            'warnings' => isset($sections['apt_failed']) ? ['apt cannot work out what to update: '.mb_substr(implode(' ', $sections['apt_failed']), 0, 500)] : [],
            'error' => null,
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function sections(string $output): array
    {
        $sections = [];
        $current = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);

            if (str_starts_with($line, self::MARKER)) {
                $current = substr($line, strlen(self::MARKER));
                $sections[$current] = [];
            } elseif ($current !== null && $line !== '') {
                $sections[$current][] = $line;
            }
        }

        return $sections;
    }

    /**
     * @param  list<string>  $upgrade  What "apt-get upgrade" would install.
     * @param  list<string>  $full  What "apt-get dist-upgrade" would install: also what needs new packages.
     * @return list<array{name: string, version: string, security: bool, extra: bool}>
     */
    private function packages(array $upgrade, array $full): array
    {
        $packages = [];

        foreach ([[$full, true], [$upgrade, false]] as [$lines, $extra]) {
            foreach ($lines as $line) {
                // Inst openssl [3.0.13-0ubuntu3.4] (3.0.13-0ubuntu3.5 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])
                if (preg_match('/^Inst (\S+)(?: \[[^\]]*\])? \((\S+) ([^\[)]*)/', $line, $match) === 1) {
                    $packages[$match[1]] = ['name' => $match[1], 'version' => $match[2], 'security' => stripos($match[3], '-security') !== false, 'extra' => $extra];
                }
            }
        }

        // Security updates first: the page names only the first few.
        usort($packages, fn (array $a, array $b): int => [$b['security'], $a['name']] <=> [$a['security'], $b['name']]);

        return $packages;
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{name: string, description: string}>
     */
    private function units(array $lines): array
    {
        $units = [];

        foreach ($lines as $line) {
            if (preg_match('/^(?:● )?(\S+\.\w+)\s+\S+\s+failed\s+\S+\s*(.*)$/u', $line, $match) === 1) {
                $units[] = ['name' => preg_replace('/\.service$/', '', $match[1]), 'description' => $match[2]];
            }
        }

        return $units;
    }

    /**
     * The processes supervisor could not start or gave up on. One that was stopped is somebody's decision.
     *
     * @param  list<string>  $lines
     * @return list<array{name: string, state: string, detail: string}>
     */
    private function programs(array $lines): array
    {
        $programs = [];

        foreach ($lines as $line) {
            if (preg_match('/^(\S+)\s+(FATAL|BACKOFF)\s*(.*)$/', $line, $match) === 1) {
                $programs[] = ['name' => $match[1], 'state' => $match[2], 'detail' => $match[3]];
            }
        }

        return $programs;
    }

    /**
     * How full the disks are, in space and in files. Only real devices: the rest is memory or a view of one of them.
     *
     * @param  list<string>  $space
     * @param  list<string>  $inodes
     * @return list<array{mount: string, percent: int, inodes: int}>
     */
    private function disks(array $space, array $inodes): array
    {
        $read = function (array $lines): array {
            $found = [];

            foreach ($lines as $line) {
                if (preg_match('/^(\/dev\/(?!loop)\S+)\s+\d+\s+\d+\s+\d+\s+(\d+)%\s+(\/.*)$/', $line, $match) === 1) {
                    // A device that is mounted in several places is one disk.
                    $found[$match[1]] ??= ['mount' => $match[3], 'percent' => (int) $match[2]];
                }
            }

            return $found;
        };

        $files = $read($inodes);
        $disks = [];

        foreach ($read($space) as $device => $disk) {
            $disks[] = [...$disk, 'inodes' => $files[$device]['percent'] ?? 0];
        }

        return $disks;
    }
}
