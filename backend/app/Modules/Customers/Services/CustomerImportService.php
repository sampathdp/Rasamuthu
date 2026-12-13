<?php

namespace App\Modules\Customers\Services;

use App\Modules\Core\Exceptions\BusinessRuleException;
use App\Modules\Core\Services\SpreadsheetImporter;
use App\Modules\Customers\Models\Customer;

/**
 * Imports customers from spreadsheet rows. A row whose code exists updates that customer
 * (when the caller may update); any other row creates one.
 *
 * Credit terms are never imported: they change only through the credit endpoint. The address
 * and contact columns are used only when a customer is created, so an import never replaces
 * the contacts or addresses of an existing customer.
 */
class CustomerImportService
{
    /** Spreadsheet column => [table, customer column, activity column]. */
    private const REFERENCES = [
        'branch_code' => ['branches', 'branch_id', 'is_active'],
        'category_code' => ['customer_categories', 'customer_category_id', 'is_active'],
        'sales_route_code' => ['sales_routes', 'sales_route_id', 'is_active'],
        'sales_representative_code' => ['sales_representatives', 'default_sales_representative_id', 'status'],
        'price_list_code' => ['price_lists', 'price_list_id', 'is_active'],
        'tax_category_code' => ['tax_categories', 'tax_category_id', 'is_active'],
    ];

    private const FIELDS = ['name', 'business_name', 'business_registration_number', 'vat_registration_number', 'nic_number', 'phone', 'email', 'latitude', 'longitude', 'notes'];

    public function __construct(
        private readonly CustomerService $customers,
        private readonly SpreadsheetImporter $importer,
    ) {}

    /**
     * @param  list<array<array-key, mixed>>  $rows
     * @return array{total: int, created: int, updated: int}
     */
    public function import(array $rows, bool $canUpdate): array
    {
        return $this->importer->run($rows, fn (array $row): string => $this->importRow($row, $canUpdate));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importRow(array $row, bool $canUpdate): string
    {
        $code = isset($row['code']) && trim((string) $row['code']) !== '' ? (string) $row['code'] : null;
        $existing = $code === null ? null : Customer::withTrashed()->where('code', $code)->first();
        if ($existing?->trashed()) {
            throw new BusinessRuleException('RECORD_ARCHIVED', "Customer {$code} is archived and cannot be imported.");
        }
        if ($existing !== null && ! $canUpdate) {
            throw new BusinessRuleException('FORBIDDEN', "Customer {$code} already exists and you may not update customers.");
        }

        $required = $existing === null ? 'required' : 'nullable';
        $references = [];
        foreach (self::REFERENCES as $column => [$table, , $active]) {
            $references[$column] = [$column === 'branch_code' ? $required : 'nullable', $this->importer->codeRule($table, $active)];
        }

        $valid = $this->importer->validate($row, [
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/'],
            'name' => [$required, 'string', 'max:200'],
            'business_name' => ['nullable', 'string', 'max:200'],
            'business_registration_number' => ['nullable', 'string', 'max:50'],
            'vat_registration_number' => ['nullable', 'string', 'max:50'],
            'nic_number' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'address_line1' => ['nullable', 'string', 'max:200'],
            'address_line2' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_mobile' => ['nullable', 'string', 'max:30'],
            ...$references,
        ]);

        $data = [];
        foreach (self::FIELDS as $field) {
            if (($valid[$field] ?? null) !== null) {
                $data[$field] = $valid[$field];
            }
        }
        foreach (self::REFERENCES as $column => [$table, $target]) {
            if (($valid[$column] ?? null) !== null) {
                $data[$target] = $this->importer->idForCode($table, $valid[$column]);
            }
        }

        if ($existing !== null) {
            $this->customers->update($existing, $data);

            return 'updated';
        }

        $data['code'] = $valid['code'] ?? null;
        if (($valid['address_line1'] ?? null) !== null) {
            $data['addresses'] = [[
                'address_type' => 'billing',
                'line1' => $valid['address_line1'],
                'line2' => $valid['address_line2'] ?? null,
                'city' => $valid['city'] ?? null,
                'district' => $valid['district'] ?? null,
                'province' => $valid['province'] ?? null,
                'postal_code' => $valid['postal_code'] ?? null,
                'is_default' => true,
            ]];
        }
        if (($valid['contact_name'] ?? null) !== null) {
            $data['contacts'] = [[
                'name' => $valid['contact_name'],
                'mobile' => $valid['contact_mobile'] ?? null,
                'is_primary' => true,
            ]];
        }
        $this->customers->create($data);

        return 'created';
    }
}
