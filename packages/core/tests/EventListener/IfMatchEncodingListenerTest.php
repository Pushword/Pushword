<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Core\EventListener\IfMatchEncodingListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class IfMatchEncodingListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRevisions(): iterable
    {
        yield 'bare revision, brotli' => ['66a3f1b2-br"', '66a3f1b2'];
        yield 'bare revision, gzip' => ['66a3f1b2-gzip"', '66a3f1b2'];
        yield 'bare revision, zstd' => ['66a3f1b2-zstd"', '66a3f1b2'];
        yield 'quoted revision' => ['"12-3-br"', '"12-3"'];
        yield 'untouched bare revision' => ['66a3f1b2', '66a3f1b2'];
        yield 'untouched quoted revision' => ['"12-3"', '"12-3"'];
        yield 'suffix Caddy never writes' => ['66a3f1b2-br', '66a3f1b2-br'];
        yield 'suffix not at the end' => ['66a3f1b2-br"x', '66a3f1b2-br"x'];
        yield 'suffix alone' => ['-br"', '-br"'];
        yield 'empty header' => ['', ''];
    }

    #[DataProvider('provideRevisions')]
    public function testRestoresTheRevisionIssuedByTheApplication(string $received, string $expected): void
    {
        $request = Request::create('/', server: ['HTTP_IF_MATCH' => $received]);

        $this->dispatch($request);

        self::assertSame($expected, $request->headers->get('If-Match'));
    }

    public function testDoesNotAddAMissingHeader(): void
    {
        $request = Request::create('/');

        $this->dispatch($request);

        self::assertFalse($request->headers->has('If-Match'));
    }

    private function dispatch(Request $request): void
    {
        $kernel = self::createStub(HttpKernelInterface::class);
        new IfMatchEncodingListener()(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
