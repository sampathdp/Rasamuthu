<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\AccountMappingKey;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Core\Exceptions\BusinessRuleException;

/**
 * Resolves logical posting accounts (AccountMappingKey) to configured GL account ids.
 */
class AccountResolver
{
    /** @var array<string, int> */
    private array $resolved = [];

    public function idFor(AccountMappingKey $key): int
    {
        if (isset($this->resolved[$key->value])) {
            return $this->resolved[$key->value];
        }

        $accountId = AccountMapping::query()->where('mapping_key', $key->value)->value('account_id');
        if ($accountId === null) {
            throw new BusinessRuleException('ACCOUNT_MAPPING_MISSING', "No GL account is mapped to [{$key->value}]. Configure account mappings first.");
        }

        return $this->resolved[$key->value] = (int) $accountId;
    }

    public function forget(): void
    {
        $this->resolved = [];
    }
}
