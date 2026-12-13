<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\DocumentNumberService;
use App\Modules\MasterData\Enums\MasterDataStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAddress;
use App\Modules\Suppliers\Models\SupplierContact;
use Illuminate\Support\Facades\DB;

/**
 * Single writer for suppliers, their contacts and addresses. Purchasing and supplier payments
 * are not part of this service.
 *
 * Bank details are audited like any other field; AuditLogger masks the account number so a
 * change stays visible (a payment-fraud signal) without storing the full number.
 */
class SupplierService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Supplier
    {
        return DB::transaction(function () use ($data): Supplier {
            $data = $this->numbers->withMasterCode($data, 'supplier', 'suppliers');
            [$contacts, $addresses] = [$data['contacts'] ?? null, $data['addresses'] ?? null];
            unset($data['contacts'], $data['addresses']);

            $supplier = Supplier::query()->create($data + ['status' => MasterDataStatus::Active->value])->refresh();
            $this->replaceChildren($supplier, $contacts, $addresses);

            $this->auditLogger->record('supplier_created', 'master_data', $supplier, newValues: $supplier->only(array_keys($data))
                + array_filter(['contacts' => $contacts, 'addresses' => $addresses], fn ($value) => $value !== null));

            return $supplier;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Supplier $supplier, array $data): Supplier
    {
        return DB::transaction(function () use ($supplier, $data): Supplier {
            [$contacts, $addresses] = [$data['contacts'] ?? null, $data['addresses'] ?? null];
            unset($data['contacts'], $data['addresses']);

            $supplier->fill($data);
            if ($supplier->isDirty()) {
                $event = $supplier->isDirty(['bank_name', 'bank_account_name', 'bank_account_number']) ? 'supplier_bank_details_changed' : 'supplier_updated';
                $this->auditLogger->recordModelChanges($event, 'master_data', $supplier);
                $supplier->save();
            }

            if ($contacts !== null || $addresses !== null) {
                $this->replaceChildren($supplier, $contacts, $addresses);
                $this->auditLogger->record('supplier_contacts_changed', 'master_data', $supplier, newValues: array_filter(
                    ['contacts' => $contacts, 'addresses' => $addresses],
                    fn ($value) => $value !== null,
                ));
            }

            return $supplier;
        });
    }

    public function setStatus(Supplier $supplier, MasterDataStatus $status): Supplier
    {
        return DB::transaction(function () use ($supplier, $status): Supplier {
            if ($supplier->status === $status->value) {
                return $supplier;
            }
            $supplier->status = $status->value;
            $this->auditLogger->recordModelChanges($status === MasterDataStatus::Active ? 'supplier_activated' : 'supplier_deactivated', 'master_data', $supplier);
            $supplier->save();

            return $supplier;
        });
    }

    /**
     * @param  list<array<string, mixed>>|null  $contacts
     * @param  list<array<string, mixed>>|null  $addresses
     */
    private function replaceChildren(Supplier $supplier, ?array $contacts, ?array $addresses): void
    {
        if ($contacts !== null) {
            if (count(array_filter($contacts, fn (array $contact): bool => (bool) ($contact['is_primary'] ?? false))) > 1) {
                throw new BusinessRuleException('PRIMARY_CONTACT_DUPLICATED', 'Only one contact can be primary.');
            }
            SupplierContact::query()->where('supplier_id', $supplier->id)->delete();
            foreach ($contacts as $contact) {
                $supplier->contacts()->create($contact);
            }
        }

        if ($addresses !== null) {
            foreach (SupplierAddress::TYPES as $type) {
                $defaults = array_filter($addresses, fn (array $address): bool => $address['address_type'] === $type && (bool) ($address['is_default'] ?? false));
                if (count($defaults) > 1) {
                    throw new BusinessRuleException('DEFAULT_ADDRESS_DUPLICATED', "Only one {$type} address can be the default.");
                }
            }
            SupplierAddress::query()->where('supplier_id', $supplier->id)->delete();
            foreach ($addresses as $address) {
                $supplier->addresses()->create($address);
            }
        }
    }
}
