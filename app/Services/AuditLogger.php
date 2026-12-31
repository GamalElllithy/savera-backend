<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/** Redacted audit trail for price/stock/status/settings changes (spec §4.12). */
final class AuditLogger
{
    private const REDACTED_KEYS = ['password', 'token', 'secret', 'api_key', 'guest_token_hash'];

    public static function log(?int $actorId, string $action, ?Model $subject, ?array $before, ?array $after): void
    {
        AuditLog::query()->create([
            'actor_user_id' => $actorId,
            'action' => $action,
            'subject_type' => $subject !== null ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'before' => self::redact($before),
            'after' => self::redact($after),
            'created_at' => now(),
        ]);
    }

    private static function redact(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::REDACTED_KEYS, true)) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }

        return $values;
    }
}
