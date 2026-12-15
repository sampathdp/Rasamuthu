<?php

namespace App\Modules\Representatives\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\Identity\Services\UserService;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\MasterData\Models\CashBankAccount;
use App\Modules\MasterData\Services\CashBankAccountService;
use App\Modules\Representatives\Models\SalesRepresentative;
use App\Modules\Warehouses\Enums\WarehouseType;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for sales representatives. Every representative owns one stock account, a
 * warehouse of type "representative" created with them (ensureWarehouse).
 *
 * The linked user decides who may sync through the representative's devices
 * (DeviceService::resolveActiveDevice). Changing that link or the branch is therefore audited
 * as "representative_assignment_changed", and a representative who holds a mobile device
 * cannot be left without a user: the device check would then accept any user.
 */
class SalesRepresentativeService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
        private readonly UserService $users,
        private readonly CashBankAccountService $cashBankAccounts,
    ) {}

    /**
     * "login" {username, password, email?} creates the app user and links it. One transaction:
     * a failure leaves neither a user nor a representative behind.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): SalesRepresentative
    {
        return DB::transaction(function () use ($data): SalesRepresentative {
            $login = $data['login'] ?? null;
            unset($data['login']);
            if ($login !== null) {
                $user = $this->users->create([
                    'name' => $data['name'],
                    'username' => $login['username'],
                    'email' => $login['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'password' => $login['password'],
                    'default_branch_id' => $data['branch_id'],
                    'roles' => ['sales_representative'],
                ]);
                $data['user_id'] = $user->id;
            }

            $data = $this->numbers->withMasterCode($data, 'sales_representative', 'sales_representatives');
            $representative = SalesRepresentative::query()->create($data + ['status' => MasterDataStatus::Active->value])->refresh();
            $this->auditLogger->record('representative_created', 'master_data', $representative, newValues: $representative->only(array_keys($data)));
            $this->ensureWarehouse($representative);
            $this->ensureFloat($representative);

            return $representative;
        });
    }

    /**
     * Idempotent: gives the representative the cash float their cash and cheque collections go
     * into (BD-12). Returns the existing active float, a new one, or null when the chart of
     * accounts has no room for one; "representatives:ensure-floats" fills those in later.
     */
    public function ensureFloat(SalesRepresentative $representative): ?CashBankAccount
    {
        return DB::transaction(function () use ($representative): ?CashBankAccount {
            SalesRepresentative::query()->whereKey($representative->id)->lockForUpdate()->firstOrFail();

            $existing = CashBankAccount::query()
                ->where('sales_representative_id', $representative->id)
                ->where('is_active', true)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
            if (! $this->cashBankAccounts->floatLedgerAvailable()) {
                return null;
            }

            $code = $this->numbers->nextMasterCode(
                'representative_float',
                fn (string $candidate): bool => CashBankAccount::query()->where('code', $candidate)->exists(),
            );

            return $this->cashBankAccounts->create([
                'code' => $code,
                'name' => mb_substr("Cash float {$representative->code} {$representative->name}", 0, 150),
                'account_kind' => 'cash',
                'branch_id' => $representative->branch_id,
                'sales_representative_id' => $representative->id,
            ]);
        });
    }

    /**
     * Idempotent: creates the representative's stock warehouse on first call and returns the
     * existing one afterwards.
     */
    public function ensureWarehouse(SalesRepresentative $representative): Warehouse
    {
        return DB::transaction(function () use ($representative): Warehouse {
            SalesRepresentative::query()->whereKey($representative->id)->lockForUpdate()->firstOrFail();

            $existing = Warehouse::query()->withTrashed()->where('sales_representative_id', $representative->id)->first();
            if ($existing !== null) {
                return $existing;
            }

            $data = $this->numbers->withMasterCode([], 'warehouse', 'warehouses');

            return Warehouse::query()->create($data + [
                'branch_id' => $representative->branch_id,
                'name' => "Stock {$representative->code} {$representative->name}",
                'warehouse_type' => WarehouseType::Representative,
                'sales_representative_id' => $representative->id,
                'is_sellable_stock' => true,
                'allow_negative_stock' => false,
                'is_active' => true,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(SalesRepresentative $representative, array $data): SalesRepresentative
    {
        return DB::transaction(function () use ($representative, $data): SalesRepresentative {
            $representative = SalesRepresentative::query()->whereKey($representative->id)->lockForUpdate()->firstOrFail();
            $representative->fill($data);

            if ($representative->isDirty('user_id') && $representative->user_id === null && $this->holdsDevice($representative)) {
                throw new BusinessRuleException('REPRESENTATIVE_HAS_DEVICE', "Representative {$representative->code} holds a mobile device; link another user instead of removing the user.", status: 409);
            }

            $branchChanged = $representative->isDirty('branch_id');
            if ($branchChanged && DB::table('stock_movements as m')->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')->where('w.sales_representative_id', $representative->id)->exists()) {
                throw new BusinessRuleException('REPRESENTATIVE_HAS_STOCK_HISTORY', "Representative {$representative->code} has stock movements in their own warehouse; they cannot move to another branch.", status: 409);
            }

            if ($representative->isDirty()) {
                $event = $representative->isDirty(['user_id', 'branch_id']) ? 'representative_assignment_changed' : 'representative_updated';
                $this->auditLogger->recordModelChanges($event, 'master_data', $representative);
                $representative->save();
                if ($branchChanged) {
                    Warehouse::query()->where('sales_representative_id', $representative->id)->update(['branch_id' => $representative->branch_id]);
                }
            }

            return $representative;
        });
    }

    public function setStatus(SalesRepresentative $representative, MasterDataStatus $status): SalesRepresentative
    {
        return DB::transaction(function () use ($representative, $status): SalesRepresentative {
            $representative = SalesRepresentative::query()->whereKey($representative->id)->lockForUpdate()->firstOrFail();
            if ($representative->status === $status->value) {
                return $representative;
            }
            if ($status === MasterDataStatus::Inactive && $this->holdsStock($representative)) {
                throw new BusinessRuleException('REPRESENTATIVE_HAS_STOCK', "Representative {$representative->code} still holds stock. Return or adjust it to zero before deactivating.", status: 409);
            }

            $representative->status = $status->value;
            $this->auditLogger->recordModelChanges($status === MasterDataStatus::Active ? 'representative_activated' : 'representative_deactivated', 'master_data', $representative);
            $representative->save();
            if ($status === MasterDataStatus::Active) {
                $this->ensureFloat($representative);
            }

            return $representative;
        });
    }

    private function holdsStock(SalesRepresentative $representative): bool
    {
        return DB::table('inventory_balances as b')
            ->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')
            ->where('w.sales_representative_id', $representative->id)
            ->where('b.quantity_on_hand', '<>', 0)
            ->exists();
    }

    private function holdsDevice(SalesRepresentative $representative): bool
    {
        return DB::table('device_assignments')
            ->where('sales_representative_id', $representative->id)
            ->where(fn ($query) => $query->whereNull('assigned_to')->orWhere('assigned_to', '>', now()))
            ->exists();
    }
}
