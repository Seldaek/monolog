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

use Monolog\Handler\SyslogUdp\UdpSocket;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @requires extension sockets
 */
class UdpSocketTest extends \Monolog\Test\MonologTestCase
{
    public function testWeDoNotTruncateShortMessages()
    {
        $socket = $this->getMockBuilder('Monolog\Handler\SyslogUdp\UdpSocket')
            ->onlyMethods(['send'])
            ->setConstructorArgs(['lol'])
            ->getMock();

        $socket
            ->method('send')
            ->with("HEADER: The quick brown fox jumps over the lazy dog");

        $socket->write("The quick brown fox jumps over the lazy dog", "HEADER: ");
    }

    public function testLongMessagesAreTruncated()
    {
        $socket = $this->getMockBuilder('Monolog\Handler\SyslogUdp\UdpSocket')
            ->onlyMethods(['send'])
            ->setConstructorArgs(['lol'])
            ->getMock();

        $truncatedString = str_repeat("derp", 16254).'d';

        $socket->expects($this->exactly(1))
            ->method('send')
            ->with("HEADER" . $truncatedString);

        $longString = str_repeat("derp", 20000);

        $socket->write($longString, "HEADER");
    }

    public function testCustomMaxLengthTruncatesEarlier()
    {
        $socket = $this->getMockBuilder('Monolog\Handler\SyslogUdp\UdpSocket')
            ->onlyMethods(['send'])
            ->setConstructorArgs(['lol', 514, 10])
            ->getMock();

        $socket->expects($this->exactly(1))
            ->method('send')
            ->with("HD:abcdefg");

        $socket->write('abcdefghij', 'HD:');
    }

    public function testDefaultMaxLengthIsUsedWhenNotSpecified()
    {
        $socket = $this->getMockBuilder('Monolog\Handler\SyslogUdp\UdpSocket')
            ->onlyMethods(['send'])
            ->setConstructorArgs(['lol'])
            ->getMock();

        $truncatedString = str_repeat("derp", 16254).'d';

        $socket->expects($this->exactly(1))
            ->method('send')
            ->with("HEADER" . $truncatedString);

        $socket->write(str_repeat("derp", 20000), "HEADER");
    }

    #[DataProvider('provideAddresses')]
    public function testSendsToAddress(int $domain, string $ip)
    {
        $server = @socket_create($domain, SOCK_DGRAM, SOL_UDP);
        if (false === $server || !@socket_bind($server, $ip)) {
            $this->markTestSkipped($ip.' is not available');
        }
        socket_set_option($server, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 1, 'usec' => 0]);
        socket_getsockname($server, $address, $port);

        $socket = new UdpSocket($ip, $port);
        $socket->write('foo', 'HEADER: ');
        $socket->close();

        $this->assertSame(11, socket_recv($server, $data, 100, 0));
        $this->assertSame('HEADER: foo', $data);

        socket_close($server);
    }

    public static function provideAddresses(): array
    {
        return [
            'IPv4' => [AF_INET, '127.0.0.1'],
            'IPv6' => [AF_INET6, '::1'],
        ];
    }

    public function testDoubleCloseDoesNotError()
    {
        $socket = new UdpSocket('127.0.0.1', 514);
        $socket->close();
        $socket->close();
    }

    public function testWriteAfterCloseReopened()
    {
        $socket = new UdpSocket('127.0.0.1', 514);
        $socket->close();
        $socket->write('foo', "HEADER");
    }
}
