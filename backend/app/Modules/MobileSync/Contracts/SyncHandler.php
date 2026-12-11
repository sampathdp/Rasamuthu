<?php

namespace App\Modules\MobileSync\Contracts;

use App\Modules\MobileSync\Data\SyncContext;
use App\Modules\MobileSync\Data\SyncResult;

/**
 * Applies one type of mobile transaction using the same application services as the web API.
 * Handlers run inside a database transaction opened by SyncBatchProcessor.
 */
interface SyncHandler
{
    public function type(): string;

    /**
     * Laravel validation rules for the payload.
     *
     * @return array<string, mixed>
     */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $payload  validated payload
     */
    public function handle(array $payload, string $clientTransactionId, SyncContext $context): SyncResult;
}
