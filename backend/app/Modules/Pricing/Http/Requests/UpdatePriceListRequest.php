<?php

namespace App\Modules\Pricing\Http\Requests;

/**
 * Partial update. The currency and the tax convention are locked once the list holds prices.
 */
class UpdatePriceListRequest extends StorePriceListRequest {}
