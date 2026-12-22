<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Api\Console;

use App\CategoryBudgets\Application\Services\CategoryBudgetsProjectionRebuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:category-budgets:rebuild-projection',
    description: 'Clears category_budgets_projection and replays all budget events into it. Stop the application first.',
)]
final class RebuildCategoryBudgetsProjectionCommand extends Command
{
    public function __construct(
        private readonly CategoryBudgetsProjectionRebuilder $rebuilder,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $replayed = $this->rebuilder->rebuild();
        $output->writeln(sprintf('Replayed %d budget events into category_budgets_projection', $replayed));

        return Command::SUCCESS;
    }
}
