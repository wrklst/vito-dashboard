<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\ServerFeatures;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpenDashboard extends Action
{
    public function name(): string
    {
        return 'Open';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        // Built without looking anything up: Vito asks every action for its form whenever servers are listed.
        return DynamicForm::make([
            DynamicField::make('about')->alert()->options(['type' => 'info'])
                ->description('Everything that needs attention, on all servers: updates, restarts, backups, sites, containers.'),
        ]);
    }

    public function handle(Request $request): void
    {
        throw new HttpResponseException(Inertia::location(Urls::inVito()));
    }
}
