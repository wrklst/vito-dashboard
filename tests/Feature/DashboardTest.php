<?php

use App\Enums\BackupFileStatus;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\UserRole;
use App\Enums\WorkerStatus;
use App\Facades\SSH;
use App\Jobs\Server\UpdateJob;
use App\Jobs\Server\UpdateKernelJob;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Deployment;
use App\Models\PluginError;
use App\Models\Project;
use App\Models\Site;
use App\Models\StorageProvider;
use App\Models\User;
use App\Models\Worker;
use App\Plugins\RegisterNavigationItem;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Database\SchemaManager as BackupSchema;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Report;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Stat;
use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Viewer;
use App\Vito\Plugins\Wrklst\VitoDashboard\Console\TickCommand;
use App\Vito\Plugins\Wrklst\VitoDashboard\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDashboard\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoDashboard\Jobs\CheckVersionsJob;
use App\Vito\Plugins\Wrklst\VitoDashboard\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
use App\Vito\Plugins\Wrklst\VitoDashboard\Plugin;
use App\Vito\Plugins\Wrklst\VitoDashboard\ServerFeatures\OpenDashboard;
use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Installation;
use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Versions;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager as DockerSchema;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Database\SchemaManager as MonitorSchema;
use App\Vito\Plugins\Wrklst\VitoSiteMonitor\Models\Monitor;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager as WordpressSchema;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-12-16 10:00:00');

    foreach ([SchemaManager::class, BackupSchema::class, DockerSchema::class, MonitorSchema::class, WordpressSchema::class] as $schema) {
        $schema::forget();
    }

    Cache::flush();
    Http::preventStrayRequests();
    // As if it were known that nothing is newer.
    Cache::forever(Versions::CACHE, ['vito' => ['latest' => config('app.version'), 'url' => null, 'image' => null, 'checked_at' => now()->toIso8601String()]]);
    $this->user->update(['is_admin' => true]);
    $this->actingAs($this->user);
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    $this->server->update(['name' => 'web-one', 'status' => ServerStatus::READY, 'auto_update' => true]);
    $this->site->update(['domain' => 'shop.example']);
    vdCheck($this->server);

    // What is on the list, as "level: title".
    $this->list = fn (string $area, ?User $user = null): array => array_map(
        fn (Item $item): string => "{$item->level}: {$item->title}",
        Report::for(new Viewer($user ?? $this->user, $this->user->allServers()->orderBy('name')->get()))->sections[$area],
    );
});

test('a vito where nothing is wrong has an empty list, and says what nobody watches', function (): void {
    $this->get(Urls::to())->assertOk()
        ->assertSee('Nothing needs your attention.')
        ->assertSee('Watched: Servers, Deployments, Vito.')
        ->assertSee('Not watched: Docker. The plugin Docker Overview is not installed or switched off.')
        ->assertSee('Not watched: Backups.')->assertSee('Not watched: Sites.')->assertSee('Not watched: WordPress.');

    ServerCheck::query()->delete();
    $this->get(Urls::to())->assertOk()->assertDontSee('Nothing needs your attention.')->assertSee('Not asked yet: web-one.');
});

test('updates, a restart, failed services and full disks of a server are listed', function (): void {
    SSH::fake(vdOutput());
    $worker = Worker::factory()->create(['id' => 12, 'server_id' => $this->server->id, 'site_id' => $this->site->id, 'name' => 'queue', 'status' => WorkerStatus::RUNNING]);
    InspectServerJob::start($this->server);

    expect(($this->list)('Servers'))->toBe([
        'urgent: Process queue does not run',
        'urgent: Service php8.5-fpm failed',
        'todo: Disk 85 % full',
        'urgent: Disk 99 % full',
        'todo: 1 security update and 1 more',
        // It restarts the server, so "Restart needed" is not said on top.
        'todo: 2 security updates, with a restart',
    ]);

    $page = $this->get(Urls::to())->assertOk()
        ->assertSeeInOrder(['6 things to do', 'Now', 'Process queue does not run', 'web-one', 'shop.example · php artisan queue:work · Exited too quickly', 'Servers', 'libssl3t64, tzdata']);

    $page->assertSee(Urls::to("servers/{$this->server->id}/update"))->assertSee(Urls::to("servers/{$this->server->id}/kernel"))->assertDontSee(Urls::to("servers/{$this->server->id}/restart"));

    // Known to Vito and to supervisor: one line.
    $worker->update(['status' => WorkerStatus::FAILED]);
    expect(array_filter(($this->list)('Servers'), fn (string $line): bool => str_contains($line, 'Process')))->toHaveCount(1);
});

test('what vito knows of its servers is listed', function (): void {
    $this->server->update(['auto_update' => false]);
    $this->server->services()->where('name', 'redis')->update(['status' => ServiceStatus::STOPPED]);
    $this->server->services()->where('name', 'nginx')->update(['status' => ServiceStatus::FAILED]);
    expect(($this->list)('Servers'))->toBe(['urgent: nginx failed', 'todo: redis is stopped', 'todo: Automatic updates are off']);

    $this->server->update(['status' => ServerStatus::DISCONNECTED]);
    expect(($this->list)('Servers'))->toBe(['urgent: Not reachable']);

    $this->server->update(['status' => ServerStatus::UPDATING]);
    expect(($this->list)('Servers'))->toBe(['busy: Being updated']);
});

test('a server that cannot be asked keeps what was known, and an old answer is called old', function (): void {
    vdCheck($this->server, ['reboot_required' => true]);
    SSH::fake()->execWillFail();
    InspectServerJob::start($this->server);

    expect(($this->list)('Servers'))->toBe(['todo: Could not be asked what it needs', 'todo: Restart needed'])
        ->and(ServerCheck::query()->first()->isDue($this->server))->toBeFalse();
    $this->travel(11)->minutes();
    expect(ServerCheck::query()->first()->isDue($this->server))->toBeTrue();

    vdCheck($this->server, ['checked_at' => now()->subHours(4)]);
    expect(($this->list)('Servers'))->toBe(['todo: Not asked since 4 hours ago']);
});

test('a server is updated and restarted from the page', function (): void {
    Queue::fake();
    SSH::fake();
    $url = fn (string $action): string => Urls::to("servers/{$this->server->id}/{$action}", ['embed' => 1]);

    $this->post($url('update'))->assertRedirect(Urls::to('', ['embed' => 1]))->assertSessionHas('vito-dashboard.status', 'web-one is being updated.');
    Queue::assertPushed(UpdateJob::class);
    expect($this->server->refresh()->status)->toBe(ServerStatus::UPDATING)->and(($this->list)('Servers'))->toBe(['busy: Being updated']);

    // Not twice, and nothing while it is under way.
    $this->post($url('restart'))->assertSessionHas('vito-dashboard.status', 'web-one is busy or not reachable. Nothing was started.');

    // The update went through, the server was not asked again yet: still on its way, then known anew.
    $this->server->refresh()->update(['status' => ServerStatus::READY]);
    expect(($this->list)('Servers'))->toBe(['busy: Being updated']);
    $this->travel(4)->minutes();
    expect(ServerCheck::query()->first()->isDue($this->server->refresh()))->toBeTrue();
    vdCheck($this->server);
    expect(($this->list)('Servers'))->toBe([]);

    if (class_exists(UpdateKernelJob::class)) {
        // Vito up to 4.3: an update of its own.
        $this->post($url('kernel'))->assertRedirect();
        Queue::assertPushed(UpdateKernelJob::class);
    } else {
        // Vito from 4.4 on: the server is asked anew, and what it holds back and its new kernel are approved for the update.
        SSH::fake(implode("\n", [
            'Available updates: 3',
            'Kernel updates: 1',
            'VITO_PKG|linux-image-generic|6.8.0-50|6.8.0-51|noble-security|kernel',
            'VITO_PKG|libheld|1.0|1.1|noble-updates|held_back',
            'VITO_PKG|libignored|2.0|2.1|noble-updates|held_back',
        ]));
        $this->server->refresh()->jsonUpdate('feature_data', 'package_updates', ['ignored' => ['libignored' => '2.1']]);
        Queue::fake();

        $this->post($url('kernel'))->assertRedirect()->assertSessionHas('vito-dashboard.status', 'web-one is being updated.');
        Queue::assertPushed(UpdateJob::class);
        $stored = $this->server->refresh()->feature_data['package_updates'];
        expect($stored['kernel_approved'])->toBeTrue()->and($stored['approved'])->toBe(['libheld'])
            ->and($this->server->status)->toBe(ServerStatus::UPDATING);
        SSH::fake();
    }
    $this->server->refresh()->update(['status' => ServerStatus::READY]);
    $this->travel(1)->minutes();
    vdCheck($this->server);

    $this->post($url('restart'))->assertRedirect();
    SSH::assertExecutedContains('sudo reboot');
    expect($this->server->refresh()->status)->toBe(ServerStatus::DISCONNECTED)->and(($this->list)('Servers'))->toBe(['busy: Restarting']);

    // One that does not come back is no longer called restarting.
    $this->travel(31)->minutes();
    expect(($this->list)('Servers'))->toBe(['urgent: Not reachable']);

    $this->post(Urls::to("servers/{$this->server->id}/delete"))->assertNotFound();
});

test('the round asks the servers that are due, once', function (): void {
    app(Kernel::class)->registerCommand(app(TickCommand::class));
    Queue::fake();

    $this->artisan('vito-dashboard:tick')->assertSuccessful();
    $this->artisan('vito-dashboard:tick')->assertSuccessful();
    Queue::assertNotPushed(InspectServerJob::class);
    // New versions are looked for twice a day, not every time.
    Queue::assertPushed(CheckVersionsJob::class, 1);

    $this->travel(60)->minutes();
    $this->artisan('vito-dashboard:tick');
    $this->artisan('vito-dashboard:tick');
    Queue::assertPushed(InspectServerJob::class, 1);

    // Vito installed updates by itself: what is known is out of date.
    vdCheck($this->server, ['queued_at' => null]);
    $this->server->update(['last_update_check' => now()->addMinute()]);
    $this->artisan('vito-dashboard:tick');
    Queue::assertPushed(InspectServerJob::class, 2);

    ServerCheck::query()->create(['server_id' => 9999]);
    $this->artisan('vito-dashboard:tick');
    expect(ServerCheck::query()->where('server_id', 9999)->exists())->toBeFalse();
});

test('sites that are down and certificates come from the site monitor', function (): void {
    vdPlugin('VitoSiteMonitor');
    app(MonitorSchema::class)->ensureInstalled();
    $monitor = Monitor::query()->create(['site_id' => $this->site->id, 'server_id' => $this->server->id, 'domain' => 'shop.example', 'status' => Monitor::DOWN, 'consecutive_failures' => 3,
        'failing_since' => now()->subHour(), 'last_checked_at' => now(), 'last_error' => 'HTTP 500', 'certificate_expires_at' => now()->addDays(9)->addHour()]);

    expect(($this->list)('Sites'))->toBe(['urgent: shop.example is down']);
    $this->get(Urls::to())->assertSee('HTTP 500.')->assertSee('1 hour ago');

    $monitor->update(['status' => Monitor::UP, 'consecutive_failures' => 0]);
    expect(($this->list)('Sites'))->toBe(['todo: Certificate of shop.example expires in 9 days']);

    $monitor->update(['certificate_expires_at' => now()->addDays(2)->addHour()]);
    expect(($this->list)('Sites'))->toBe(['urgent: Certificate of shop.example expires in 2 days']);

    $monitor->update(['certificate_expires_at' => null, 'last_checked_at' => now()->subHours(2)]);
    expect(($this->list)('Sites'))->toBe(['todo: 1 site is not being checked']);

    $monitor->update(['paused' => true]);
    expect(($this->list)('Sites'))->toBe([]);
});

test('backups that failed, are missing or were never set up are listed', function (): void {
    vdPlugin('VitoBackupPolicies');
    expect(($this->list)('Backups'))->toBe(['todo: 1 site is not backed up']);

    $plan = SitePlan::query()->create(['site_id' => $this->site->id, 'server_id' => $this->server->id, 'storage_id' => 1, 'enabled' => true]);
    expect(($this->list)('Backups'))->toBe([]);

    $run = function (string $status, int $hoursAgo): void {
        $run = SiteRun::query()->create(['site_id' => $this->site->id, 'server_id' => $this->server->id, 'storage_id' => 1, 'domain' => 'shop.example', 'status' => $status, 'message' => $status === 'failed' ? 'No space left on device' : null, 'finished_at' => now()->subHours($hoursAgo)]);
        $run->forceFill(['created_at' => now()->subHours($hoursAgo)])->saveQuietly();
    };

    $run(SiteRun::CREATED, 30);
    $run(SiteRun::FAILED, 6);
    expect(($this->list)('Backups'))->toBe(['todo: Backup of shop.example failed']);

    // The second night without one.
    $this->travel(10)->hours();
    expect(($this->list)('Backups'))->toBe(['urgent: Backup of shop.example failed']);
    $this->get(Urls::to())->assertSee('The last good one is from 1 day ago. No space left on device');

    $run(SiteRun::CREATED, 0);
    expect(($this->list)('Backups'))->toBe([]);

    $this->travel(40)->hours();
    expect(($this->list)('Backups'))->toBe(['urgent: No new backup of shop.example']);

    $plan->update(['enabled' => false]);
    expect(($this->list)('Backups'))->toBe([]);

    $storage = StorageProvider::factory()->create(['user_id' => $this->user->id]);
    $backup = Backup::factory()->create(['server_id' => $this->server->id, 'storage_id' => $storage->id, 'type' => 'file', 'path' => '/srv/data']);
    BackupFile::factory()->create(['backup_id' => $backup->id, 'status' => BackupFileStatus::FAILED]);
    expect(($this->list)('Backups'))->toBe(['urgent: Backup of /srv/data failed']);
    BackupFile::factory()->create(['backup_id' => $backup->id]);
    expect(($this->list)('Backups'))->toBe([]);
});

test('containers that are down and projects with an update come from the docker overview', function (): void {
    vdPlugin('VitoDockerOverview');
    app(DockerSchema::class)->ensureInstalled();
    $record = DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::CHECKED, 'docker_version' => '29.1', 'compose_version' => '5.0', 'checked_at' => now(),
        'containers' => [
            vdContainer('web'),
            vdContainer('worker', ['health' => 'unhealthy']),
            vdContainer('mail', ['state' => 'restarting']),
            vdContainer('search', ['state' => 'exited', 'exit_code' => 1]),
            vdContainer('cron', ['state' => 'exited', 'exit_code' => 143]),
            vdContainer('migrate', ['state' => 'exited', 'restart_policy' => 'no', 'started_at' => '2026-12-01T06:00:00Z', 'finished_at' => '2026-12-01T06:00:20Z']),
        ],
        'updates' => ['example/web:1.0.0' => ['state' => DockerServer::CURRENT, 'newer' => ['1.2.0'], 'newest' => '1.2.0']]]);

    expect(($this->list)('Docker'))->toBe([
        'todo: helpdesk · cron is stopped',
        'urgent: helpdesk · mail keeps restarting',
        'urgent: helpdesk · search crashed (exit code 1)',
        'urgent: helpdesk · worker is unhealthy',
        'todo: helpdesk has an update',
    ]);
    $this->get(Urls::to())->assertSee('web 1.0.0 → 1.2.0');

    // Stopped on the Docker page: meant to be. Left out of "Update all": taken care of by hand.
    DockerAction::query()->create(['server_id' => $this->server->id, 'scope' => DockerAction::CONTAINER, 'target' => 'helpdesk-cron-1', 'action' => 'stop', 'status' => DockerAction::DONE]);
    $record->update(['manual_projects' => ['helpdesk']]);
    expect(($this->list)('Docker'))->toHaveCount(3)->each->toStartWith('urgent');

    $record->update(['checked_at' => now()->subDay(), 'containers' => []]);
    expect(($this->list)('Docker'))->toBe(['todo: Containers not checked since 1 day ago']);
    $record->update(['status' => DockerServer::FAILED, 'error' => 'no']);
    expect(($this->list)('Docker'))->toBe(['todo: Docker could not be asked']);

    // Of a server that is away its containers are not told of one by one.
    $this->server->update(['status' => ServerStatus::DISCONNECTED]);
    expect(($this->list)('Docker'))->toBe([]);
});

test('updates of wordpress sites come from the wordpress overview', function (): void {
    vdPlugin('VitoWordpressOverview');
    app(WordpressSchema::class)->ensureInstalled();
    $site = WordpressSite::query()->create(['site_id' => $this->site->id, 'server_id' => $this->server->id, 'status' => WordpressSite::CHECKED, 'wp_version' => '6.9', 'core_update_version' => '6.9.1', 'checked_at' => now(),
        'plugin_updates' => 1, 'plugins' => [['name' => 'woocommerce', 'title' => 'WooCommerce', 'update' => 'available', 'update_version' => '10.4']]]);

    expect(($this->list)('WordPress'))->toBe(['todo: shop.example: 2 updates']);
    $this->get(Urls::to())->assertSee('WordPress 6.9.1, WooCommerce 10.4');

    $site->update(['update_status' => WordpressSite::UPDATING, 'update_started_at' => now()]);
    expect(($this->list)('WordPress'))->toBe(['busy: shop.example is being updated']);

    $site->update(['update_status' => WordpressSite::UPDATE_FAILED]);
    expect(($this->list)('WordPress'))->toBe(['urgent: shop.example: the update failed, 2 updates waiting']);

    $site->update(['update_status' => null, 'core_update_version' => null, 'plugin_updates' => 0, 'plugins' => []]);
    expect(($this->list)('WordPress'))->toBe([]);

    $site->update(['checked_at' => now()->subDay()]);
    expect(($this->list)('WordPress'))->toBe(['todo: 1 WordPress site not checked lately']);

    $site->update(['checked_at' => now(), 'images' => ['checked' => 40, 'count' => 3, 'images' => []]]);
    expect(($this->list)('WordPress'))->toBe(['todo: shop.example: 3 article images incomplete']);

    // Images whose file is gone are told apart: no repair helps them.
    $site->update(['images' => ['checked' => 40, 'count' => 0, 'images' => [], 'lost' => 1, 'lost_images' => [['id' => 5, 'post' => 6]]]]);
    expect(($this->list)('WordPress'))->toBe(['todo: shop.example: 1 article image without file']);
});

test('the last deployment of a site counts, and plugins are for administrators', function (): void {
    Deployment::factory()->create(['site_id' => $this->site->id, 'status' => DeploymentStatus::FAILED]);
    expect(($this->list)('Deployments'))->toBe(['todo: Deployment of shop.example failed']);
    Deployment::factory()->create(['site_id' => $this->site->id]);
    expect(($this->list)('Deployments'))->toBe([]);

    vdPlugin('VitoDashboard', ['name' => 'Dashboard', 'updates_available' => true]);
    $broken = vdPlugin('Other', ['name' => 'Other', 'is_enabled' => false]);
    PluginError::query()->create(['plugin_id' => $broken->id, 'error_type' => 'Error', 'error_message' => 'It fell over', 'is_fatal' => false, 'occurred_at' => now()]);
    expect(($this->list)('Vito'))->toBe(['urgent: Other was switched off by an error', 'todo: Dashboard has a new version']);

    $this->user->update(['is_admin' => false]);
    $this->get(Urls::to())->assertOk()->assertDontSee('It fell over')->assertDontSee('Versions');
});

test('a source that fails says so and leaves the others alone', function (): void {
    vdPlugin('VitoDockerOverview');
    app(DockerSchema::class)->ensureInstalled();
    Schema::drop(DockerSchema::ACTIONS);
    vdCheck($this->server, ['reboot_required' => true]);

    $this->get(Urls::to())->assertOk()->assertSee('Docker: cannot be read')->assertSee('Restart needed');
});

test('a person sees the servers of their projects, and only who may change them can act', function (): void {
    vdCheck($this->server, ['reboot_required' => true]);
    $url = Urls::to("servers/{$this->server->id}/restart");

    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);
    $this->get(Urls::to())->assertOk()->assertSee('Restart needed')->assertDontSee($url);
    $this->post($url)->assertForbidden();

    $stranger = User::factory()->create();
    $project = Project::factory()->create();
    $project->users()->create(['user_id' => $stranger->id, 'role' => UserRole::OWNER]);
    $stranger->update(['current_project_id' => $project->id]);
    $this->actingAs($stranger);
    $this->get(Urls::to())->assertOk()->assertDontSee('web-one');
    $this->post($url)->assertNotFound();
    $this->getJson(Urls::to('summary'))->assertExactJson(['urgent' => 0, 'todo' => 0]);

    auth()->logout();
    $this->get(Urls::to())->assertRedirect();
    $this->post($url)->assertRedirect();
    expect(ServerCheck::query()->first()->action)->toBeNull();
});

test('the servers are asked from the page, and the page refreshes sooner meanwhile', function (): void {
    Queue::fake();
    expect((string) $this->get(Urls::to())->getContent())->toContain('http-equiv="refresh" content="60"');

    $this->post(Urls::to('check'))->assertRedirect(Urls::to());
    $this->post(Urls::to('check'))->assertRedirect(Urls::to());
    Queue::assertPushed(InspectServerJob::class, 1);
    expect((string) $this->get(Urls::to())->getContent())->toContain('http-equiv="refresh" content="10"')->toContain('asking the servers');
});

test('the list of a project is there for programs', function (): void {
    vdCheck($this->server, ['reboot_required' => true]);
    $path = "/api/projects/{$this->server->project_id}/attention";

    Sanctum::actingAs($this->user, ['read']);
    $this->getJson($path)->assertOk()->assertJson(['urgent' => 0, 'todo' => 1, 'items' => [['area' => 'Servers', 'title' => 'Restart needed', 'server' => 'web-one']], 'not_watched' => ['Docker' => 'Docker Overview']]);

    $stranger = User::factory()->create();
    Sanctum::actingAs($stranger, ['read']);
    expect($this->getJson($path)->status())->toBeIn([403, 404]);
});

test('names from servers and sites are text on the page', function (): void {
    $this->server->update(['name' => '<script>alert(1)</script>']);
    vdCheck($this->server, ['reboot_required' => true, 'units' => [['name' => 'x', 'description' => '<img src=x>']]]);

    $this->get(Urls::to())->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('<img src=x>', false);
});

test('the navigation script goes on the pages of vito, not on the page itself, and can be switched off', function (): void {
    $page = (string) $this->get('/servers')->assertOk()->getContent();
    expect($page)->toContain(InjectNavigation::MARKER);
    preg_match('/<script src="([^"]+attention[^"]+navigation\.js)"/', $page, $match);
    $this->get($match[1])->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');

    expect((string) $this->get(Urls::to())->getContent())->not->toContain(InjectNavigation::MARKER)->and(Urls::inVito())->toEndWith('/servers?attention=all');

    config(['vito-dashboard.vito_navigation' => false]);
    expect((string) $this->get('/servers')->getContent())->not->toContain(InjectNavigation::MARKER)->and(Urls::inVito())->toBe(Urls::to());

    (new Plugin)->boot();
    expect((new OpenDashboard($this->server))->form()?->toArray())->toBeArray();
});

test('from vito 4.4 on the entry is in vito\'s own navigation, and the script only adds to it', function (): void {
    $page = $this->get('/servers')->assertOk();

    if (! Plugin::hasNativeNavigation()) {
        $page->assertDontSee('data-native', false);

        return;
    }

    $page->assertSee('data-native', false);
    expect(RegisterNavigationItem::get()[Plugin::FEATURE])->toMatchArray(['label' => 'Dashboard', 'url' => '/'.Urls::PREFIX, 'icon' => 'layout-dashboard', 'order' => 0, 'location' => 'main']);

    // Started again, it neither fails nor adds a second entry.
    (new Plugin)->boot();
    expect(array_keys(RegisterNavigationItem::get()))->toBe([Plugin::FEATURE]);

    // Switched off, there is no entry.
    config([RegisterNavigationItem::CONFIG_KEY => [], 'vito-dashboard.vito_navigation' => false]);
    (new Plugin)->boot();
    expect(RegisterNavigationItem::get())->toBe([]);
});

test('forty sites with updates are read in a fixed number of queries', function (): void {
    foreach (['VitoSiteMonitor', 'VitoBackupPolicies', 'VitoDockerOverview', 'VitoWordpressOverview'] as $plugin) {
        vdPlugin($plugin);
    }

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(Urls::to())->assertOk();

        return count(DB::getQueryLog());
    };

    $count();
    $few = $count();

    foreach (range(1, 40) as $number) {
        $site = Site::factory()->create(['server_id' => $this->server->id, 'domain' => "site-{$number}.example"]);
        WordpressSite::query()->create(['site_id' => $site->id, 'server_id' => $this->server->id, 'status' => WordpressSite::CHECKED, 'wp_version' => '6.9', 'core_update_version' => '6.9.1', 'checked_at' => now()]);
        Monitor::query()->create(['site_id' => $site->id, 'server_id' => $this->server->id, 'domain' => $site->domain, 'status' => Monitor::DOWN, 'last_checked_at' => now()]);
    }

    expect($count())->toBeLessThanOrEqual($few + 3);
});

test('how things stand is counted, and what is not known is not good', function (): void {
    foreach (['VitoSiteMonitor', 'VitoBackupPolicies', 'VitoDockerOverview', 'VitoWordpressOverview'] as $plugin) {
        vdPlugin($plugin);
    }

    foreach ([MonitorSchema::class, BackupSchema::class, DockerSchema::class, WordpressSchema::class] as $schema) {
        app($schema)->ensureInstalled();
    }

    $stats = fn (): array => array_map(
        fn (array $stats): array => array_map(fn (Stat $stat): string => ($stat->ok() ? 'ok: ' : 'not: ').$stat->text().($stat->note === '' ? '' : " ({$stat->note})"), $stats),
        Report::for(new Viewer($this->user, $this->user->allServers()->orderBy('name')->get()))->stats,
    );

    $second = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'blog.example']);

    foreach ([$this->site, $second] as $site) {
        $ids = ['site_id' => $site->id, 'server_id' => $this->server->id];
        Monitor::query()->create([...$ids, 'domain' => $site->domain, 'status' => Monitor::UP, 'last_checked_at' => now(), 'certificate_expires_at' => now()->addDays(60)]);
        SitePlan::query()->create([...$ids, 'storage_id' => 1, 'enabled' => true]);
        SiteRun::query()->create([...$ids, 'storage_id' => 1, 'domain' => $site->domain, 'status' => SiteRun::CREATED]);
        WordpressSite::query()->create([...$ids, 'status' => WordpressSite::CHECKED, 'wp_version' => '6.9', 'checked_at' => now()]);
    }

    $docker = DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::CHECKED, 'docker_version' => '29.1', 'compose_version' => '5.0', 'checked_at' => now(),
        'containers' => [vdContainer('web'), vdContainer('migrate', ['state' => 'exited', 'restart_policy' => 'no'])],
        'updates' => ['example/web:1.0.0' => ['state' => DockerServer::CURRENT], 'example/migrate:1.0.0' => ['state' => DockerServer::CURRENT]]]);

    expect($stats())->toBe([
        'Sites' => ['ok: All 2 online', 'ok: All 2 certificates fine'],
        'Servers' => ['ok: 1 reachable', 'ok: 1 up to date'],
        'Backups' => ['ok: All 2 sites backed up'],
        'Docker' => ['ok: 1 container fine', 'ok: 1 project up to date'],
        'WordPress' => ['ok: All 2 sites up to date'],
        // These plugins did not come from GitHub.
        'Vito' => ['ok: '.config('app.version').' up to date'],
    ]);
    $this->get(Urls::to())->assertOk()->assertSeeInOrder(['All 2 online', '1 up to date', 'All 2 sites backed up', 'Nothing needs your attention.']);

    // Something is wrong everywhere.
    Monitor::query()->where('site_id', $second->id)->update(['status' => Monitor::DOWN, 'certificate_expires_at' => now()->addDays(5)]);
    SitePlan::query()->where('site_id', $second->id)->update(['enabled' => false]);
    WordpressSite::query()->where('site_id', $second->id)->update(['core_update_version' => '6.9.1']);
    vdCheck($this->server, ['reboot_required' => true]);
    $docker->update(['updates' => ['example/web:1.0.0' => ['state' => DockerServer::UNKNOWN]], 'containers' => [vdContainer('web', ['health' => 'unhealthy'])]]);
    expect($stats())->toMatchArray([
        'Sites' => ['not: 1 of 2 online', 'not: 1 of 2 certificates fine'],
        'Servers' => ['ok: 1 reachable', 'not: 0 of 1 up to date'],
        'Backups' => ['ok: 1 site backed up (1 switched off)'],
        'Docker' => ['not: 0 of 1 container fine', 'not: 0 of 1 project up to date (1 not known)'],
        'WordPress' => ['not: 1 of 2 sites up to date'],
    ]);

    // Nothing is known for sure any more: nobody asked for two days.
    $this->travel(2)->days();
    WordpressSite::query()->update(['core_update_version' => null]);
    vdCheck($this->server, ['checked_at' => now()->subDays(2)]);
    expect($stats())->toMatchArray([
        'Sites' => ['not: 0 of 2 online', 'not: 1 of 2 certificates fine'],
        'Servers' => ['ok: 1 reachable', 'not: 0 of 1 up to date'],
        'WordPress' => ['not: 0 of 2 sites up to date'],
    ]);
});

/**
 * What GitHub and Docker Hub answer.
 */
function vdReleases(array $images, array $plugins = [], int $hub = 404): void
{
    $release = fn (string $tag, bool $early = false): array => ['tag_name' => $tag, 'draft' => false, 'prerelease' => $early, 'html_url' => "https://github.com/some/thing/releases/tag/{$tag}"];

    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        'api.github.com/repos/vitodeploy/vito/releases*' => Http::response([$release('4.5.0-beta-1', true), $release('4.4.1'), $release('4.4.0'), $release('3.9.9')]),
        ...collect($plugins)->mapWithKeys(fn (string $tag, string $repo): array => ["api.github.com/repos/{$repo}/releases/latest" => Http::response($release($tag))])->all(),
        'api.github.com/*' => Http::response(['message' => 'Not Found'], 404),
        'hub.docker.com/v2/repositories/vitodeploy/vito/tags/*' => fn ($request) => Http::response([], in_array(basename($request->url()), $images, true) ? 200 : $hub),
    ]);
}

test('a new version of vito is told of once the image for the machine is there', function (): void {
    $docker = tempnam(sys_get_temp_dir(), 'vd');
    $mounts = tempnam(sys_get_temp_dir(), 'vd');
    file_put_contents($mounts, "1 0 0:1 / / rw - overlay overlay rw\n2 1 0:2 / /var/www/html/storage rw - ext4 /dev/sda1 rw\n3 1 0:3 / /var/www/html/app/Vito/Plugins rw - ext4 /dev/sda1 rw\n");
    $install = fn (string $machine): Installation => app()->instance(Installation::class, new Installation($docker, $mounts, $machine, '/var/www/html/app/Vito/Plugins'));
    config(['app.version' => '4.3.0']);
    $install('aarch64');

    // Only the image for other machines is there.
    vdReleases(['4.4.1']);
    app(Versions::class)->check();
    expect(app(Versions::class)->vito()['state'])->toBe(Versions::PENDING)->and(($this->list)('Vito'))->toBe([]);
    $this->get(Urls::to())->assertOk()->assertSee('4.3.0 up to date')->assertSee('4.4.1 is out, its image is not there yet')->assertSee('Docker, ARM');

    vdReleases(['4.4.1-arm64']);
    app(Versions::class)->check();
    expect(($this->list)('Vito'))->toBe(['todo: Vito 4.4.1 is out']);
    $this->get(Urls::to())->assertSee('Pull vitodeploy/vito:4.4.1-arm64 and recreate the container.')->assertSee('4.3.0, 4.4.1 is out')->assertSee('target="_blank" rel="noopener"', false);

    // Docker Hub does not say: better told of too early than never.
    vdReleases([], hub: 429);
    app(Versions::class)->check();
    expect(app(Versions::class)->vito()['state'])->toBe(Versions::OUTDATED);

    $install('x86_64');
    expect(app(Versions::class)->vito()['tag'])->toBe('vitodeploy/vito:4.4.1');

    // Updated since, without another look.
    config(['app.version' => '4.4.1']);
    expect(app(Versions::class)->vito()['state'])->toBe(Versions::CURRENT);
    $this->travel(4)->days();
    expect(app(Versions::class)->vito()['state'])->toBe(Versions::UNKNOWN);

    // Who runs a pre-release hears of the next one.
    config(['app.version' => '4.4.0-beta-1']);
    app(Versions::class)->check();
    expect(app(Versions::class)->vito()['latest'])->toBe('4.5.0-beta-1');

    // The plugins are in the container itself: the next update takes them along.
    config(['app.version' => '4.5.0']);
    file_put_contents($mounts, "1 0 0:1 / / rw - overlay overlay rw\n2 1 0:2 / /var/www/html/storage rw - ext4 /dev/sda1 rw\n");
    expect(($this->list)('Vito'))->toBe(['todo: The plugins are lost when the Vito container is replaced']);

    unlink($docker);
    expect(($this->list)('Vito'))->toBe([])->and(app(Versions::class)->vito()['tag'])->toBeNull();
    unlink($mounts);
});

test('the versions of the plugins are compared with their newest releases', function (): void {
    $old = vdPlugin('Old', ['version' => 'v0.9.0', 'repo' => 'https://github.com/wrklst/old-thing']);
    vdPlugin('Newest', ['version' => 'v1.10.0', 'repo' => 'https://github.com/wrklst/newest.git', 'updates_available' => true, 'is_enabled' => false]);
    vdPlugin('Private', ['repo' => 'https://github.com/wrklst/private']);
    vdPlugin('Handmade');
    $changed = $old->updated_at;
    $this->travel(1)->hours();

    vdReleases([], ['wrklst/old-thing' => 'v0.10.0', 'wrklst/newest' => 'v1.10.0']);
    config(['app.version' => '4.4.1']);
    $this->post(Urls::to('check'))->assertRedirect();

    expect(collect(app(Versions::class)->plugins())->pluck('state', 'name')->all())->toBe(['Handmade' => 'local', 'Newest' => 'current', 'Old' => 'outdated', 'Private' => 'unknown'])
        ->and(($this->list)('Vito'))->toBe(['todo: Old 0.10.0 is out'])
        // Vito's own page knows as well, and the plugin does not look as if somebody had changed it.
        ->and($old->refresh()->updates_available)->toBeTrue()
        ->and($old->updated_at->equalTo($changed))->toBeTrue();
    $this->get(Urls::to())->assertOk()->assertSeeInOrder(['1 of 3 plugins up to date', 'Versions', 'Vito', '4.4.1', 'up to date', 'Newest', '1.10.0', 'up to date · switched off', 'Old', '0.9.0', '0.10.0 is out', 'Private', 'newest not known']);

    // GitHub is away: the last answer stays.
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 500)]);
    app(Versions::class)->check();
    expect(($this->list)('Vito'))->toBe(['todo: Old 0.10.0 is out']);

    $this->user->update(['is_admin' => false]);
    Queue::fake();
    $this->post(Urls::to('check'));
    Queue::assertNotPushed(CheckVersionsJob::class);
});
