<?php

namespace App\Http\Controllers;

use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    /**
     * Display the filtered security event stream.
     */
    public function index(Request $request): View
    {
        $severity = $request->query('severity');
        $severity = is_string($severity) && in_array($severity, SecurityLog::SEVERITIES, true)
            ? $severity
            : null;

        $categories = [
            'auth' => 'Authentication',
            '2fa' => 'Two-Factor',
            'oauth' => 'OAuth',
            'admin' => 'Administration',
        ];
        $category = $request->query('category');
        $category = is_string($category) && array_key_exists($category, $categories)
            ? $category
            : null;

        $userId = $request->query('user_id');
        $userId = is_string($userId) && Str::isUuid($userId) ? $userId : null;

        $logs = SecurityLog::query()
            ->with('user:id,name,email')
            ->when($severity, fn (Builder $query) => $query->where('severity', $severity))
            ->when($category, fn (Builder $query) => $query->where('event_type', 'like', $category.'.%'))
            ->when($userId, fn (Builder $query) => $query->where('user_id', $userId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(40)
            ->withQueryString();

        $users = User::query()
            ->select(['id', 'name', 'email'])
            ->orderBy('name')
            ->get();

        return view('audit-logs.index', [
            'logs' => $logs,
            'users' => $users,
            'severities' => SecurityLog::SEVERITIES,
            'categories' => $categories,
            'filters' => [
                'severity' => $severity,
                'category' => $category,
                'user_id' => $userId,
            ],
        ]);
    }

    /**
     * Prune records older than the retention window.
     */
    public function prune(): RedirectResponse
    {
        $deletedCount = SecurityLog::query()
            ->where('created_at', '<', now()->subDays(30))
            ->delete();

        return to_route('audit-logs.index')->with(
            'status',
            "Pruned {$deletedCount} security event(s) older than 30 days.",
        );
    }
}
