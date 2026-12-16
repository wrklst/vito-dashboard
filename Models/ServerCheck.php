<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Models;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDashboard\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a server said when it was last asked what it needs.
 *
 * @property int $id
 * @property int $server_id
 * @property bool $reboot_required
 * @property ?list<string> $reboot_packages
 * @property ?list<array{name: string, version: string, security: bool, extra: bool}> $packages
 * @property ?list<array{name: string, description: string}> $units
 * @property ?list<array{name: string, state: string, detail: string}> $programs
 * @property ?list<array{mount: string, percent: int, inodes: int}> $disks
 * @property ?list<string> $warnings
 * @property ?string $error
 * @property ?Carbon $checked_at
 * @property ?Carbon $queued_at
 * @property ?string $action
 * @property ?Carbon $action_at
 * @property ?Carbon $recheck_after
 */
class ServerCheck extends Model
{
    public const string UPDATE = 'update';

    /** Updates that bring new packages along, as a new kernel does. Vito restarts the server after them. */
    public const string KERNEL = 'kernel';

    public const string RESTART = 'restart';

    public const array ACTIONS = [self::UPDATE, self::KERNEL, self::RESTART];

    protected $table = SchemaManager::SERVERS;

    protected $guarded = [];

    /**
     * Whether something that was started from the page is still on its way: until the server was asked again, and
     * for half an hour at most, so a worker that died cannot hide anything for good.
     */
    public function isBusy(): bool
    {
        return $this->action_at !== null && $this->action_at->gt(now()->subMinutes(30))
            && ($this->checked_at === null || $this->checked_at->lte($this->action_at));
    }

    public function isQueued(): bool
    {
        return $this->queued_at !== null && $this->queued_at->gt(now()->subMinutes(15));
    }

    /**
     * Whether the server should be asked again: the last answer is old, something was done since, or Vito itself
     * looked for updates or installed some.
     */
    public function isDue(Server $server): bool
    {
        if ($this->isQueued()) {
            return false;
        }

        return $this->checked_at === null
            || $this->checked_at->lte(now()->subMinutes(self::interval())->addMinute())
            || ($this->recheck_after !== null && $this->recheck_after->lte(now()))
            || ($server->last_update_check !== null && $server->last_update_check->gt($this->checked_at));
    }

    public function isStale(): bool
    {
        return $this->checked_at !== null && $this->checked_at->lt(now()->subMinutes(3 * self::interval()));
    }

    /**
     * Whether it is known that nothing is waiting to be installed and no restart is due.
     */
    public function isCurrent(): bool
    {
        return $this->checked_at !== null && $this->error === null && ! $this->isStale() && ! $this->isBusy()
            && ($this->warnings ?? []) === [] && ($this->packages ?? []) === [] && ! $this->reboot_required;
    }

    public static function interval(): int
    {
        return max(5, (int) config('vito-dashboard.check_interval_minutes', 60));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server_id' => 'integer',
            'reboot_required' => 'boolean',
            'reboot_packages' => 'array',
            'packages' => 'array',
            'units' => 'array',
            'programs' => 'array',
            'disks' => 'array',
            'warnings' => 'array',
            'checked_at' => 'datetime',
            'queued_at' => 'datetime',
            'action_at' => 'datetime',
            'recheck_after' => 'datetime',
        ];
    }
}
