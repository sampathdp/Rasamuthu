<?php

namespace App\Modules\MobileSync\Data;

use App\Modules\Identity\Models\User;
use App\Modules\MobileSync\Models\MobileDevice;
use App\Modules\MobileSync\Models\SyncBatch;

final readonly class SyncContext
{
    public function __construct(
        public User $user,
        public MobileDevice $device,
        public SyncBatch $batch,
        public ?int $salesRepresentativeId,
    ) {}
}
