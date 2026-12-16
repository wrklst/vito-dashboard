<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Report;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Stat;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Versions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The list of one project for programs, with an API key of Vito.
 */
class ApiController extends Controller
{
    public function index(Request $request, Project $project): JsonResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $this->authorize('view', $project);

        /** @var User $user */
        $user = $request->user();
        $report = Report::for(new Viewer($user, $project->servers()->orderBy('name')->get()));

        return response()->json([
            'urgent' => $report->count(Item::URGENT),
            'todo' => $report->count(Item::TODO),
            'items' => collect($report->sections)->flatMap(fn (array $items, string $label): array => array_map(fn (Item $item): array => ['area' => $label, ...$item->toArray()], $items))->values(),
            // How many are as they should be, by area.
            'stats' => (object) array_map(fn (array $stats): array => array_map(fn (Stat $stat): array => $stat->toArray(), $stats), $report->stats),
            // For administrators: Vito and its plugins.
            'versions' => $user->isAdmin() ? [app(Versions::class)->vito(), ...app(Versions::class)->plugins()] : [],
            // Areas nobody watches, with the plugin that would.
            'not_watched' => (object) $report->missing,
        ]);
    }
}
