<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * For whom the list is made: the servers they may see, and what they may do.
 */
final readonly class Viewer
{
    /**
     * @param  Collection<int, Server>  $servers
     */
    public function __construct(public User $user, public Collection $servers) {}

    /**
     * @return list<int>
     */
    public function serverIds(): array
    {
        return array_values($this->servers->pluck('id')->all());
    }

    public function server(int $id): ?Server
    {
        return $this->servers->firstWhere('id', $id);
    }

    /**
     * Updating and restarting take write access to the project of the server, as in Vito.
     */
    public function canManage(Server $server): bool
    {
        return $this->user->can('update', $server);
    }
}
