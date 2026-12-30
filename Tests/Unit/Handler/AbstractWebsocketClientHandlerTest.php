<?php

declare(strict_types=1);

namespace SvenLie\Websocket\Tests\Unit\Handler;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\WebsocketGateway;
use Amp\Websocket\WebsocketClient;
use Amp\Websocket\WebsocketCloseCode;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use SvenLie\Websocket\Context\AudienceContextResolverInterface;
use SvenLie\Websocket\Domain\Audience\AudienceContext;
use SvenLie\Websocket\Handler\AbstractWebsocketClientHandler;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[CoversClass(AbstractWebsocketClientHandler::class)]
class AbstractWebsocketClientHandlerTest extends UnitTestCase
{
    private AbstractWebsocketClientHandler&MockObject $handler;
    private AudienceContextResolverInterface&MockObject $resolver;
    private WebsocketClient&MockObject $client;
    private Request $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = $this->createPartialMock(AbstractWebsocketClientHandler::class, [
            'getIdentifier',
            'buildSnapshot',
            'gateway',
            'getSnapshot',
            'onConnectionRejected',
        ]);
        $this->resolver = $this->createMock(AudienceContextResolverInterface::class);
        $this->handler->injectContextResolver($this->resolver);
        $this->client = $this->createMock(WebsocketClient::class);
        $this->request = new Request(self::createStub(Client::class), 'GET', self::createStub(UriInterface::class));
    }

    #[Test]
    public function retriesOnlyContextResolutionBeforeRegisteringAndSendingOneSnapshot(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::logicalNot(self::stringContains('private details')), []);
        $this->handler->setLogger($logger);
        $context = new AudienceContext(123);
        $this->resolver->expects(self::exactly(2))->method('resolve')
            ->with(self::identicalTo($this->request))
            ->willReturnOnConsecutiveCalls($this->throwException(self::connectionLost()), $context);
        $gateway = $this->createMock(WebsocketGateway::class);
        $gateway->expects(self::once())->method('addClient')->with($this->client);
        $this->handler->method('gateway')->willReturn($gateway);
        $this->handler->expects(self::once())->method('getSnapshot')->with($context)->willReturn(['entries' => []]);
        $this->client->expects(self::once())->method('sendText')->with('{"type":"snapshot","entries":[]}');
        $this->client->expects(self::never())->method('close');
        $this->handler->expects(self::never())->method('onConnectionRejected');

        $this->handler->handleClient($this->client, $this->request, new Response());
    }

    /**
     * @return iterable<string, array{\Throwable, int, string}>
     */
    public static function retryFailures(): iterable
    {
        yield 'connection lost again' => [self::connectionLost(), WebsocketCloseCode::UNEXPECTED_SERVER_ERROR, 'internal server error'];
        yield 'reconnect failed' => [self::connectionFailed(), WebsocketCloseCode::UNEXPECTED_SERVER_ERROR, 'internal server error'];
        yield 'invalid session after reconnect' => [
            new \RuntimeException('private details', 1757500001),
            WebsocketCloseCode::POLICY_VIOLATION,
            'authentication failed',
        ];
    }

    #[Test]
    #[DataProvider('retryFailures')]
    public function rejectsOnceAccordingToTheFinalFailure(\Throwable $failure, int $code, string $reason): void
    {
        $this->resolver->expects(self::exactly(2))->method('resolve')->willReturnOnConsecutiveCalls(
            $this->throwException(self::connectionLost()),
            $this->throwException($failure),
        );
        $this->handler->expects(self::never())->method('gateway');
        $this->handler->expects(self::never())->method('getSnapshot');
        $this->handler->expects(self::once())->method('onConnectionRejected')
            ->with('context.resolve', $failure::class, $failure->getCode());
        $this->client->expects(self::once())->method('close')->with($code, $reason);

        $this->handler->handleClient($this->client, $this->request, new Response());
    }

    /**
     * @return iterable<string, array{string, \Throwable, int, string}>
     */
    public static function failuresWithoutRetry(): iterable
    {
        yield 'unrelated exception with code 4031' => [
            'context.resolve', new \RuntimeException('private details', 4031),
            WebsocketCloseCode::POLICY_VIOLATION, 'authentication failed',
        ];
        yield 'database unavailable' => [
            'context.resolve', self::connectionFailed(),
            WebsocketCloseCode::UNEXPECTED_SERVER_ERROR, 'internal server error',
        ];
        yield 'gateway rejection' => [
            'gateway.addClient', new \LogicException('private details', 42),
            WebsocketCloseCode::POLICY_VIOLATION, 'authentication failed',
        ];
        yield 'connection lost during registration' => [
            'gateway.addClient', self::connectionLost(),
            WebsocketCloseCode::UNEXPECTED_SERVER_ERROR, 'internal server error',
        ];
    }

    #[Test]
    #[DataProvider('failuresWithoutRetry')]
    public function rejectsWithoutRetryAndReportsOnlyMetadata(string $phase, \Throwable $failure, int $code, string $reason): void
    {
        if ($phase === 'context.resolve') {
            $this->resolver->expects(self::once())->method('resolve')->willThrowException($failure);
            $this->handler->expects(self::never())->method('gateway');
        } else {
            $this->resolver->expects(self::once())->method('resolve')->willReturn(new AudienceContext(123));
            $gateway = $this->createMock(WebsocketGateway::class);
            $gateway->expects(self::once())->method('addClient')->with($this->client)->willThrowException($failure);
            $this->handler->method('gateway')->willReturn($gateway);
        }

        $logger = $this->createMock(LoggerInterface::class);
        $level = $code === WebsocketCloseCode::UNEXPECTED_SERVER_ERROR ? 'error' : 'info';
        $logger->expects(self::once())->method($level)->with(self::logicalNot(self::stringContains('private details')), []);
        $this->handler->setLogger($logger);
        $this->handler->expects(self::once())->method('onConnectionRejected')->with($phase, $failure::class, $failure->getCode());
        $this->handler->expects(self::never())->method('getSnapshot');
        $this->client->expects(self::once())->method('close')->with($code, $reason);

        $this->handler->handleClient($this->client, $this->request, new Response());
    }

    private static function connectionLost(): ConnectionLost
    {
        return new ConnectionLost(new class ('private details', 'HY000', 4031) extends AbstractException {}, null);
    }

    private static function connectionFailed(): ConnectionException
    {
        return new ConnectionException(new class ('private details', 'HY000', 2002) extends AbstractException {}, null);
    }
}
