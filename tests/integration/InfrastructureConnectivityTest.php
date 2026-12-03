<?php

declare(strict_types=1);

namespace App\Tests\integration;

use Doctrine\DBAL\Connection;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\Group;
use RdKafka\Conf;
use RdKafka\Producer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Talks to the real MongoDB, PostgreSQL and Kafka configured through environment variables.
 */
#[Group('integration')]
final class InfrastructureConnectivityTest extends KernelTestCase
{
    public function testPostgresAnswersQueries(): void
    {
        $connection = self::getContainer()->get(Connection::class);

        self::assertSame(1, (int) self::retry(static fn () => $connection->fetchOne('SELECT 1')));
    }

    public function testMongoAnswersPing(): void
    {
        $client = self::getContainer()->get(DocumentManager::class)->getClient();

        $reply = self::retry(static fn () => $client->selectDatabase('admin')->command(['ping' => 1])->toArray()[0]);

        self::assertEquals(1, $reply['ok']);
    }

    public function testKafkaReturnsBrokerMetadata(): void
    {
        $conf = new Conf();
        foreach (self::getContainer()->getParameter('kafka.common') as $name => $value) {
            $conf->set($name, (string) $value);
        }
        $producer = new Producer($conf);

        $metadata = self::retry(static fn () => $producer->getMetadata(true, null, 5000));

        self::assertNotEmpty(iterator_to_array($metadata->getBrokers()));
    }

    /**
     * An open port does not mean the service already answers queries, so give it a few more tries.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private static function retry(callable $operation, int $attempts = 10): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $operation();
            } catch (\Throwable $e) {
                if ($attempt >= $attempts) {
                    throw $e;
                }
                sleep(1);
            }
        }
    }
}
