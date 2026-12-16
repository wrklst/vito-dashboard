@php
    use App\Vito\Plugins\Wrklst\VitoDashboard\Attention\Item;
    use App\Vito\Plugins\Wrklst\VitoDashboard\Models\ServerCheck;
    use App\Vito\Plugins\Wrklst\VitoDashboard\Urls;
    use App\Vito\Plugins\Wrklst\VitoDashboard\Versions\Versions;

    $urgent = $report->level(Item::URGENT);
    $rest = $report->level(Item::TODO, Item::BUSY);
    $open = $report->count(Item::URGENT) + $report->count(Item::TODO);

    $buttons = [
        ServerCheck::UPDATE => ['Update', "Install the updates on %s?\n\nServices that are updated restart for a moment."],
        ServerCheck::KERNEL => ['Update and restart', "Install the updates on %s and restart it?\n\nIts sites are away for a minute or two."],
        ServerCheck::RESTART => ['Restart', "Restart %s now?\n\nIts sites are away for a minute or two."],
    ];
    // What is urgent stands in one card, whatever it is about; everything else in a card per area.
    $cards = [...($urgent === [] ? [] : ['Now' => array_merge(...array_values($urgent))]), ...$rest];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="{{ $refresh }}">
    <title>Dashboard · {{ config('app.name', 'VitoDeploy') }}</title>
    <script>
        // Vito keeps the chosen appearance in the browser; what the server knows of it can be out of date.
        (() => {
            let mode = '{{ $appearance ?? 'system' }}';
            try { mode = localStorage.getItem('appearance') || mode; } catch (e) {}
            let dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            @if ($embed)
                // Inside Vito's page, that page decides, also when the appearance is switched while this is open.
                try {
                    const theirs = window.parent.document.documentElement;
                    dark = theirs.classList.contains('dark');
                    new MutationObserver(() => document.documentElement.classList.toggle('dark', theirs.classList.contains('dark')))
                        .observe(theirs, { attributes: true, attributeFilter: ['class'] });
                } catch (e) {}
                // The number in the navigation follows what is shown here.
                window.parent !== window && window.parent.postMessage('attention:changed', location.origin);
            @endif
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <style>
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff; --row: #f4f4f5;
            --ok: #16a34a; --bad: #dc2626; --todo: #d97706; --busy: #0284c7; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b; --row: #27272a;
            --ok: #4ade80; --bad: #f87171; --todo: #fbbf24; --busy: #38bdf8; }
        * { box-sizing: border-box; }
        html { color-scheme: light; }
        html.dark { color-scheme: dark; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; overflow-wrap: anywhere; }
        main { max-width: 1000px; margin: 0 auto; padding: 32px 20px 64px; }
        @if ($embed) body { background: transparent; } main { padding-top: 20px; } @endif
        h1 { font-size: 24px; font-weight: 600; letter-spacing: -0.01em; margin: 0; }
        h2 { font-size: 15px; font-weight: 600; margin: 0; }
        p, form { margin: 0; }
        .muted { color: var(--muted); }
        .head { display: flex; flex-wrap: wrap; gap: 16px; align-items: center; justify-content: space-between; }
        .btn { display: inline-flex; align-items: center; height: 34px; padding: 0 14px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .btn:hover { background: var(--row); }
        .btn-small { height: 28px; padding: 0 10px; font-size: 13px; }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .btn-primary:hover { background: var(--accent); opacity: .85; }
        .btn[disabled] { opacity: .4; pointer-events: none; }
        .btn:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        .card { margin-top: 16px; background: var(--card); border: 1px solid var(--border); border-radius: 10px; }
        .card header { display: flex; gap: 8px; align-items: baseline; padding: 12px 16px; border-bottom: 1px solid var(--border); }
        .card ul { list-style: none; margin: 0; padding: 4px 0; }
        .card li { display: flex; flex-wrap: wrap; gap: 6px 12px; align-items: center; padding: 8px 12px 8px 16px; }
        .card li + li { border-top: 1px solid var(--border); }
        .dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: var(--todo); }
        .dot.off { background: var(--muted); }
        .dot.ok { background: var(--ok); }
        .dot.urgent { background: var(--bad); }
        .dot.busy { background: var(--busy); }
        .what { flex: 1 1 260px; min-width: 0; }
        .what b { font-weight: 500; }
        .what p { font-size: 13px; }
        .tools { flex: none; display: flex; gap: 6px; margin-left: auto; }
        .stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 16px 0 0; }
        .stat { padding: 12px 16px; background: var(--card); border: 1px solid var(--border); border-radius: 10px; }
        .stat dt { font-weight: 600; margin-bottom: 4px; }
        .stat dd { display: flex; gap: 8px; align-items: baseline; margin: 0; font-size: 13px; }
        .stat .dot { position: relative; top: -1px; }
        @media (max-width: 700px) { .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } .stat { padding: 10px 12px; } }
        .card .versions li { padding: 6px 16px; border: 0; font-size: 13px; }
        .versions b { flex: 0 1 180px; font-weight: 500; }
        .versions b + span { flex: 0 0 60px; font-variant-numeric: tabular-nums; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--card); }
        .fine { padding: 40px 20px; text-align: center; }
        .fine svg { color: var(--ok); }
        .foot { margin-top: 20px; font-size: 13px; }
    </style>
</head>
<body>
<main>
    <div class="head">
        <div>
            <h1>Dashboard</h1>
            <p class="muted">
                {{ $open === 0 ? 'Nothing to do' : $open.' '.Str::plural('thing', $open).' to do' }}{{ $checking ? ' · asking the servers…' : ($oldest ? ' · servers asked '.$oldest->diffForHumans() : '') }}
            </p>
        </div>
        <form method="POST" action="{{ Urls::to('check', $keep) }}">
            @csrf
            <button class="btn" type="submit" @disabled($checking)>Check now</button>
        </form>
    </div>

    @if (session('vito-dashboard.status'))
        <p class="notice" role="status">{{ session('vito-dashboard.status') }}</p>
    @endif

    @if ($report->stats !== [])
        <dl class="stats">
            @foreach ($report->stats as $label => $stats)
                <div class="stat" data-stat="{{ $label }}">
                    <dt>{{ $label }}</dt>
                    @foreach ($stats as $stat)
                        <dd>
                            <span class="dot {{ $stat->ok() ? 'ok' : '' }}"></span>
                            <span>{{ $stat->text() }}@if ($stat->note !== '') <span class="muted">· {{ $stat->note }}</span>@endif</span>
                        </dd>
                    @endforeach
                </div>
            @endforeach
        </dl>
    @endif

    @foreach ($cards as $label => $items)
        <section class="card" data-card="{{ $label }}">
            <header><h2>{{ $label }}</h2><span class="muted">{{ count($items) }}</span></header>
            <ul>
                @foreach ($items as $item)
                    <li data-level="{{ $item->level }}">
                        <span class="dot {{ $item->level }}"></span>
                        <div class="what">
                            <b>{{ $item->title }}</b>
                            @if ($item->server) <span class="muted">{{ $item->server->name }}</span> @endif
                            @if ($item->detail !== '' || $item->since)
                                <p class="muted">{{ trim($item->detail.($item->since ? ($item->detail === '' ? '' : ' · ').$item->since->diffForHumans() : '')) }}</p>
                            @endif
                        </div>
                        <div class="tools">
                            @if ($item->action && $item->server && $viewer->canManage($item->server))
                                <form method="POST" action="{{ Urls::to("servers/{$item->server->id}/{$item->action}", $keep) }}" data-confirm="{{ sprintf($buttons[$item->action][1], $item->server->name) }}">
                                    @csrf
                                    <button class="btn btn-small btn-primary" type="submit" aria-label="{{ $buttons[$item->action][0] }}: {{ $item->server->name }}">{{ $buttons[$item->action][0] }}</button>
                                </form>
                            @elseif ($item->url)
                                {{-- Inside Vito's layout the page runs in a frame; the link has to leave it. --}}
                                <a class="btn btn-small" href="{{ $item->url }}" @if (str_starts_with($item->url, url('/'))) target="_top" @else target="_blank" rel="noopener" @endif aria-label="Open: {{ $item->title }}">Open</a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach

    @if ($cards === [] && $unasked === [])
        <section class="card fine">
            <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
            <p>Nothing needs your attention.</p>
        </section>
    @endif

    @if ($versions !== [])
        <section class="card" data-card="Versions">
            <header><h2>Versions</h2><span class="muted">{{ $installation }}</span></header>
            <ul class="versions">
                @foreach ($versions as $version)
                    <li data-state="{{ $version['state'] }}">
                        <span class="dot {{ ['current' => 'ok', 'pending' => 'ok', 'outdated' => ''][$version['state']] ?? 'off' }}"></span>
                        <b>{{ $version['name'] }}</b>
                        <span>{{ $version['installed'] }}</span>
                        <span class="muted">{{ match ($version['state']) {
                            Versions::CURRENT => 'up to date',
                            Versions::OUTDATED => $version['latest'] === null ? 'a new version is out' : "{$version['latest']} is out",
                            Versions::PENDING => "{$version['latest']} is out, its image is not there yet",
                            Versions::LOCAL => 'not from GitHub',
                            default => 'newest not known',
                        } }}{{ ($version['enabled'] ?? true) ? '' : ' · switched off' }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <div class="foot muted">
        @if ($unasked !== []) <p>Not asked yet: {{ implode(', ', $unasked) }}. That happens by itself within five minutes.</p> @endif
        <p>Watched: {{ implode(', ', array_keys($report->sections)) }}.</p>
        @foreach ($report->missing as $label => $plugin)
            <p>Not watched: {{ $label }}. The plugin {{ $plugin }} is not installed or switched off.</p>
        @endforeach
    </div>
</main>
<script>
    // Whatever updates or restarts a server asks first. The question is text of the page, never code.
    document.addEventListener('submit', (event) => {
        const question = event.target.dataset ? event.target.dataset.confirm : null;
        if (question && !window.confirm(question)) event.preventDefault();
    });
</script>
</body>
</html>
