# Changelog

## 0.3.4

- Vito 4.4: the entry "Dashboard" is Vito's own navigation entry, at the top; the plugin no longer builds it from
  Vito's markup. It keeps its icon and the number of things to do and still opens the page inside Vito's layout. Up
  to Vito 4.3 nothing changes.

## 0.3.3

- Vito 4.4: "Update and restart" works again. Vito 4.4 installs held-back packages and new kernels only once they are
  approved; the button asks the server for its updates anew and approves exactly those (held-back packages that were
  ignored in Vito stay ignored), then updates. Up to Vito 4.3 it does what it did before.
- When Vito cannot ask the server or the updates changed meanwhile, nothing is started and the page says so.

## 0.3.2

- WordPress: article images whose file is gone are on the list apart, "N article images without file" (from WordPress
  Overview 0.5.1 on); no repair helps them.

## 0.3.1

- WordPress: article images without all the sizes of the theme are on the list (from WordPress Overview 0.5.0 on).

## 0.3.0

- The version of Vito itself: whether it is the newest, in a tile, on the list when a new one is out, and in a card with
  the versions of all plugins. Only stable versions count, unless a pre-release is installed.
- Where Vito runs in Docker the list names the image for the machine, on ARM the one with the tag `-arm64`. A release
  whose image is not published yet is mentioned and is nothing to do yet.
- A warning when the plugins are not in a volume and would be lost with the container.
- Plugins are listed with the version that is out. "Check now" looks for new versions, too.

## 0.2.0

- How things stand, at the top of the page: how many servers, WordPress sites, Docker projects and plugins are up to
  date, how many sites are online and backed up, and how many certificates and containers are fine. What could not be checked
  does not count as good. The API has the same numbers as `stats`.
- A Docker project with a newer image that cannot be updated from the Docker page is listed, too.

## 0.1.0

The first version.

- One page with everything that needs attention on the servers of one's projects: what is urgent in one card, the
  rest by area. What is fine is not shown.
- Servers are asked over SSH once an hour, read-only: updates that would be installed and which of them are security
  updates, a restart that is due, failed services, processes supervisor gave up on, full disks.
- Findings of Site Monitor, Backup Policies, Docker Overview and WordPress Overview, where they are installed.
- Failed deployments, stopped services, failed backups of Vito, servers without automatic updates, new versions of
  Vito's plugins.
- Servers are updated and restarted from the page, through Vito's own actions.
- An entry at the top of Vito's navigation with the number of things to do; the same list over the API.
