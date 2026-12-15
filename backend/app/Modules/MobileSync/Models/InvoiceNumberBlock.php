<?php

namespace App\Modules\MobileSync\Models;

use App\Modules\Core\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A range of one representative's invoice number sequence reserved for a phone.
 *
 * @property string $ulid
 * @property int $sales_representative_id
 * @property int $mobile_device_id
 * @property int $year
 * @property string $prefix
 * @property int $padding
 * @property int $start_number
 * @property int $end_number
 * @property Carbon $allocated_at
 */
class InvoiceNumberBlock extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['allocated_at' => 'datetime'];
    }

    public function format(int $number): string
    {
        return $this->prefix.'-'.$this->year.'-'.str_pad((string) $number, $this->padding, '0', STR_PAD_LEFT);
    }
}
