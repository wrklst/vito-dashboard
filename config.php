<?php

return [
    // How often every server is asked over SSH what it needs, in minutes. Nothing is changed on it.
    'check_interval_minutes' => 60,

    // A site whose last good backup is older than this many hours needs attention. Backups are taken once a night.
    'backup_max_age_hours' => 36,

    // How full a disk may be, in percent: from the first number on it is on the list, from the second on it is urgent.
    'disk_warning_percent' => 80,
    'disk_urgent_percent' => 90,

    // How many days before it expires a certificate is on the list, and from when on it is urgent.
    'certificate_warning_days' => 14,
    'certificate_urgent_days' => 3,

    // Whether GitHub is asked twice a day for new versions of Vito and of the installed plugins, and Docker Hub for
    // the image of a new Vito.
    'check_plugin_updates' => true,

    // Whether the page gets an entry in Vito's main navigation and opens inside Vito's layout. From Vito 4.4 on the
    // entry is Vito's own; a small script added to its pages shows the number and the frame (up to 4.3 it adds the
    // entry, too). Set to false for neither; the page stays reachable at /attention and from the Features of every
    // server.
    'vito_navigation' => true,

    // Whether uninstalling the plugin also drops its table.
    'drop_tables_on_uninstall' => false,
];
