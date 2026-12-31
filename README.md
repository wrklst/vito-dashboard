# Dashboard for VitoDeploy

A plugin for [VitoDeploy](https://github.com/vitodeploy/vito) with one page that answers one question: what do I have
to do? What is fine is only counted; what needs attention is listed.

![The dashboard inside Vito: how things stand per area, then what is urgent and what is to do](docs/screenshot.png)

## What is on it

At the top it says how things stand: "All 10 up to date", "24 of 26 sites up to date", and the same for sites online,
certificates, backups, containers and plugins. A server, site or plugin not checked lately does not count as up to date.

Below that, what is urgent stands in one card, "Now". Everything else follows by area.

| Area | Urgent | To do | Known from |
| --- | --- | --- | --- |
| Sites | A site is down; its certificate expires within 3 days | A certificate expires within 14 days; sites are no longer checked | [Site Monitor](https://github.com/wrklst/vito-site-monitor) |
| Servers | Not reachable; a service failed; a background process does not run; a disk is 90 % full | Updates, with the number of security updates; a restart is needed; a disk is 80 % full; a service is stopped; automatic updates are off | Vito and this plugin |
| Backups | No good backup for 36 hours; one of Vito's own backups failed | The last backup failed, an earlier one is recent; a site has no backup plan | [Backup Policies](https://github.com/wrklst/vito-backup-policies) |
| Docker | A container is unhealthy, keeps restarting or crashed; an update or a restart failed | A container is stopped; a project has an update | [Docker Overview](https://github.com/wrklst/vito-docker-overview) |
| WordPress | An update failed and updates are still waiting | Updates of WordPress, its plugins and themes; article images without all their sizes; the check of a site could not connect or did not finish | [WordPress Overview](https://github.com/wrklst/vito-wordpress-overview) |
| Deployments | | The last deployment of a site failed | Vito |
| Vito (administrators) | Vito switched a plugin off because it failed | A new version of Vito or of a plugin; plugins that would be lost with the container | GitHub, Docker Hub |

An area whose plugin is not installed is named at the bottom as not watched. There is a line on the list when a server
could not be asked, when a source fails, and when findings about servers, sites or containers are old.

Decisions are respected and not listed: a paused site, a backup plan that is switched off, a container that was stopped
on the Docker page within the last 7 days, a project that is left out of "Update all".

"Update", "Update and restart" and "Restart" do what the buttons of the server in Vito do, after a question. Everything
else has a button that opens the page where it is taken care of.

## Where it is

- **At the top of Vito's main navigation**, with the number of things to do: red when something is urgent, grey
  otherwise. It opens inside Vito's layout. From Vito 4.4 on the entry is Vito's own (the plugin registers it); a small
  script added to Vito's pages puts the number and the plugin's icon on it and shows the page in a frame. Up to Vito
  4.3, which has no place for plugins in the navigation, the script adds the entry itself. Set
  `vito-dashboard.vito_navigation` to `false` for neither.
- **At `/attention`**, the same page on its own.
- **In the Features of every server**, as "Dashboard → Open".

## How it knows what a server needs

Every server is asked over SSH once an hour, and again after an update or a restart. One session, nothing is changed:
`apt-get -s` (a simulation) for what would be installed, `/var/run/reboot-required`, `systemctl list-units --failed`,
`supervisorctl status` and `df`.

The number of updates can differ from the one Vito shows. Vito counts every package that has a newer version, also those
Ubuntu holds back for now because it hands updates out in phases. Here only what an update would install is counted.
The package lists themselves are refreshed by Vito, every night at 02:00.

The scheduler of Vito and a worker for its queue `ssh` have to run, as Vito needs them itself. 

## Versions

The card "Versions" shows administrators which version of Vito and of each plugin is installed and whether a newer one is
out. GitHub is asked twice a day and with "Check now". It sees which plugins are asked about, not which versions are
installed. Only stable versions count, unless a pre-release of Vito is installed. An answer counts for three days; after
that the newest version is "not known".

### Vito in Docker

Vito publishes its images for ARM under tags of their own, such as `vitodeploy/vito:4.3.0-arm64`. A new version is on the
list once the image for the machine Vito runs on can be pulled, with its name. Vito is not updated from the page: a
container cannot replace itself. On the host, with the new tag in the compose file:

```sh
docker compose pull && docker compose up -d
```

The plugins only survive this when their directory is in a volume, as in Vito's installation guide. Where it is not, the
list says so. Copy them out once and mount them:

```sh
docker cp <container>:/var/www/html/app/Vito/Plugins ./vito-plugins
# in the compose file, under volumes of the service:
#   - ./vito-plugins:/var/www/html/app/Vito/Plugins
```

A tag that moves (`latest-arm64`, `4.x-arm64`) can be rebuilt without a new version. That cannot be seen from inside the
container and is not reported.

## Settings

Create `config/vito-dashboard.php` in the Vito installation with the keys that differ, and rebuild the configuration
cache if Vito uses one (`php artisan config:cache`). Vito's update script removes this file, and a new container starts
without it: repeat both steps afterwards.

| Key | Default | |
| --- | --- | --- |
| `check_interval_minutes` | 60 | How often every server is asked |
| `backup_max_age_hours` | 36 | From when on a missing backup is urgent |
| `disk_warning_percent`, `disk_urgent_percent` | 80, 90 | Space and number of files |
| `certificate_warning_days`, `certificate_urgent_days` | 14, 3 | |
| `check_plugin_updates` | `true` | Ask GitHub and Docker Hub twice a day for new versions of Vito and the plugins |
| `vito_navigation` | `true` | The entry in Vito's navigation |
| `drop_tables_on_uninstall` | `false` | |

## Who can do what

Everybody sees what concerns the servers of their own projects. Updating and restarting takes write access to the
project of the server, as in Vito. Vito and its plugins are shown to administrators only.

## API

`GET /api/projects/{project}/attention` with an API key of Vito that may read: `urgent` and `todo` (numbers), `items`
(`area`, `level`, `title`, `detail`, `server`, `server_id`, `since`, `url`), `stats` (by area: `what`, `good`,
`total`, `ok`, `note`), `versions` (administrators) and `not_watched`.

## Installation

In Vito: **Admin → Plugins**, install the plugin from this repository's URL, then enable it. It creates one table of its
own (`vito_dashboard_servers`) and by itself changes one thing in Vito's: the mark that a plugin has a new version. The
servers are asked for the first time within five minutes.

## Limitations

- It is a page, not an alarm: nothing is sent. The plugins it reads from send their own messages.
- It knows what the other plugins last found out. "Check now" asks the servers and for new versions, not the other plugins.
- It uses the classes of the other plugins to say the same as their pages. When one of them changes, its area says that
  it cannot be read until this plugin follows.
- Updates are read from apt, so from Debian and Ubuntu only.
- Up to Vito 4.3 the entry in Vito's navigation relies on Vito's markup and silently does nothing when that changes.

## Development

`bin/ci` keeps a checkout of Vito in `.vito/`, installs the plugin and the four it reads from into it (from checkouts
next to this one, or from GitHub) and runs code style, static analysis, the tests and a check with cached routes and
configuration. `VITO_REF=4.x bin/ci` does the same against the moving release branch, `bin/fix` applies the code style.

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-dashboard/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| **Dashboard** (this one) | Everything that needs attention on one page: updates, restarts, new versions of Vito and its plugins; with the plugins below also sites and containers that are down, and failed backups. |
| [Site Monitor](https://github.com/wrklst/vito-site-monitor) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| [Backup Policies](https://github.com/wrklst/vito-backup-policies) | Nightly site backups: files and MySQL or MariaDB databases in one archive, kept as long as you set, with restore. |
| [WordPress Overview](https://github.com/wrklst/vito-wordpress-overview) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| [Docker Overview](https://github.com/wrklst/vito-docker-overview) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| [SSH Access](https://github.com/wrklst/vito-ssh-access) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving Hetzner Cloud servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
