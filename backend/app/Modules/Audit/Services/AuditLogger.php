<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Request;

/**
 * Writes audit records for important business events.
 *
 * Called by application services inside their database transaction, so an audit record
 * exists if and only if the audited change was committed. Sensitive keys are stripped.
 */
class AuditLogger
{
    /** Keys that must never be persisted in audit values. */
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'remember_token', 'token',
        'access_token', 'plain_text_token', 'api_key', 'secret', 'card_number', 'cvv', 'pin',
    ];

    /**
     * Identifiers whose changes must stay visible (e.g. a changed supplier bank account is a
     * payment-fraud signal) but must not be stored in full: only the last 4 characters are kept.
     */
    private const MASKED_KEYS = ['bank_account_number', 'nic_number'];

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function record(
        string $event,
        string $module,
        ?Model $subject = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $description = null,
        ?int $userId = null,
    ): AuditLog {
        return AuditLog::query()->create([
            'user_id' => $userId ?? Auth::id(),
            'event' => $event,
            'module' => $module,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'description' => $description !== null ? mb_substr($description, 0, 500) : null,
            'old_values' => $oldValues !== null ? $this->sanitize($oldValues) : null,
            'new_values' => $newValues !== null ? $this->sanitize($newValues) : null,
            'ip_address' => app()->runningInConsole() ? null : Request::ip(),
            'user_agent' => app()->runningInConsole() ? 'console' : mb_substr((string) Request::userAgent(), 0, 500),
            'device_identifier' => app()->runningInConsole() ? null : Request::header('X-Device-Id'),
            'request_id' => Context::get('request_id'),
        ]);
    }

    /**
     * Records the changed attributes of an Eloquent model (call before save()).
     */
    public function recordModelChanges(string $event, string $module, Model $model, ?string $description = null): AuditLog
    {
        $dirty = $model->getDirty();
        $original = array_intersect_key($model->getOriginal(), $dirty);

        return $this->record($event, $module, $model, $original, $dirty, $description);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function sanitize(array $values): array
    {
        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::SENSITIVE_KEYS, true)) {
                $values[$key] = '[REDACTED]';
            } elseif (in_array(strtolower((string) $key), self::MASKED_KEYS, true) && is_scalar($value) && $value !== '') {
                $values[$key] = str_repeat('*', max(0, mb_strlen((string) $value) - 4)).mb_substr((string) $value, -4);
            } elseif (is_array($value)) {
                $values[$key] = $this->sanitize($value);
            }
        }

        return $values;
    }
}
