<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Both branches print the same address and phone number on invoices and receipts. The company
 * carries them too, because a branch without its own registered name prints as the company.
 *
 * On a fresh database there is no company or branch yet, so set them in Settings there.
 */
return new class extends Migration
{
    private const CONTACT = [
        'address_line1' => 'Kotaweharagala, Wellawaya',
        'address_line2' => 'Monaragala, Sri Lanka',
        'city' => null,
        'phone' => '0552280024',
    ];

    public function up(): void
    {
        foreach (['companies', 'branches'] as $table) {
            DB::table($table)->update(self::CONTACT + ['updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // The earlier values are not kept. Change them in Settings if needed.
    }
};
