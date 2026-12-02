<?php

declare(strict_types=1);

namespace Deployer\Tests;

use Deployer\Deployer;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;

use function Deployer\get;
use function Deployer\set;
use function Deployer\usesWebrootFormieUploads;

final class FormieUploadsTest extends TestCase
{
    private const string WEBROOT_PROJECT_CONFIG = <<<'YAML'
        fs:
          formieUploads:
            hasUrls: true
            name: 'Formie uploads'
            settings:
              path: '@webroot/formie-uploads'
            type: craft\fs\Local
        YAML;

    private const string STORAGE_PROJECT_CONFIG = <<<'YAML'
        fs:
          formieUploads:
            hasUrls: false
            name: 'Formie uploads'
            settings:
              path: '@storage/formie-uploads'
            type: craft\fs\Local
        YAML;

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/deployer-tasks-formie-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/config/project', 0o777, true);
        touch($this->projectDir . '/craft');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectDir));
    }

    public function testProjectConfigOnWebrootFormieUploadsIsDetected(): void
    {
        self::assertTrue(usesWebrootFormieUploads($this->writeProjectConfig(self::WEBROOT_PROJECT_CONFIG)));
    }

    public function testProjectConfigOnStorageFormieUploadsIsNotDetected(): void
    {
        self::assertFalse(usesWebrootFormieUploads($this->writeProjectConfig(self::STORAGE_PROJECT_CONFIG)));
    }

    public function testMissingProjectConfigIsNotDetected(): void
    {
        self::assertFalse(usesWebrootFormieUploads('/nonexistent/project.yaml'));
    }

    #[RunInSeparateProcess]
    public function testCraftProjectOnWebrootFormieUploadsSharesTheFormieUploadsDir(): void
    {
        $this->writeProjectConfig(self::WEBROOT_PROJECT_CONFIG);

        $sharedDirs = $this->craftSharedDirs();

        self::assertContains('{{lameco_public_dir}}/formie-uploads', $sharedDirs);
        self::assertContains('{{lameco_public_dir}}/uploads', $sharedDirs);
        self::assertContains('translations', $sharedDirs);
    }

    #[RunInSeparateProcess]
    public function testCraftProjectOnStorageFormieUploadsDoesNotShareTheFormieUploadsDir(): void
    {
        $this->writeProjectConfig(self::STORAGE_PROJECT_CONFIG);

        $sharedDirs = $this->craftSharedDirs();

        self::assertNotContains('{{lameco_public_dir}}/formie-uploads', $sharedDirs);
        self::assertContains('{{lameco_public_dir}}/uploads', $sharedDirs);
        self::assertContains('translations', $sharedDirs);
    }

    private function writeProjectConfig(string $content): string
    {
        $path = $this->projectDir . '/config/project/project.yaml';
        file_put_contents($path, $content . "\n");

        return $path;
    }

    /**
     * Loads src/config.php the way a deploy does: from the project root, so project type detection and the
     * default project config path resolve against the fixture project.
     *
     * @return list<string>
     */
    private function craftSharedDirs(): array
    {
        chdir($this->projectDir);
        new Deployer(new Application());
        set('shared_dirs', []);

        require __DIR__ . '/../src/config.php';

        self::assertSame('craftcms', get('lameco_project_type'));

        return array_values(get('shared_dirs'));
    }
}
