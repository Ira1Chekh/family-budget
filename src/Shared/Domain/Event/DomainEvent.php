<?php

declare(strict_types=1);

namespace App\Shared\Domain\Event;

use DateTimeImmutable;

interface DomainEvent
{
    public function occurredAt(): DateTimeImmutable;
    //Совет по occurredAt: передавайте время снаружи (из агрегата или через Symfony\Component\Clock\ClockInterface), а не создавайте new DateTimeImmutable() внутри конструктора события. Тогда в тестах время будет детерминированным.
}
