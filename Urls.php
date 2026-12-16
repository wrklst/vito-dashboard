<?php

namespace App\Vito\Plugins\Wrklst\VitoDashboard;

/**
 * The addresses of the plugin's pages.
 *
 * They are built from paths, never from route names: Vito caches its routes in production, and routes a plugin
 * adds afterwards cannot be found by name there.
 */
class Urls
{
    public const string PREFIX = 'attention';

    /** The same list for programs, with an API key of Vito. */
    public const string API = 'api/projects/{project}/attention';

    /**
     * @param  array<string, mixed>  $query
     */
    public static function to(string $path = '', array $query = []): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return url('/'.self::PREFIX.($path === '' ? '' : '/'.ltrim($path, '/'))).($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * The page inside Vito's layout, where the navigation script is switched on; its own page otherwise.
     */
    public static function inVito(): string
    {
        return config('vito-dashboard.vito_navigation', true) ? url('/servers?attention=all') : self::to();
    }

    /**
     * The address of a static file of the plugin. It carries a stamp of the file, so browsers fetch a new version
     * after an update and keep the current one otherwise.
     */
    public static function asset(string $file): string
    {
        $path = __DIR__.'/resources/assets/'.$file;

        return self::to('assets/'.substr(md5((string) @filemtime($path).$file), 0, 10).'/'.$file);
    }

    /**
     * A page of a server in Vito, such as "services".
     */
    public static function server(int $serverId, string $page = ''): string
    {
        return url("/servers/{$serverId}".($page === '' ? '' : "/{$page}"));
    }
}
