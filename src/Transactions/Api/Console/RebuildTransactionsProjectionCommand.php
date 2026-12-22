<?php

declare(strict_types=1);

namespace App\Transactions\Api\Console;

use App\Transactions\Application\Services\TransactionsProjectionRebuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:transactions:rebuild-projection',
    description: 'Clears transactions_projection and replays all transaction events into it. Stop the application first.',
)]
final class RebuildTransactionsProjectionCommand extends Command
{
    public function __construct(
        private readonly TransactionsProjectionRebuilder $rebuilder,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $replayed = $this->rebuilder->rebuild();
        $output->writeln(sprintf('Replayed %d transaction events into transactions_projection', $replayed));

        return Command::SUCCESS;
    }
}
