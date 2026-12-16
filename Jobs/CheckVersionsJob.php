<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Jobs;

use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Versions;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class CheckVersionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(Versions $versions): void
    {
        $versions->check();
    }
}
