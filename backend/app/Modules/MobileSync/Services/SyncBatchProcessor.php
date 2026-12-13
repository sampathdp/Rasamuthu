<?php

namespace App\Modules\MobileSync\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Enums\SyncItemStatus;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Models\SyncBatch;
use App\Modules\MobileSync\Models\SyncError;
use App\Modules\MobileSync\Models\SyncTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Retry-safe processing of offline transactions uploaded by a mobile device.
 *
 * - Each item carries a client-generated ULID (client_transaction_id), unique server-wide.
 * - An item already processed is acknowledged as "duplicate" with the original server
 *   reference and is NOT applied again (same id + different payload => rejected).
 * - Each item is applied in its own database transaction together with its acknowledgement,
 *   so a crash can never leave a document without its sync record (or vice versa).
 * - Business/validation failures are "rejected" (permanent); unexpected errors are "failed"
 *   (retryable with the same id). Every failure is logged in sync_errors.
 */
class SyncBatchProcessor
{
    public function __construct(private readonly SyncHandlerRegistry $handlers) {}

    /**
     * @param  list<array{client_transaction_id: string, type: string, client_created_at?: string|null, payload: array<string, mixed>}>  $items
     * @return array{batch_id: string, status: string, results: list<array<string, mixed>>}
     */
    public function process(User $user, MobileDevice $device, string $clientBatchId, array $items, ?string $appVersion = null): array
    {
        $representativeId = $device->currentSalesRepresentativeId();
        if ($representativeId === null) {
            // Without an assignment, documents would be credited to the customer's default
            // representative instead of the person who made the sale.
            throw new BusinessRuleException('DEVICE_NOT_ASSIGNED', 'This device is not assigned to a sales representative. Ask an administrator to assign it.', status: 403);
        }

        $batch = $this->openBatch($user, $device, $clientBatchId, count($items), $appVersion);
        $context = new SyncContext($user, $device, $batch, $representativeId);

        $results = [];
        foreach ($items as $item) {
            $results[] = $this->processItem($batch, $device, $context, $item);
        }

        $counts = array_count_values(array_column($results, 'status'));
        $failed = ($counts[SyncItemStatus::Rejected->value] ?? 0) + ($counts[SyncItemStatus::Failed->value] ?? 0);

        $batch->forceFill([
            'processed_items' => $batch->processed_items + ($counts[SyncItemStatus::Processed->value] ?? 0),
            'duplicate_items' => $batch->duplicate_items + ($counts[SyncItemStatus::Duplicate->value] ?? 0),
            'failed_items' => $failed,
            'status' => $failed === 0 ? 'completed' : ($failed === count($results) ? 'failed' : 'partially_failed'),
            'completed_at' => now(),
        ])->save();

        $device->forceFill(['last_synced_at' => now(), 'last_seen_at' => now(), 'app_version' => $appVersion ?? $device->app_version])->save();

        return ['batch_id' => $batch->ulid, 'status' => $batch->status, 'results' => $results];
    }

    private function openBatch(User $user, MobileDevice $device, string $clientBatchId, int $itemCount, ?string $appVersion): SyncBatch
    {
        SyncBatch::query()->insertOrIgnore([
            'ulid' => (string) Str::ulid(),
            'mobile_device_id' => $device->id,
            'user_id' => $user->id,
            'client_batch_id' => $clientBatchId,
            'app_version' => $appVersion,
            'status' => 'received',
            'total_items' => $itemCount,
            'received_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return SyncBatch::query()->where('mobile_device_id', $device->id)->where('client_batch_id', $clientBatchId)->firstOrFail();
    }

    /**
     * @param  array{client_transaction_id: string, type: string, client_created_at?: string|null, payload: array<string, mixed>}  $item
     * @return array<string, mixed>
     */
    private function processItem(SyncBatch $batch, MobileDevice $device, SyncContext $context, array $item): array
    {
        $clientId = $item['client_transaction_id'];
        $payloadHash = hash('sha256', json_encode($item['payload'], JSON_THROW_ON_ERROR));

        $record = SyncTransaction::query()->where('client_transaction_id', $clientId)->first();

        if ($record !== null) {
            if ((int) $record->mobile_device_id !== $device->id || $record->payload_hash !== $payloadHash || $record->transaction_type !== $item['type']) {
                return $this->acknowledge($clientId, SyncItemStatus::Rejected, errorCode: 'CLIENT_ID_CONFLICT',
                    errorMessage: 'This client_transaction_id was already used for different data.');
            }
            if ($record->status === SyncItemStatus::Processed) {
                return $this->acknowledge($clientId, SyncItemStatus::Duplicate, $record);
            }
            if ($record->status === SyncItemStatus::Rejected) {
                return $this->acknowledge($clientId, SyncItemStatus::Rejected, $record, $record->error_code, $record->error_message);
            }
        } else {
            SyncTransaction::query()->insertOrIgnore([
                'sync_batch_id' => $batch->id,
                'mobile_device_id' => $device->id,
                'client_transaction_id' => $clientId,
                'transaction_type' => $item['type'],
                'client_created_at' => isset($item['client_created_at']) ? CarbonImmutable::parse($item['client_created_at'])->utc() : null,
                'payload' => json_encode($item['payload'], JSON_THROW_ON_ERROR),
                'payload_hash' => $payloadHash,
                'status' => SyncItemStatus::Pending->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $record = SyncTransaction::query()->where('client_transaction_id', $clientId)->firstOrFail();
        }

        $handler = $this->handlers->get($item['type']);
        if ($handler === null) {
            return $this->fail($record, SyncItemStatus::Rejected, 'UNSUPPORTED_TYPE', "Unsupported transaction type [{$item['type']}].");
        }
        if (! $context->user->hasPermission($handler->requiredPermission())) {
            return $this->fail($record, SyncItemStatus::Rejected, 'FORBIDDEN', "You are not allowed to submit {$item['type']} transactions.");
        }

        try {
            $payload = Validator::make($item['payload'], $handler->rules())->validate();

            return DB::transaction(function () use ($handler, $payload, $clientId, $context, $record): array {
                /** @var SyncTransaction $locked */
                $locked = SyncTransaction::query()->lockForUpdate()->findOrFail($record->id);
                if ($locked->status === SyncItemStatus::Processed) {
                    return $this->acknowledge($clientId, SyncItemStatus::Duplicate, $locked);
                }

                $result = $handler->handle($payload, $clientId, $context);

                $locked->forceFill([
                    'status' => SyncItemStatus::Processed,
                    'server_entity_type' => $result->entityType,
                    'server_entity_id' => $result->entityId,
                    'server_reference' => $result->reference,
                    'server_public_id' => $result->publicId,
                    'error_code' => null,
                    'error_message' => null,
                    'attempts' => $locked->attempts + 1,
                    'processed_at' => now(),
                ])->save();

                return $this->acknowledge($clientId, SyncItemStatus::Processed, $locked, publicId: $result->publicId);
            });
        } catch (ValidationException $exception) {
            return $this->fail($record, SyncItemStatus::Rejected, 'VALIDATION_FAILED', 'The payload is invalid.', $exception->errors());
        } catch (BusinessRuleException $exception) {
            return $this->fail($record, SyncItemStatus::Rejected, $exception->errorCode, $exception->getMessage(), $exception->context);
        } catch (ModelNotFoundException $exception) {
            return $this->fail($record, SyncItemStatus::Rejected, 'REFERENCE_NOT_FOUND', 'A referenced record does not exist on the server.');
        } catch (Throwable $exception) {
            Log::error('mobile_sync.item_failed', ['client_transaction_id' => $clientId, 'exception' => $exception]);

            return $this->fail($record, SyncItemStatus::Failed, 'SERVER_ERROR', 'The transaction could not be processed; retry later.');
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function fail(SyncTransaction $record, SyncItemStatus $status, string $code, string $message, array $context = []): array
    {
        $attempt = $record->attempts + 1;
        $record->forceFill(['status' => $status, 'error_code' => $code, 'error_message' => mb_substr($message, 0, 1000), 'attempts' => $attempt])->save();

        SyncError::query()->create([
            'sync_transaction_id' => $record->id,
            'attempt' => $attempt,
            'error_code' => $code,
            'error_message' => mb_substr($message, 0, 1000),
            'context' => $context ?: null,
        ]);

        return $this->acknowledge($record->client_transaction_id, $status, $record, $code, $message, details: $context);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function acknowledge(
        string $clientId,
        SyncItemStatus $status,
        ?SyncTransaction $record = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
        ?string $publicId = null,
        array $details = [],
    ): array {
        return array_filter([
            'client_transaction_id' => $clientId,
            'status' => $status->value,
            'server_entity_type' => $record?->server_entity_type,
            'server_reference' => $record?->server_reference,
            'server_id' => $publicId ?? $record?->server_public_id,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'error_details' => $details ?: null,
        ], fn ($value) => $value !== null);
    }
}
