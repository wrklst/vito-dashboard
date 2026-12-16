<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The plugin's own table. A plugin has no migrations Vito would run, so it is created where it is missing.
 */
class SchemaManager
{
    public const string SERVERS = 'vito_dashboard_servers';

    /** Checked once per process: this runs on every request of the plugin. */
    private static bool $ready = false;

    public function ensureInstalled(): void
    {
        if (self::$ready) {
            return;
        }

        if (! Schema::hasTable(self::SERVERS)) {
            Schema::create(self::SERVERS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('server_id')->unique();
                $table->boolean('reboot_required')->default(false);
                $table->text('reboot_packages')->nullable();
                // What an update would install.
                $table->longText('packages')->nullable();
                // Services systemd calls failed, processes supervisor gave up on, and how full the disks are.
                $table->text('units')->nullable();
                $table->text('programs')->nullable();
                $table->text('disks')->nullable();
                $table->text('warnings')->nullable();
                $table->text('error')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamp('queued_at')->nullable();
                // An update or a restart that was started from the page, and when to look at the server again.
                $table->string('action')->nullable();
                $table->timestamp('action_at')->nullable();
                $table->timestamp('recheck_after')->nullable();
                $table->timestamps();
            });
        }

        self::$ready = true;
    }

    public static function forget(): void
    {
        self::$ready = false;
    }

    public function uninstall(): void
    {
        if ((bool) config('vito-dashboard.drop_tables_on_uninstall', false)) {
            Schema::dropIfExists(self::SERVERS);
            self::$ready = false;
        }
    }
}
