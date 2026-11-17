<?php

namespace App\Services;

use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class SecurityLogger
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function log(
        string $eventType,
        string $description,
        string $severity = 'info',
        ?User $user = null,
        array $metadata = [],
    ): void {
        if (! in_array($severity, SecurityLog::SEVERITIES, true)) {
            throw new InvalidArgumentException('Unsupported security log severity.');
        }

        $request = app()->bound('request') ? request() : null;

        try {
            SecurityLog::query()->create([
                'user_id' => $user?->getKey(),
                'event_type' => $eventType,
                'severity' => $severity,
                'description' => Str::limit($description, 255, ''),
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
                'metadata' => $metadata === [] ? null : $metadata,
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
