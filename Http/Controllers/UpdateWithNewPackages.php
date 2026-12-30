<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Http\Controllers;

use App\Actions\Server\Update;
use App\Models\Server;
use Illuminate\Validation\ValidationException;

/**
 * Updates a server including what needs new packages, above all a new kernel. Vito restarts the server after a new
 * kernel.
 *
 * Up to Vito 4.3 that is an update of its own (`UpdateKernel`). From 4.4 on, Vito installs such updates only once they
 * are approved on its Security page: held-back packages one by one, kernel updates together. Pressing the button on the
 * dashboard is that approval, for exactly the updates Vito knows after asking the server anew.
 */
final class UpdateWithNewPackages
{
    /** Vito up to 4.3. */
    private const string KERNEL_UPDATE = 'App\Actions\Server\UpdateKernel';

    /** Vito from 4.4 on. */
    private const string APPROVAL = 'App\Actions\Server\Security\ManageUpdateApproval';

    /**
     * @throws ValidationException When the updates changed while they were approved.
     */
    public function run(Server $server): void
    {
        if (class_exists(self::KERNEL_UPDATE)) {
            app(self::KERNEL_UPDATE)->updateKernel($server);

            return;
        }

        // Approvals are given for the versions Vito knows. What it knows may be from its last nightly check.
        $server->checkForUpdates();

        $approval = app(self::APPROVAL);
        $packages = collect($server->packageUpdates());

        $heldBack = $packages->where('kind', 'held_back')->where('approved', false)->where('ignored', false)->pluck('candidate', 'name')->all();
        if ($heldBack !== []) {
            $approval->approvePending($server, ['candidates' => $heldBack]);
        }

        $kernel = $packages->where('kind', 'kernel')->pluck('candidate', 'name')->all();
        if ($kernel !== [] && ! $server->kernelUpdatesApproved()) {
            $approval->update($server, ['kernel' => true, 'approved' => true, 'candidates' => $kernel]);
        }

        app(Update::class)->update($server);
    }
}
