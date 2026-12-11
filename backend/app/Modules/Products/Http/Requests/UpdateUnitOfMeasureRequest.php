<?php

namespace App\Modules\Products\Http\Requests;

/**
 * Partial update. Category, ratio and base flag are locked once the unit is in use.
 */
class UpdateUnitOfMeasureRequest extends StoreUnitOfMeasureRequest {}
