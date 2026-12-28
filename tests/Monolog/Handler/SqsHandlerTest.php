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

use Aws\Sqs\SqsClient;
use Monolog\Formatter\LineFormatter;
use Monolog\Test\MonologTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SqsHandlerTest extends MonologTestCase
{
    public static function provideTruncationCases(): iterable
    {
        yield 'split two-byte character' => [1, 'ü', ''];
        yield 'split three-byte character' => [2, '€', ''];
        yield 'split four-byte character' => [3, '🚀', ''];
        yield 'complete character at limit' => [3, '€', '€'];
        yield 'ASCII' => [1, 'a', 'a'];
    }

    #[DataProvider('provideTruncationCases')]
    public function testTruncationPreservesUtf8(int $remaining, string $character, string $expected): void
    {
        if (!class_exists(SqsClient::class)) {
            $this->markTestSkipped('aws/aws-sdk-php not installed');
        }

        $prefix = str_repeat('a', 102400 - $remaining);
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('__call')->with('sendMessage', [[
            'QueueUrl' => 'queue',
            'MessageBody' => $prefix . $expected,
        ]]);
        $handler = new SqsHandler($client, 'queue');
        $handler->setFormatter(new LineFormatter('%message%'));

        $encoding = mb_internal_encoding();
        try {
            mb_internal_encoding('ISO-8859-1');
            $handler->handle($this->getRecord(message: $prefix . $character . str_repeat('b', 262144)));
        } finally {
            mb_internal_encoding($encoding);
        }
    }
}
