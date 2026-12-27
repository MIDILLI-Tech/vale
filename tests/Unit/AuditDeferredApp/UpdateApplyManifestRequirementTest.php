<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredApp;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Update\SignatureVerifier;
use ValeApp\Application\Update\UpdateService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;

final class UpdateApplyManifestRequirementTest extends TestCase
{
    private string $root;
    private string $zipPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/vl_update_deferred_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);

        $this->zipPath = $this->root . '/release.zip';
        $zip           = new \ZipArchive();
        self::assertTrue($zip->open($this->zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('version.php', "<?php return '1.1.0';");
        $zip->close();
    }

    protected function tearDown(): void
    {
        @unlink($this->zipPath);
        @rmdir($this->root . '/storage');
        @rmdir($this->root);
    }

    public function testApplyWithoutManifestRefusesToSkipSignatureVerification(): void
    {
        $service = new UpdateService(
            settings: $this->createStub(SettingsRepositoryInterface::class),
            rootDir: $this->root,
            manifestUrl: '',
            signatureVerifier: new SignatureVerifier('', '', true),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Update manifest is missing');

        $service->apply($this->zipPath, null);
    }
}
