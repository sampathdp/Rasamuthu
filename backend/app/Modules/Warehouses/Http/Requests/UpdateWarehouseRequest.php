<?php

namespace App\Modules\Warehouses\Http\Requests;

/**
 * Partial update. Branch, type, vehicle and inventory account are locked once stock has moved.
 */
class UpdateWarehouseRequest extends StoreWarehouseRequest {}
