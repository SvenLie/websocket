<?php

declare(strict_types=1);

namespace SvenLie\Websocket\Tests\Unit\Handler;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\WebsocketGateway;
use Amp\Websocket\WebsocketClient;
use Amp\Websocket\WebsocketCloseCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use SvenLie\Websocket\Context\AudienceContextResolverInterface;
use SvenLie\Websocket\Domain\Audience\AudienceContext;
use SvenLie\Websocket\Handler\AbstractWebsocketClientHandler;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[CoversClass(AbstractWebsocketClientHandler::class)]
class AbstractWebsocketClientHandlerTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['context.resolve'])]
    #[TestWith(['gateway.addClient'])]
    public function reportsOnlyRejectionMetadataAndPreservesTheCloseReason(string $phase): void
    {
        $handler = $this->createPartialMock(AbstractWebsocketClientHandler::class, [
            'getIdentifier',
            'buildSnapshot',
            'gateway',
            'getSnapshot',
            'onConnectionRejected',
        ]);
        $client = $this->createMock(WebsocketClient::class);
        $resolver = $this->createMock(AudienceContextResolverInterface::class);
        $handler->injectContextResolver($resolver);

        if ($phase === 'context.resolve') {
            $failure = new \RuntimeException('private details', 4031);
            $resolver->expects(self::once())->method('resolve')->willThrowException($failure);
            $handler->expects(self::never())->method('gateway');
        } else {
            $failure = new \LogicException('private details', 42);
            $resolver->expects(self::once())->method('resolve')->willReturn(new AudienceContext(123));
            $gateway = $this->createMock(WebsocketGateway::class);
            $gateway->expects(self::once())->method('addClient')->with($client)->willThrowException($failure);
            $handler->method('gateway')->willReturn($gateway);
        }

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::logicalNot(self::stringContains('private details')), []);
        $handler->setLogger($logger);
        $handler->expects(self::once())->method('onConnectionRejected')->with($phase, $failure::class, $failure->getCode());
        $handler->expects(self::never())->method('getSnapshot');
        $client->expects(self::once())->method('close')->with(WebsocketCloseCode::POLICY_VIOLATION, 'authentication failed');

        $request = new Request(self::createStub(Client::class), 'GET', self::createStub(UriInterface::class));
        $handler->handleClient($client, $request, new Response());
    }
}
