<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCli;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use ValeApp\App\Commands\ImportGhostCommand;
use ValeApp\Infrastructure\Auth\PasswordHasher;

#[CoversNothing]
final class GhostImportSsrfAuditTest extends TestCase
{
    /** @var array<int, mixed> */
    private array $serverPipes = [];
    /** @var resource|null */
    private mixed $serverProc    = null;
    private string $serverDir    = '';
    private string $uploadedFile = '';

    protected function tearDown(): void
    {
        if (is_resource($this->serverProc)) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
        }
        if ($this->uploadedFile !== '' && is_file($this->uploadedFile)) {
            @unlink($this->uploadedFile);
        }
        if ($this->serverDir !== '' && is_dir($this->serverDir)) {
            foreach (glob($this->serverDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->serverDir);
        }
    }

    public function testRemoteImageDownloadRefusesPrivateHosts(): void
    {
        $this->serverDir = sys_get_temp_dir() . '/vl_ghost_ssrf_' . bin2hex(random_bytes(6));
        mkdir($this->serverDir, 0775, true);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        file_put_contents($this->serverDir . '/pixel.png', $png);
        file_put_contents($this->serverDir . '/router.php', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/hits.log', ($_SERVER['REQUEST_URI'] ?? '') . "\n", FILE_APPEND);
header('Content-Type: image/png');
readfile(__DIR__ . '/pixel.png');
PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $this->serverProc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->serverDir . '/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $this->serverPipes,
            $this->serverDir,
        );
        self::assertIsResource($this->serverProc);

        $ready = false;
        for ($i = 0; $i < 40; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
            if (is_resource($conn)) {
                fclose($conn);
                $ready = true;
                break;
            }
            usleep(50_000);
        }
        self::assertTrue($ready, 'local test server did not start');

        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $p  = VL_DB_PREFIX;
        $db->executeStatement("CREATE TABLE {$p}users (id INTEGER PRIMARY KEY, email TEXT)");
        $db->executeStatement("CREATE TABLE {$p}roles (id INTEGER PRIMARY KEY, slug TEXT)");
        $db->executeStatement("CREATE TABLE {$p}user_roles (user_id INTEGER, role_id INTEGER)");
        $db->executeStatement("CREATE TABLE {$p}media (id INTEGER PRIMARY KEY, user_id INTEGER, filename TEXT, original_name TEXT, mime_type TEXT, size INTEGER, path TEXT, disk TEXT, created_at TEXT)");
        $db->insert("{$p}users", ['id' => 1, 'email' => 'admin@example.com']);

        $command = new ImportGhostCommand($db, new PasswordHasher());
        $ioProp  = new \ReflectionProperty(ImportGhostCommand::class, 'io');
        $ioProp->setValue($command, new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));

        $suffix             = bin2hex(random_bytes(4));
        $file               = 'ghost/ghost-' . $suffix . '.png';
        $this->uploadedFile = base_path('storage/uploads/' . $file);

        $method = new \ReflectionMethod($command, 'downloadGhostImage');
        $result = $method->invoke($command, 'http://127.0.0.1:' . $port . '/ghost-' . $suffix . '.png');

        self::assertNull($result, 'private-network image URLs must not be downloaded');
        self::assertFileDoesNotExist($this->uploadedFile);
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM {$p}media"));
        $hits = is_file($this->serverDir . '/hits.log') ? (string) file_get_contents($this->serverDir . '/hits.log') : '';
        self::assertSame('', $hits, 'the importer must not contact the private host');
    }
}
