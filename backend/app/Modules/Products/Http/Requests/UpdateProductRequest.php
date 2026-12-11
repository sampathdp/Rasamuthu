<?php

namespace App\Modules\Products\Http\Requests;

/**
 * Partial update: every field is optional. "units", when sent, replaces the whole set of
 * alternative units.
 */
class UpdateProductRequest extends StoreProductRequest {}
