<?php

namespace App\Transactions\Application\Command;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;

final readonly class RecordTransactionCommand
{
    public function __construct(
        private AccountId $accountId,
        private Money $amount,
        private ?string $reference = null,
    ){
        if (!$this->amount->isPositive()) {
            throw new \DomainException('Amount should be positive number');
        }
        // Characters, not bytes: matches Assert\Length in the request and VARCHAR(255) in Postgres
        if (is_string($this->reference) && mb_strlen($this->reference) > 255) {
            throw new \DomainException('Reference should be less than 255 characters');
        }
    }

    public function accountId(): AccountId
    {
        return $this->accountId;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function reference(): ?string
    {
        return $this->reference;
    }
}
