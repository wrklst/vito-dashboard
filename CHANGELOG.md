# Changelog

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
