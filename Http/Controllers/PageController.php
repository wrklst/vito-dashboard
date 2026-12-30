<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Http\Controllers;

use App\Actions\Server\RebootServer;
use App\Actions\Server\Update;
use App\Enums\ServerStatus;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Report;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDashboard\Jobs\CheckVersionsJob;
use App\Vito\Plugins\Wrklst\VitoDashboard\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Installation;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Versions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * The page: what needs attention on the servers a person may see, and the few things that can be done right there.
 */
class PageController extends Controller
{
    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();

        $viewer = $this->viewer($request);
        $checks = ServerCheck::query()->whereIn('server_id', $viewer->serverIds())->get();
        $ready = $viewer->servers->where('status', ServerStatus::READY);
        $report = Report::for($viewer);
        $checking = $checks->contains(fn (ServerCheck $check): bool => $check->isQueued());

        return view()->file(dirname(__DIR__, 2).'/resources/views/dashboard.blade.php', [
            'report' => $report,
            'versions' => $viewer->user->isAdmin() ? [app(Versions::class)->vito(), ...app(Versions::class)->plugins()] : [],
            'installation' => app(Installation::class)->describe(),
            'viewer' => $viewer,
            'checking' => $checking,
            // Servers that were never asked: nothing about them must not read as "all is well".
            'unasked' => $ready->whereNotIn('id', $checks->whereNotNull('checked_at')->pluck('server_id'))->pluck('name')->values()->all(),
            'oldest' => $checks->whereIn('server_id', $ready->pluck('id'))->whereNotNull('checked_at')->min('checked_at'),
            'refresh' => $checking || $report->level(Item::BUSY) !== [] ? 10 : 60,
            'embed' => $request->boolean('embed'),
            'keep' => $request->boolean('embed') ? ['embed' => 1] : [],
        ]);
    }

    /**
     * The numbers for the entry in Vito's navigation.
     */
    public function summary(Request $request): JsonResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $report = Report::for($this->viewer($request));

        return response()->json(['urgent' => $report->count(Item::URGENT), 'todo' => $report->count(Item::TODO)]);
    }

    /**
     * Ask the servers again what they need, and what the newest versions are.
     */
    public function check(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $viewer = $this->viewer($request);
        $queued = ServerCheck::query()->whereIn('server_id', $viewer->serverIds())->get()->filter(fn (ServerCheck $check): bool => $check->isQueued())->pluck('server_id');

        $viewer->servers->where('status', ServerStatus::READY)->whereNotIn('id', $queued)->each(fn (Server $server) => InspectServerJob::start($server));

        if ($viewer->user->isAdmin()) {
            CheckVersionsJob::dispatch();
        }

        return $this->back($request, 'The servers are being asked. This page refreshes by itself.');
    }

    /**
     * Update or restart a server, the way Vito's own buttons do.
     */
    public function act(Request $request, int $server, string $action): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $viewer = $this->viewer($request);
        $server = $viewer->server($server);

        // A server the person cannot see does not exist for them.
        abort_if($server === null, 404);
        abort_unless($viewer->canManage($server), 403);

        $check = ServerCheck::query()->firstOrNew(['server_id' => $server->id]);

        if ($server->status !== ServerStatus::READY || $check->isBusy()) {
            return $this->back($request, "{$server->name} is busy or not reachable. Nothing was started.");
        }

        // Written down first: a restart can take the answer of the server along.
        $check->fill(['action' => $action, 'action_at' => now(), 'recheck_after' => now()->addMinutes(3)])->save();

        try {
            match ($action) {
                ServerCheck::RESTART => app(RebootServer::class)->reboot($server),
                ServerCheck::KERNEL => app(UpdateWithNewPackages::class)->run($server),
                default => app(Update::class)->update($server),
            };
        } catch (Throwable $e) {
            // Nothing was started: the server is not on its way.
            $check->fill(['action' => null, 'action_at' => null, 'recheck_after' => null])->save();
            report($e);

            return $this->back($request, "{$server->name} was not updated: ".($e instanceof ValidationException ? $e->getMessage() : 'Vito could not ask it for its updates.'));
        }

        return $this->back($request, $action === ServerCheck::RESTART ? "{$server->name} is restarting." : "{$server->name} is being updated.");
    }

    public function asset(string $stamp, string $file): BinaryFileResponse
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.basename($file);

        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    private function back(Request $request, string $message): RedirectResponse
    {
        return redirect()->to(Urls::to('', $request->only('embed')))->with('vito-dashboard.status', $message);
    }

    private function viewer(Request $request): Viewer
    {
        /** @var User $user */
        $user = $request->user();

        return new Viewer($user, $user->allServers()->orderBy('name')->get()->filter(fn (Server $server): bool => $user->can('view', $server))->values());
    }
}
