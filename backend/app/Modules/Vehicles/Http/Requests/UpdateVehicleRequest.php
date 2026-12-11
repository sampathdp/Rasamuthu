<?php

namespace App\Modules\Vehicles\Http\Requests;

/**
 * Partial update. A vehicle with its own warehouse cannot change branch.
 */
class UpdateVehicleRequest extends StoreVehicleRequest {}
