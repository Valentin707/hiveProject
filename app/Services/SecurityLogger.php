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
        $sanitizedMetadata = self::sanitizeMetadata($metadata);

        try {
            SecurityLog::query()->create([
                'user_id' => $user?->getKey(),
                'event_type' => $eventType,
                'severity' => $severity,
                'description' => Str::limit($description, 255, ''),
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
                'metadata' => $sanitizedMetadata === [] ? null : $sanitizedMetadata,
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @return array<array-key, mixed>
     */
    private static function sanitizeMetadata(array $metadata): array
    {
        $sanitized = [];

        foreach ($metadata as $key => $value) {
            $normalizedKey = strtolower(preg_replace('/[^a-z]/i', '', (string) $key) ?? '');

            if (preg_match('/password|secret|otp|onetime|code|token|authorization|cookie|recovery|credential|privatekey|apikey|bearer/', $normalizedKey) === 1) {
                continue;
            }

            $sanitized[$key] = is_array($value) ? self::sanitizeMetadata($value) : $value;
        }

        return $sanitized;
    }
}
