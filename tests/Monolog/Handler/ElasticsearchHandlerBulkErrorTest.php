<?php declare(strict_types=1);

/*
 * This file is part of the Monolog package.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Monolog\Handler;

use Elastic\Elasticsearch\Client as Client8;
use Elasticsearch\Client;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers the exception built from a bulk response, so unlike ElasticsearchHandlerTest it does not need a server
 */
#[CoversClass(ElasticsearchHandler::class)]
class ElasticsearchHandlerBulkErrorTest extends \Monolog\Test\MonologTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function dataOpTypes(): array
    {
        return [
            'index' => ['index'],
            'create' => ['create'],
        ];
    }

    #[DataProvider('dataOpTypes')]
    public function testBulkErrorsAreReportedForTheConfiguredOpType(string $opType)
    {
        $class = class_exists(Client8::class) ? Client8::class : Client::class;
        if (!class_exists($class)) {
            $this->markTestSkipped('elasticsearch/elasticsearch not installed');
        }

        $client = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $handler = new class($client, ['op_type' => $opType]) extends ElasticsearchHandler {
            public function exceptionFor(array $responses): \Throwable
            {
                return $this->createExceptionFromResponses($responses);
            }
        };

        $exception = $handler->exceptionFor(['errors' => true, 'items' => [
            [$opType => ['status' => 409, 'error' => ['type' => 'version_conflict_engine_exception', 'reason' => 'document already exists']]],
        ]]);

        $this->assertSame('version_conflict_engine_exception: document already exists', $exception->getMessage());
    }
}
