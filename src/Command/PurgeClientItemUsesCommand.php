<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Command;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * Deletes the item uses that the limits of the client API count no more (2.10.0). The API already deletes the old uses of a
 * person who opens an item; this one is for people who stopped. Run it once a day. Registered only when the API is on.
 */
#[AsCommand(
    name: 'nowo:vault:client-api:purge',
    description: 'Delete the item uses older than a day that the client API limits count no more.',
)]
final class PurgeClientItemUsesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly VaultClientTables $tables,
        private readonly ?ClockInterface $clock = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // @igor-ignore - Console command; not executed in FrankenPHP worker HTTP requests.
        $purged = $this->tables->purge($this->entityManager->getConnection(), ($this->clock?->now() ?? new DateTimeImmutable())->getTimestamp());
        $output->writeln(sprintf('Deleted %d old item use(s).', $purged));

        return Command::SUCCESS;
    }
}
