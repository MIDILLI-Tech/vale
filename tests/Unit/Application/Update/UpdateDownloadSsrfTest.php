<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Update;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Update\UpdateService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Http\SafeRemoteFetcher;

final class UpdateDownloadSsrfTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/vl_update_test_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $dir = $this->root . '/storage/cache/update';
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        @rmdir($this->root . '/storage/cache');
        @rmdir($this->root . '/storage');
        @rmdir($this->root);
    }

    /**
     * @param list<array{status: int, location?: ?string, body?: string}> $hops
     * @param list<string>                                                $requested
     */
    private function service(array $hops, array &$requested): UpdateService
    {
        $index   = 0;
        $fetcher = new SafeRemoteFetcher(static function (string $url) use ($hops, &$requested, &$index): array {
            $requested[] = $url;
            $hop         = $hops[$index] ?? end($hops);
            $index++;

            $stream = null;
            if (isset($hop['body'])) {
                $stream = fopen('php://temp', 'w+b');
                fwrite($stream, $hop['body']);
                rewind($stream);
            }

            return [
                'status'   => $hop['status'],
                'location' => $hop['location'] ?? null,
                'headers'  => ['HTTP/1.1 ' . $hop['status']],
                'stream'   => $stream,
            ];
        });

        return new UpdateService(
            settings: $this->createStub(SettingsRepositoryInterface::class),
            rootDir: $this->root,
            manifestUrl: '',
            fetcher: $fetcher,
        );
    }

    private function downloadExpectingFailure(UpdateService $service, string $url): \RuntimeException
    {
        try {
            $service->download($url, str_repeat('a', 64));
        } catch (\RuntimeException $exception) {
            return $exception;
        }

        self::fail('Expected the download of ' . $url . ' to be refused.');
    }

    public function testPrivateHostDownloadUrlIsRefusedBeforeConnecting(): void
    {
        $requested = [];
        $service   = $this->service([['status' => 200, 'body' => 'zip']], $requested);

        $exception = $this->downloadExpectingFailure($service, 'https://127.0.0.1/vale.zip');

        self::assertStringContainsString('Forbidden download URL', $exception->getMessage());
        self::assertSame([], $requested);
    }

    public function testRedirectToMetadataServiceIsRefused(): void
    {
        $requested = [];
        $service   = $this->service([
            ['status' => 302, 'location' => 'https://169.254.169.254/latest/meta-data/'],
        ], $requested);

        $exception = $this->downloadExpectingFailure($service, 'https://93.184.216.34/vale.zip');

        self::assertStringContainsString('Forbidden download URL', $exception->getMessage());
        self::assertSame(['https://93.184.216.34/vale.zip'], $requested);
    }

    public function testRedirectToPlainHttpIsRefused(): void
    {
        $requested = [];
        $service   = $this->service([
            ['status' => 302, 'location' => 'http://93.184.216.34/vale.zip'],
            ['status' => 200, 'body' => 'zip'],
        ], $requested);

        $exception = $this->downloadExpectingFailure($service, 'https://93.184.216.34/vale.zip');

        self::assertStringContainsString('Only HTTPS is allowed', $exception->getMessage());
        self::assertSame([
            'https://93.184.216.34/vale.zip',
            'http://93.184.216.34/vale.zip',
        ], $requested);
    }

    public function testValidDownloadIsStreamedToStagingAndVerified(): void
    {
        $requested = [];
        $payload   = 'zip-payload-' . bin2hex(random_bytes(4));
        $service   = $this->service([['status' => 200, 'body' => $payload]], $requested);

        $path = $service->download('https://93.184.216.34/vale.zip', hash('sha256', $payload));

        self::assertFileExists($path);
        self::assertSame($payload, file_get_contents($path));
        self::assertSame(['https://93.184.216.34/vale.zip'], $requested);
    }
}
