<?php

declare(strict_types=1);

namespace App\Categories\Api\Console;

use App\Categories\Application\Services\CategoryService;
use App\Shared\Domain\ValueObjects\CategoryId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:categories:ensure-uncategorized',
    description: 'Creates the system "Uncategorized" category (legacy budget events are routed to it). Idempotent.',
)]
final class EnsureUncategorizedCategoryCommand extends Command
{
    public function __construct(
        private readonly CategoryService $categoryService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $created = $this->categoryService->ensureUncategorized();

        $output->writeln(sprintf(
            $created ? 'Created "Uncategorized" category %s' : '"Uncategorized" category %s already exists',
            CategoryId::UNCATEGORIZED,
        ));

        return Command::SUCCESS;
    }
}
