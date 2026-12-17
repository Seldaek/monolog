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

use Monolog\Formatter\ElasticaFormatter;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Formatter\RedactingFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Elastica\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('Elastica')]
class ElasticaHandlerTest extends \Monolog\Test\MonologTestCase
{
    /**
     * @var Client mock
     */
    protected Client $client;

    /**
     * @var array Default handler options
     */
    protected array $options = [
        'index' => 'my_index',
        'type'  => 'doc_type',
    ];

    public function setUp(): void
    {
        // Elastica lib required
        if (!class_exists("Elastica\Client")) {
            $this->markTestSkipped("ruflin/elastica not installed");
        }

        // base mock Elastica Client object
        $this->client = $this->getMockBuilder('Elastica\Client')
            ->onlyMethods(['addDocuments'])
            ->disableOriginalConstructor()
            ->getMock();
    }

    public function tearDown(): void
    {
        parent::tearDown();

        unset($this->client);
    }

    /**
     * @covers Monolog\Handler\ElasticaHandler::write
     * @covers Monolog\Handler\ElasticaHandler::handleBatch
     * @covers Monolog\Handler\ElasticaHandler::bulkSend
     * @covers Monolog\Handler\ElasticaHandler::getDefaultFormatter
     */
    public function testHandle()
    {
        // log message
        $msg = $this->getRecord(Level::Error, 'log', context: ['foo' => 7, 'bar', 'class' => new \stdClass], datetime: new \DateTimeImmutable("@0"));

        // format expected result
        $formatter = new ElasticaFormatter($this->options['index'], $this->options['type']);
        $expected = [$formatter->format($msg)];

        // setup ES client mock
        $this->client->expects($this->any())
            ->method('addDocuments')
            ->with($expected);

        // perform tests
        $handler = new ElasticaHandler($this->client, $this->options);
        $handler->handle($msg);
        $handler->handleBatch([$msg]);
    }

    public function testHandleBatchAppliesLevelAndProcessors()
    {
        $debug = $this->getRecord(Level::Debug, 'debug', datetime: new \DateTimeImmutable("@0"));
        $error = $this->getRecord(Level::Error, 'error', datetime: new \DateTimeImmutable("@0"));

        $formatter = new ElasticaFormatter($this->options['index'], $this->options['type']);
        $expected = [$formatter->format($error->with(extra: ['processed' => true]))];

        $this->client->expects($this->once())
            ->method('addDocuments')
            ->with($expected);

        $handler = new ElasticaHandler($this->client, $this->options, Level::Error);
        $handler->pushProcessor(function (LogRecord $record) {
            $record->extra['processed'] = true;

            return $record;
        });
        $handler->handleBatch([$debug, $error]);
    }

    public function testHandleBatchSendsNothingWhenNoRecordIsHandled()
    {
        $this->client->expects($this->never())->method('addDocuments');

        $handler = new ElasticaHandler($this->client, $this->options, Level::Error);
        $handler->handleBatch([$this->getRecord(Level::Debug)]);
    }

    /**
     * @covers Monolog\Handler\ElasticaHandler::setFormatter
     */
    public function testSetFormatter()
    {
        $handler = new ElasticaHandler($this->client);
        $formatter = new ElasticaFormatter('index_new', 'type_new');
        $handler->setFormatter($formatter);
        $this->assertInstanceOf('Monolog\Formatter\ElasticaFormatter', $handler->getFormatter());
        $this->assertEquals('index_new', $handler->getFormatter()->getIndex());
        $this->assertEquals('type_new', $handler->getFormatter()->getType());
    }

    public function testSetFormatterAcceptsAWrappedElasticaFormatter()
    {
        $handler = new ElasticaHandler($this->client);
        $formatter = new RedactingFormatter(new ElasticaFormatter('index_new', 'type_new'));
        $handler->setFormatter($formatter);

        // the wrapper must be kept, otherwise no redaction would happen
        $this->assertSame($formatter, $handler->getFormatter());
    }

    public function testSetFormatterRejectsAWrappedForeignFormatter()
    {
        $handler = new ElasticaHandler($this->client);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ElasticaHandler is only compatible with ElasticaFormatter');

        $handler->setFormatter(new RedactingFormatter(new NormalizerFormatter()));
    }

    /**
     * @covers                   Monolog\Handler\ElasticaHandler::setFormatter
     */
    public function testSetFormatterInvalid()
    {
        $handler = new ElasticaHandler($this->client);
        $formatter = new NormalizerFormatter();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ElasticaHandler is only compatible with ElasticaFormatter');

        $handler->setFormatter($formatter);
    }

    /**
     * @covers Monolog\Handler\ElasticaHandler::__construct
     * @covers Monolog\Handler\ElasticaHandler::getOptions
     */
    public function testOptions()
    {
        $expected = [
            'index' => $this->options['index'],
            'type' => $this->options['type'],
            'ignore_error' => false,
        ];
        $handler = new ElasticaHandler($this->client, $this->options);
        $this->assertEquals($expected, $handler->getOptions());
    }

    /**
     * @covers       Monolog\Handler\ElasticaHandler::bulkSend
     */
    #[DataProvider('providerTestConnectionErrors')]
    public function testConnectionErrors($ignore, $expectedError)
    {
        // Elastica 8 ignores the legacy host/port options and only honours a
        // `hosts` array, while Elastica 7 is the opposite. Point at an unused
        // port so the connection genuinely fails on either version (otherwise
        // the client silently falls back to localhost:9200 and the test sees a
        // live Elasticsearch in CI).
        $clientOpts = class_exists(\Elastic\Elasticsearch\Client::class)
            ? ['hosts' => ['http://127.0.0.1:1']]
            : ['host' => '127.0.0.1', 'port' => 1];
        $client = new Client($clientOpts);
        $handlerOpts = ['ignore_error' => $ignore];
        $handler = new ElasticaHandler($client, $handlerOpts);

        if ($expectedError) {
            $this->expectException($expectedError[0]);
            $this->expectExceptionMessage($expectedError[1]);
            $handler->handle($this->getRecord());
        } else {
            $this->assertFalse($handler->handle($this->getRecord()));
        }
    }

    public static function providerTestConnectionErrors(): array
    {
        return [
            [false, ['RuntimeException', 'Error sending messages to Elasticsearch']],
            [true, false],
        ];
    }

    /**
     * Integration test using localhost Elastic Search server version 7+
     *
     * @covers Monolog\Handler\ElasticaHandler::__construct
     * @covers Monolog\Handler\ElasticaHandler::handleBatch
     * @covers Monolog\Handler\ElasticaHandler::bulkSend
     * @covers Monolog\Handler\ElasticaHandler::getDefaultFormatter
     */
    public function testHandleIntegrationNewESVersion()
    {
        $msg = $this->getRecord(Level::Error, 'log', context: ['foo' => 7, 'bar', 'class' => new \stdClass], datetime: new \DateTimeImmutable("@0"));

        $clientOpts = ['url' => 'http://elastic:changeme@127.0.0.1:9200'];
        $client = new Client($clientOpts);

        $handler = new ElasticaHandler($client, $this->options);

        // the document stored in Elasticsearch is the normalised record produced
        // by the handler's formatter, so derive the expectation from it
        $expected = $handler->getFormatter()->format($msg)->getData();

        try {
            $handler->handleBatch([$msg]);
        } catch (\RuntimeException $e) {
            $this->markTestSkipped("Cannot connect to Elastic Search server on localhost");
        }

        // check document id from ES server response
        $documentId = $this->getCreatedDocId($client->getLastResponse());
        $this->assertNotEmpty($documentId, 'No elastic document id received');

        // retrieve document source from ES and validate
        $document = $this->getDocSourceFromElastic(
            $client,
            $this->options['index'],
            null,
            $documentId
        );
        $this->assertEquals($expected, $document);

        // remove test index from ES
        $client->getIndex($this->options['index'])->delete();
    }

    /**
     * Return last created document id from ES response
     *
     * @param object $response Elastica\Response (Elastica 7) or Elastic\Elasticsearch\Response\Elasticsearch (Elastica 8)
     */
    protected function getCreatedDocId(object $response): ?string
    {
        // Elastica 7 returns an Elastica\Response (->getData()), Elastica 8 an
        // Elastic\Elasticsearch\Response\Elasticsearch (->asArray()).
        $data = method_exists($response, 'asArray') ? $response->asArray() : $response->getData();

        if (!empty($data['items'][0]['index']['_id'])) {
            return $data['items'][0]['index']['_id'];
        }

        var_dump('Unexpected response: ', $data);

        return null;
    }

    /**
     * Retrieve document source by id from Elasticsearch
     * @param Client  $client Elastica client
     * @param ?string $type
     */
    protected function getDocSourceFromElastic(Client $client, string $index, $type, string $documentId): array
    {
        // Elastica\Client::request() was removed in Elastica 8; the Index API
        // (getDocument()->getData() returns the document _source) works on both
        // Elastica 7 and 8.
        $data = $client->getIndex($index)->getDocument($documentId)->getData();

        return \is_array($data) ? $data : [];
    }
}
