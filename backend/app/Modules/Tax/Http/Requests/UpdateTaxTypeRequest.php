<?php

namespace App\Modules\Tax\Http\Requests;

/**
 * Partial update. Calculation settings are locked once documents used the type
 * (409 TAX_TYPE_IN_USE).
 */
class UpdateTaxTypeRequest extends StoreTaxTypeRequest {}
