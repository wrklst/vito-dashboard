<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Attention;

use App\Models\Server;
use Carbon\CarbonInterface;

/**
 * One thing that needs attention.
 */
final readonly class Item
{
    /** Something is broken or about to break. */
    public const string URGENT = 'urgent';

    /** Something is waiting to be done. */
    public const string TODO = 'todo';

    /** Somebody took care of it already and it is being done. It is shown and not counted. */
    public const string BUSY = 'busy';

    /**
     * @param  ?string  $url  Where it is taken care of.
     * @param  ?string  $action  What can be done about it right here: one of ServerCheck::ACTIONS.
     */
    public function __construct(
        public string $level,
        public string $title,
        public string $detail = '',
        public ?Server $server = null,
        public ?string $url = null,
        public ?string $action = null,
        public ?CarbonInterface $since = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'level' => $this->level,
            'title' => $this->title,
            'detail' => $this->detail,
            'server_id' => $this->server?->id,
            'server' => $this->server?->name,
            'since' => $this->since?->toIso8601String(),
            'url' => $this->url,
        ];
    }
}
