<?php

namespace App\Transactions\Application\Command;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;

final readonly class RecordTransactionCommand
{
    public function __construct(
        private AccountId $accountId,
        private CategoryId $categoryId,
        private UserId $ownerId,
        private Money $amount,
        private ?string $description,
        // Taken from the injectable clock, never from the client; determines the budget period
        private \DateTimeImmutable $occurredAt,
    ){
        if (!$this->amount->isPositive()) {
            throw new \DomainException('Amount should be positive number');
        }
        // Characters, not bytes: matches Assert\Length in the request and VARCHAR(255) in Postgres
        if (is_string($this->description) && mb_strlen($this->description) > 255) {
            throw new \DomainException('Description should be less than 255 characters');
        }
    }

    public function accountId(): AccountId
    {
        return $this->accountId;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function ownerId(): UserId
    {
        return $this->ownerId;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
