<?php

namespace App\Modules\Customers\Http\Requests;

/**
 * Partial update. "contacts" / "addresses", when sent, replace the stored lists.
 */
class UpdateCustomerRequest extends StoreCustomerRequest {}
