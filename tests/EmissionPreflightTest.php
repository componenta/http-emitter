<?php

declare(strict_types=1);

namespace Componenta\Http\Tests;

use Componenta\Http\Emitter;
use Componenta\Http\EmitterException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

// Each preflight starts with unsent headers, independent of PHPUnit's progress output.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EmissionPreflightTest extends TestCase
{
    public function testRejectsAnUnreadableBodyBeforeEmission(): void
    {
        $body = $this->createStub(StreamInterface::class);
        $body->method('isReadable')->willReturn(false);

        $this->expectException(EmitterException::class);
        $this->expectExceptionMessage('Response body is not readable.');
        (new Emitter())->emit(new Response(200, [], $body));
    }

    public function testRewindFailurePreservesItsCauseBeforeEmission(): void
    {
        $cause = new RuntimeException('Cannot seek');
        $body = $this->createStub(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $body->method('isSeekable')->willReturn(true);
        $body->method('rewind')->willThrowException($cause);

        try {
            (new Emitter())->emit(new Response(200, [], $body));
            self::fail('A failed rewind must prevent emission.');
        } catch (EmitterException $exception) {
            self::assertSame($cause, $exception->getPrevious());
            self::assertFalse(headers_sent());
        }
    }

    public static function invalidMetadata(): iterable
    {
        yield 'status below range' => [99, '1.1', 'OK', [], 'status line'];
        yield 'status above range' => [600, '1.1', 'OK', [], 'status line'];
        yield 'invalid version' => [200, '1.', 'OK', [], 'status line'];
        yield 'invalid reason' => [200, '1.1', "bad\0reason", [], 'status line'];
        yield 'repeated field' => [200, '1.1', 'OK', ['Location' => ['/a', '/b']], 'CGI response fields must not be repeated: Location'];
        yield 'invalid name' => [200, '1.1', 'OK', ['Bad Name' => ['value']], 'field name'];
        yield 'invalid second value' => [200, '1.1', 'OK', ['X-Test' => ['one', "two\0"]], 'field value'];
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsInvalidMetadataFromAPsrResponse(
        int $status,
        string $version,
        string $reason,
        array $headers,
        string $message,
    ): void {
        $body = $this->createStub(StreamInterface::class);
        $body->method('isReadable')->willReturn(true);
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getProtocolVersion')->willReturn($version);
        $response->method('getReasonPhrase')->willReturn($reason);
        $response->method('getBody')->willReturn($body);
        $response->method('getHeaders')->willReturn($headers);
        $response->method('withoutHeader')->willReturnSelf();

        $this->expectException(EmitterException::class);
        $this->expectExceptionMessage($message);
        (new Emitter())->emit($response);
    }
}
