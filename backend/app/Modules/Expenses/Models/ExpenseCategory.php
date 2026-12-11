<?php

namespace App\Modules\Expenses\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property bool $requires_approval
 * @property bool $is_available_on_mobile
 * @property bool $is_active
 */
class ExpenseCategory extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['requires_approval' => 'boolean', 'is_available_on_mobile' => 'boolean', 'is_active' => 'boolean'];
    }
}
