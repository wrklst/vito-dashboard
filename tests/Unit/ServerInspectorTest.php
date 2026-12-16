<?php

use App\Vito\Plugins\Wrklst\VitoDashboard\Inspector\ServerInspector;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class);

test('what a server needs is read from its answer', function (): void {
    $found = (new ServerInspector)->parse(vdOutput());

    expect($found['error'])->toBeNull()
        ->and($found['reboot_required'])->toBeTrue()
        ->and($found['reboot_packages'])->toBe(['linux-base', 'linux-image-6.8.0-90-generic'])
        // Security updates first; what only a full upgrade installs is marked.
        ->and(array_map(fn (array $package): array => [$package['name'], $package['security'], $package['extra']], $found['packages']))->toBe([
            ['libssl3t64', true, false],
            ['linux-image-6.8.0-91-generic', true, true],
            ['linux-image-generic', true, true],
            ['tzdata', false, false],
        ])
        ->and($found['packages'][0]['version'])->toBe('3.0.13-0ubuntu3.5')
        ->and($found['units'])->toBe([['name' => 'php8.5-fpm', 'description' => 'The PHP 8.5 FastCGI Process Manager']])
        // Stopped is a decision, gave up is not.
        ->and(array_column($found['programs'], 'name'))->toBe(['12:12_00'])
        // Memory and snaps are no disks, and a disk that is mounted twice is one.
        ->and($found['disks'])->toBe([['mount' => '/', 'percent' => 85, 'inodes' => 3], ['mount' => '/mnt/my volume', 'percent' => 1, 'inodes' => 99]]);
});

test('an answer that was cut off or an apt that cannot say is not taken for a server without updates', function (): void {
    $inspector = new ServerInspector;

    expect($inspector->parse("###attention:reboot\n###attention:upgrade\n"))->toHaveKey('error')->not->toHaveKey('packages')
        ->and($inspector->parse(vdOutput(['apt_failed' => 'E: Unmet dependencies.']))['warnings'])->toBe(['apt cannot work out what to update: E: Unmet dependencies.']);
});

test('the script runs under "set -e", only reads, and survives commands that are missing or fail', function (): void {
    $bin = sys_get_temp_dir().'/vd-'.bin2hex(random_bytes(6));
    mkdir($bin, 0700);

    $run = function (array $commands) use ($bin): string {
        array_map(unlink(...), glob("{$bin}/*") ?: []);

        foreach ($commands as $name => $body) {
            file_put_contents("{$bin}/{$name}", "#!/bin/bash\necho \"{$name} \$*\" >> {$bin}/calls\n{$body}\n");
            chmod("{$bin}/{$name}", 0755);
        }

        file_put_contents("{$bin}/script.sh", 'set -e; '.(new ServerInspector)->script());
        exec("env -i PATH={$bin}:/usr/bin:/bin /bin/bash {$bin}/script.sh 2>&1", $lines, $status);
        expect($status)->toBe(0);

        return implode("\n", $lines);
    };

    $output = $run([
        'apt-get' => 'if [ "$2" = "upgrade" ]; then echo "Inst a [1] (2 Ubuntu:24.04/noble-security [amd64])"; else echo "Conf a"; fi',
        'systemctl' => 'exit 1', 'sudo' => 'echo "7:7_00 FATAL gave up"; exit 3', 'df' => 'exit 1',
    ]);
    $found = (new ServerInspector)->parse($output);

    expect($found['error'])->toBeNull()
        ->and(array_column($found['packages'], 'name'))->toBe(['a'])
        ->and(array_column($found['programs'], 'name'))->toBe(['7:7_00'])
        ->and(file_get_contents("{$bin}/calls"))->toContain('apt-get -s upgrade')->toContain('apt-get -s dist-upgrade')->toContain('sudo -n supervisorctl status')
        ->not->toMatch('/apt-get (?!-s )/');

    $found = (new ServerInspector)->parse($run(['apt-get' => 'echo "E: broken"; exit 100', 'sudo' => 'exit 1', 'systemctl' => 'exit 0', 'df' => 'exit 0']));
    expect($found['error'])->toBeNull()->and($found['warnings'])->toBe(['apt cannot work out what to update: E: broken']);

    array_map(unlink(...), glob("{$bin}/*") ?: []);
    rmdir($bin);
});
