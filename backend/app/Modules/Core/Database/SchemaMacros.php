<?php

namespace App\Modules\Core\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;

/**
 * Column-type standards shared by every migration.
 *
 * Centralising precision here guarantees that money, quantity and cost columns
 * use identical DECIMAL definitions across all modules (never FLOAT/DOUBLE).
 * See docs/database/DATABASE_DESIGN.md §4 "Data type standards".
 */
final class SchemaMacros
{
    public const AMOUNT_PRECISION = 18;

    public const AMOUNT_SCALE = 2;

    public const QUANTITY_SCALE = 4;

    public const PRICE_SCALE = 4;

    public const COST_SCALE = 6;

    public static function register(): void
    {
        /** Externally exposed, time-ordered identifier (ULID, 26 chars). */
        Blueprint::macro('publicId', function (string $column = 'ulid'): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->char($column, 26)->unique();
        });

        /** Monetary amount in currency precision: DECIMAL(18,2). */
        Blueprint::macro('amount', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, SchemaMacros::AMOUNT_PRECISION, SchemaMacros::AMOUNT_SCALE)->default(0);
        });

        /** Stock or document quantity: DECIMAL(18,4). Supports grams, kg, packets, boxes. */
        Blueprint::macro('quantity', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, 18, SchemaMacros::QUANTITY_SCALE)->default(0);
        });

        /** Selling or purchase unit price: DECIMAL(18,4). */
        Blueprint::macro('unitPrice', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, 18, SchemaMacros::PRICE_SCALE)->default(0);
        });

        /** Inventory unit cost: DECIMAL(18,6) so per-gram costs stay accurate. */
        Blueprint::macro('unitCost', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, 18, SchemaMacros::COST_SCALE)->default(0);
        });

        /** Unit-of-measure conversion factor to the product base unit: DECIMAL(20,8). */
        Blueprint::macro('conversionFactor', function (string $column = 'conversion_factor'): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, 20, 8)->default(1);
        });

        /** Percentage rate such as a tax or discount rate: DECIMAL(9,4). */
        Blueprint::macro('rate', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, 9, 4)->default(0);
        });

        /** created_by / updated_by user stamps. Users are never hard-deleted. */
        Blueprint::macro('userStamps', function (): void {
            /** @var Blueprint $this */
            $this->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $this->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
        });

        /** Posting stamps for documents that move through draft -> posted. */
        Blueprint::macro('postingStamps', function (): void {
            /** @var Blueprint $this */
            $this->timestamp('posted_at')->nullable();
            $this->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
        });

        /** Reversal stamps for posted documents that are cancelled by a reversing transaction. */
        Blueprint::macro('reversalStamps', function (): void {
            /** @var Blueprint $this */
            $this->timestamp('reversed_at')->nullable();
            $this->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $this->string('reversal_reason', 500)->nullable();
        });

        /**
         * Offline/mobile origin columns: the client-generated ULID makes replays idempotent.
         */
        Blueprint::macro('originColumns', function (): void {
            /** @var Blueprint $this */
            $this->string('origin', 20)->default('web');
            $this->char('client_reference', 26)->nullable()->unique();
            $this->foreignId('mobile_device_id')->nullable()->constrained('mobile_devices')->restrictOnDelete();
        });
    }
}
