<?php

namespace App\Modules\Audit\Support;

use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\StaffUser;
use Illuminate\Support\Facades\Log;

/**
 * The single call for "who did what" (D-017). It writes a row of audit_events in the caller's
 * transaction, so a rolled-back action leaves none, and a log line. With the address it came from and, from
 * Step 8.3, the device (D-057): the signed-in token's, or the one a login names.
 */
final class AuditTrail
{
    public const SECURITY_PREFIXES = ['access.', 'device.', 'auth.', 'audit.'];

    /** Events of other areas that are about access: reading an employee's documents (D-049). */
    public const SECURITY_EVENTS = ['documents.downloaded'];

    public static function record(string $event, ?StaffUser $actor, array $context = [], ?string $deviceId = null): AuditEvent
    {
        $category = self::categoryOf($event);
        $fromRequest = ! app()->runningInConsole() || app()->runningUnitTests();
        $ip = $fromRequest ? request()?->ip() : null;
        $deviceId ??= $fromRequest ? self::currentDevice() : null;

        $row = new AuditEvent;
        $row->forceFill([
            'event' => $event,
            'category' => $category,
            'actor_id' => $actor?->getKey(),
            'context' => $context,
            'ip' => $ip,
            'device_id' => $deviceId,
            'related_ids' => self::toPostgresArray(self::relatedIds($context)),
        ])->save();

        Log::info('audit.'.$event, ['actor_id' => $actor?->getKey(), 'context' => $context]);

        return $row;
    }

    /** The device of the token the request is signed in with, if any. */
    private static function currentDevice(): ?string
    {
        $token = request()?->user()?->currentAccessToken();

        return $token instanceof AccessToken && $token->exists ? $token->getAttribute('staff_device_id') : null;
    }

    /** @param list<string> $values */
    private static function toPostgresArray(array $values): string
    {
        $quoted = array_map(fn (string $v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values);

        return '{'.implode(',', $quoted).'}';
    }

    public static function categoryOf(string $event): string
    {
        if (in_array($event, self::SECURITY_EVENTS, true)) {
            return 'security';
        }

        foreach (self::SECURITY_PREFIXES as $prefix) {
            if (str_starts_with($event, $prefix)) {
                return 'security';
            }
        }

        return 'operations';
    }

    /**
     * The record ids an event is about: the context's `id`, `*_id` and `*_ids` values, at any depth.
     *
     * @return list<string>
     */
    public static function relatedIds(array $context): array
    {
        $ids = [];

        $walk = function (array $values) use (&$walk, &$ids): void {
            foreach ($values as $key => $value) {
                $isIdKey = is_string($key) && ($key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_ids'));

                if ($isIdKey && (is_string($value) || is_int($value))) {
                    $ids[] = (string) $value;
                } elseif ($isIdKey && is_array($value)) {
                    foreach ($value as $item) {
                        if (is_string($item) || is_int($item)) {
                            $ids[] = (string) $item;
                        }
                    }
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };

        $walk($context);

        return array_values(array_unique($ids));
    }
}
