<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Versions;

/**
 * How this Vito is installed, as far as it can be seen from the inside.
 */
class Installation
{
    public const string IMAGE = 'vitodeploy/vito';

    public function __construct(
        private readonly string $dockerFile = '/.dockerenv',
        private readonly string $mounts = '/proc/self/mountinfo',
        private readonly ?string $machine = null,
        private readonly ?string $plugins = null,
    ) {}

    public function version(): string
    {
        return ltrim((string) config('app.version'), 'v');
    }

    public function inDocker(): bool
    {
        return is_file($this->dockerFile);
    }

    public function onArm(): bool
    {
        return in_array(strtolower($this->machine ?? php_uname('m')), ['aarch64', 'arm64'], true);
    }

    /**
     * The tag of Vito's image for a version. Vito publishes its images for ARM under tags of their own.
     */
    public function tag(string $version): string
    {
        return $version.($this->onArm() ? '-arm64' : '');
    }

    /**
     * Whether the plugins outlive the container: their directory, or one around it, is a mount of its own. Null where
     * that does not matter or cannot be seen.
     */
    public function keepsPlugins(): ?bool
    {
        if (! $this->inDocker() || ! is_readable($this->mounts)) {
            return null;
        }

        $directory = $this->plugins ?? app_path('Vito/Plugins');

        foreach (file($this->mounts, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $point = explode(' ', $line)[4] ?? '/';

            if ($point !== '/' && str_starts_with("{$directory}/", rtrim($point, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    public function describe(): string
    {
        return $this->inDocker() ? 'Docker, '.($this->onArm() ? 'ARM' : 'x86') : '';
    }
}
