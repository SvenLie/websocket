<?php

declare(strict_types=1);

namespace SvenLie\Websocket\Tests\Unit\Command;

use Amp\Redis\Connection\RedisConnection;
use Amp\Redis\Connection\RedisConnectionException;
use Amp\Redis\Connection\RedisConnector;
use Amp\Redis\Protocol\RedisValue;
use Amp\Redis\RedisSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Revolt\EventLoop;
use SvenLie\Websocket\Command\RunWebsocketServerCommand;
use SvenLie\Websocket\Handler\RoutableWebsocketClientHandlerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[CoversClass(RunWebsocketServerCommand::class)]
class RunWebsocketServerCommandTest extends UnitTestCase
{
    #[Test]
    public function dispatchFailureDoesNotStopTheSubscriptionOrReplayTheMessage(): void
    {
        $channel = 'feature.unicast';
        $connection = self::createStub(RedisConnection::class);
        $connection->method('receive')->willReturnOnConsecutiveCalls(
            new RedisValue(['message', $channel, 'private-payload']),
            new RedisValue(['message', $channel, 'next']),
            null,
        );
        // End the subscriber's reconnect loop after both messages.
        $connector = self::createStub(RedisConnector::class);
        $connector->method('connect')->willReturnOnConsecutiveCalls(
            $connection,
            $this->throwException(new RedisConnectionException('Stream ended')),
        );

        $received = [];
        $dispatch = static function (RoutableWebsocketClientHandlerInterface $_, string $payload) use (&$received): void {
            $received[] = $payload;
            if ($payload === 'private-payload') {
                throw new \RuntimeException($payload);
            }
        };
        $output = new BufferedOutput();
        $command = $this->getAccessibleMock(RunWebsocketServerCommand::class, null, callOriginalConstructor: false);
        $command->_call(
            'subscribe',
            $channel,
            self::createStub(RoutableWebsocketClientHandlerInterface::class),
            $dispatch,
            new RedisSubscriber($connector),
            new SymfonyStyle(new ArrayInput([]), $output),
        );
        EventLoop::run();

        self::assertSame(['private-payload', 'next'], $received);
        $log = $output->fetch();
        self::assertStringContainsString($channel, $log);
        self::assertStringContainsString(\RuntimeException::class, $log);
        self::assertStringNotContainsString('private-payload', $log);
        self::assertSame(1, substr_count($log, 'Redis subscription failed'));
    }
}
