<?php

use App\Models\Plugin as VitoPlugin;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;

/**
 * What the script of the inspector prints on an Ubuntu server.
 *
 * @param  array<string, string>  $with  Replaces sections.
 */
function vdOutput(array $with = []): string
{
    $sections = [
        'reboot' => "yes\nlinux-base\nlinux-image-6.8.0-90-generic",
        'upgrade' => "Inst libssl3t64 [3.0.13-0ubuntu3.4] (3.0.13-0ubuntu3.5 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])\n"
            .'Inst tzdata [2025a-0ubuntu0.24.04] (2025b-0ubuntu0.24.04 Ubuntu:24.04/noble-updates [all])',
        'full' => "Inst libssl3t64 [3.0.13-0ubuntu3.4] (3.0.13-0ubuntu3.5 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])\n"
            ."Inst tzdata [2025a-0ubuntu0.24.04] (2025b-0ubuntu0.24.04 Ubuntu:24.04/noble-updates [all])\n"
            ."Inst linux-image-6.8.0-91-generic (6.8.0-91.92 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64])\n"
            .'Inst linux-image-generic [6.8.0-90.91] (6.8.0-91.92 Ubuntu:24.04/noble-updates, Ubuntu:24.04/noble-security [amd64]) []',
        'units' => 'php8.5-fpm.service loaded failed failed The PHP 8.5 FastCGI Process Manager',
        'programs' => "12:12_00                         FATAL     Exited too quickly (process log may have details)\n13:13_00                         RUNNING   pid 812, uptime 3 days, 1:02:03\n14:14_00                         STOPPED   Dec 01 10:00 AM",
        'disks' => "Filesystem     1024-blocks     Used Available Capacity Mounted on\ntmpfs               789012     1200    787812       1% /run\n/dev/sda1         78620712 66827605  11793107      85% /\n/dev/sda1         78620712 66827605  11793107      85% /var/lib/docker\n/dev/loop3           65536    65536         0     100% /snap/core/1\n/dev/sdb          10218772   102187  10116585       1% /mnt/my volume",
        'inodes' => "Filesystem      Inodes  IUsed   IFree IUse% Mounted on\n/dev/sda1      9768960 293068 9475892    3% /\n/dev/sdb        655360 648806    6554   99% /mnt/my volume",
        'end' => '',
        ...$with,
    ];

    return implode("\n", array_map(fn (string $name, string $text): string => "###attention:{$name}\n{$text}", array_keys($sections), $sections))."\n";
}

/**
 * A server that was asked and needs nothing.
 */
function vdCheck(Server $server, array $with = []): ServerCheck
{
    return ServerCheck::query()->updateOrCreate(['server_id' => $server->id], [
        'reboot_required' => false, 'packages' => [], 'units' => [], 'programs' => [], 'disks' => [], 'warnings' => [], 'error' => null, 'checked_at' => now(), ...$with,
    ]);
}

/**
 * Have Vito know a plugin as installed and switched on.
 */
function vdPlugin(string $directory, array $with = []): VitoPlugin
{
    return VitoPlugin::query()->create([
        'name' => $directory, 'namespace' => "App\\Vito\\Plugins\\Wrklst\\{$directory}\\Plugin", 'folder' => "Wrklst/{$directory}", 'username' => 'wrklst', 'version' => 'v1.0.0',
        'is_installed' => true, 'is_enabled' => true, 'updates_available' => false, ...$with,
    ]);
}

/**
 * A container as the Docker plugin keeps it.
 */
function vdContainer(string $service, array $with = []): array
{
    return [
        'id' => hash('sha256', $service), 'name' => "helpdesk-{$service}-1", 'image' => "example/{$service}:1.0.0", 'image_id' => '', 'project' => 'helpdesk', 'service' => $service,
        'working_dir' => '/srv/helpdesk', 'config_files' => ['/srv/helpdesk/compose.yml'], 'env_files' => [], 'version_label' => null, 'state' => 'running', 'health' => null, 'exit_code' => 0,
        'oom_killed' => false, 'started_at' => '2026-12-01T06:00:00Z', 'finished_at' => null, 'created_at' => '2026-11-01T06:00:00Z', 'restart_policy' => 'unless-stopped', 'restart_count' => 0, 'ports' => [], ...$with,
    ];
}
