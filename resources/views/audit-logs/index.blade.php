<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0a0a0c">
    <title>Security Event Stream | The Hive Project</title>
    @vite('resources/js/audit-logs.js')
</head>
<body>
    <main class="audit-shell">
        <header class="page-header">
            <div>
                <a class="return-link" href="{{ route('dashboard') }}">Return to Core</a>
                <p class="eyebrow">Identity Core // Security Monitor</p>
                <h1>Security Event Stream</h1>
                <p class="lead">Review authentication, OAuth, 2FA, and administrative events across the Hub.</p>
            </div>
            <form method="POST" action="{{ route('audit-logs.prune') }}" data-confirm="Permanently delete security events older than 30 days?">
                @csrf
                @method('DELETE')
                <button class="danger-action" type="submit">Prune Events &gt; 30 Days</button>
            </form>
        </header>

        @if (session('status'))
            <div class="alert" role="status">{{ session('status') }}</div>
        @endif

        <form class="filter-panel" method="GET" action="{{ route('audit-logs.index') }}">
            <div class="filter-field">
                <label for="severity">Severity</label>
                <select id="severity" name="severity">
                    <option value="">All severities</option>
                    @foreach ($severities as $severity)
                        <option value="{{ $severity }}" @selected($filters['severity'] === $severity)>{{ strtoupper($severity) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-field">
                <label for="category">Event category</label>
                <select id="category" name="category">
                    <option value="">All categories</option>
                    @foreach ($categories as $categoryKey => $categoryLabel)
                        <option value="{{ $categoryKey }}" @selected($filters['category'] === $categoryKey)>{{ $categoryLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-field filter-user">
                <label for="user_id">Operator</label>
                <select id="user_id" name="user_id">
                    <option value="">All operators</option>
                    @foreach ($users as $operator)
                        <option value="{{ $operator->getKey() }}" @selected($filters['user_id'] === $operator->getKey())>{{ $operator->name }} // {{ $operator->email }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-actions">
                <button class="action" type="submit">Apply filters</button>
                <a class="clear-link" href="{{ route('audit-logs.index') }}">Clear</a>
            </div>
        </form>

        <section class="stream-panel" aria-label="Security audit events">
            <div class="stream-heading">
                <div>
                    <span class="panel-index">LIVE RECORD // NEWEST FIRST</span>
                    <h2>Audit Ledger</h2>
                </div>
                <span class="record-count">{{ $logs->total() }} RECORDS</span>
            </div>

            @if ($logs->isEmpty())
                <p class="empty-state">No security events match the current filters.</p>
            @else
                <div class="table-wrap">
                    <table class="audit-table">
                        <thead>
                            <tr>
                                <th scope="col">Timestamp</th>
                                <th scope="col">Operator</th>
                                <th scope="col">Event / Context</th>
                                <th scope="col">Severity</th>
                                <th scope="col">IP Address</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($logs as $log)
                                <tr>
                                    <td class="event-time">{{ $log->created_at?->format('Y-m-d H:i:s') ?? 'Unknown' }}</td>
                                    <td class="operator-cell">
                                        @if ($log->user)
                                            <span>{{ $log->user->name }}</span>
                                            <small>{{ $log->user->email }}</small>
                                        @else
                                            <span class="system-user">SYSTEM / DELETED ACCOUNT</span>
                                        @endif
                                    </td>
                                    <td class="event-cell">
                                        <span class="event-type">{{ strtoupper($log->event_type) }}</span>
                                        <p>{{ $log->description }}</p>
                                        @if ($log->metadata || $log->user_agent)
                                            <details class="event-details">
                                                <summary>Context details</summary>
                                                @if ($log->metadata)
                                                    <div class="metadata-tags">
                                                        @foreach ($log->metadata as $key => $value)
                                                            <span class="metadata-tag"><strong>{{ str_replace('_', ' ', ucfirst($key)) }}</strong> {{ is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</span>
                                                        @endforeach
                                                    </div>
                                                @endif
                                                @if ($log->user_agent)
                                                    <p class="user-agent"><strong>USER AGENT</strong> {{ $log->user_agent }}</p>
                                                @endif
                                            </details>
                                        @endif
                                    </td>
                                    <td><span class="severity-badge severity-{{ $log->severity }}">{{ strtoupper($log->severity) }}</span></td>
                                    <td class="event-ip">{{ $log->ip_address ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($logs->hasPages())
                    <nav class="pagination" aria-label="Audit log pages">
                        <div class="pagination-summary">PAGE {{ $logs->currentPage() }} / {{ $logs->lastPage() }}</div>
                        <div class="pagination-links">
                            @if ($logs->onFirstPage())
                                <span class="page-link disabled">← Previous</span>
                            @else
                                <a class="page-link" href="{{ $logs->previousPageUrl() }}">← Previous</a>
                            @endif
                            @if ($logs->hasMorePages())
                                <a class="page-link" href="{{ $logs->nextPageUrl() }}">Next →</a>
                            @else
                                <span class="page-link disabled">Next →</span>
                            @endif
                        </div>
                    </nav>
                @endif
            @endif
        </section>
    </main>
</body>
</html>
