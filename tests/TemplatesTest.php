<?php

declare(strict_types=1);

namespace OpenAPITools\Tests\Generator\Templates;

use cebe\openapi\Reader;
use OpenAPITools\Configuration\Gathering;
use OpenAPITools\Configuration\Package;
use OpenAPITools\Gatherer\Gatherer;
use OpenAPITools\Generator\Templates\Templates;
use OpenAPITools\Representation\Namespaced;
use OpenAPITools\Representation\Representation;
use OpenAPITools\TestData\DataSet;
use OpenAPITools\TestData\Provider;
use OpenAPITools\Utils\File;
use OpenAPITools\Utils\Namespace_;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use WyriHaximus\TestUtilities\TestCase;

use function array_column;
use function file;
use function implode;
use function is_string;
use function restore_error_handler;
use function set_error_handler;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function symlink;

use const DIRECTORY_SEPARATOR;

final class TemplatesTest extends TestCase
{
    #[Test]
    #[DataProviderExternal(Provider::class, 'sets')]
    public function generate(DataSet $dataSet): void
    {
        $representation = $this->loadSpec($dataSet->fileName);

        $package = self::package(new Package\Templates(__DIR__ . '/templates', []));

        $namespacedRepresentation = $representation->namespace($package->namespace);
        $generatedFiles           = [...new Templates()->generate($package, $namespacedRepresentation)];
        $files                    = [];
        foreach ($generatedFiles as $generatedFile) {
            $files[$generatedFile->fqcn] = new File(
                $generatedFile->pathPrefix,
                $generatedFile->fqcn,
                is_string($generatedFile->contents) ? $generatedFile->contents : new Standard()->prettyPrint([
                    new Node\Stmt\Declare_([
                        new Node\Stmt\DeclareDeclare('strict_types', new Node\Scalar\LNumber(1)),
                    ]),
                    $generatedFile->contents,
                ]),
                File::DO_NOT_LOAD_ON_WRITE,
            );
        }

//        self::assertSame([], $files);
        self::assertCount(3, $files);

        self::assertArrayHasKey('.editorconfig', $files);
        self::assertArrayHasKey('composer.json', $files);
        self::assertArrayHasKey('README.md', $files);

        self::assertSame($this->readTemplate('.editorconfig'), $files['.editorconfig']->contents);
        self::assertNotSame($this->readTemplate('composer.json'), $files['composer.json']->contents);
        self::assertNotSame($this->readTemplate('README.md'), $files['README.md']->contents);

        self::assertStringContainsString('"name": "api-clients/github"', $files['composer.json']->contents);
        self::assertStringContainsString('"ApiClients\\\\Client\\\\GitHub": "src/"', $files['composer.json']->contents);
        self::assertStringContainsString('"ApiClients\\\\Tests\\\\Client\\\\GitHub": "tests/"', $files['composer.json']->contents);
        self::assertStringContainsString('"etc/phpstan-extension.neon"', $files['composer.json']->contents);

        if ($namespacedRepresentation->client->paths === []) {
            return;
        }

        self::assertStringContainsString('### root', $files['README.md']->contents);
        self::assertStringContainsString('$client->call(\'GET /\');', $files['README.md']->contents);
        self::assertStringContainsString('$client->operations()->()->root(', $files['README.md']->contents);
    }

    #[Test]
    public function generateNothingWithoutTemplates(): void
    {
        self::assertSame([], [...new Templates()->generate(self::package(null), self::representation())]);
    }

    /** @param list<File> $expected */
    #[Test]
    #[DataProvider('provideTemplatesWithVariables')]
    public function generateRendersFileNamesAndContents(Package\Templates $templates, array $expected): void
    {
        self::assertEquals(
            array_column($expected, null, 'fqcn'),
            array_column([...new Templates()->generate(self::package($templates), self::representation())], null, 'fqcn'),
        );
    }

    /** @return iterable<string, array{Package\Templates, list<File>}> */
    public static function provideTemplatesWithVariables(): iterable
    {
        $directory = __DIR__ . DIRECTORY_SEPARATOR . 'templates-with-variables';
        $rendered  = new File('', 'github-client.txt', "api-clients https://api.example.com client\n", File::DO_NOT_LOAD_ON_WRITE);
        $nested    = new File('', 'docs/api-clients/nested.txt', "nested\n", File::DO_NOT_LOAD_ON_WRITE);

        yield 'variables' => [
            new Package\Templates($directory . DIRECTORY_SEPARATOR, ['suffix' => 'client']),
            [$rendered, $nested],
        ];

        yield 'variables cannot override package and representation' => [
            new Package\Templates($directory, ['suffix' => 'client', 'package' => 'package', 'representation' => 'representation']),
            [$rendered, $nested],
        ];

        yield 'missing variables render empty' => [
            new Package\Templates($directory, null),
            [new File('', 'github-.txt', "api-clients https://api.example.com \n", File::DO_NOT_LOAD_ON_WRITE), $nested],
        ];
    }

    #[Test]
    #[DataProvider('provideSymlinkTargets')]
    public function generateNothingFromDirectoriesWithoutFiles(string ...$symlinkTargets): void
    {
        foreach ($symlinkTargets as $index => $symlinkTarget) {
            symlink($symlinkTarget, $this->getTmpDir() . 'link-' . $index);
        }

        self::assertSame([], [...new Templates()->generate(self::package(new Package\Templates($this->getTmpDir(), null)), self::representation())]);
    }

    /** @return iterable<string, list<string>> */
    public static function provideSymlinkTargets(): iterable
    {
        yield 'empty directory' => [];
        yield 'symlink to a directory' => ['.'];
        yield 'dangling symlink' => ['missing'];
        yield 'symlink to a directory and a dangling symlink' => ['.', 'missing'];
    }

    #[Test]
    public function generateSkipsFilesThatCannotBeRead(): void
    {
        $package  = self::package(new Package\Templates(UnreadableFileStreamWrapper::PROTOCOL . '://templates', null));
        $warnings = [];
        stream_wrapper_register(UnreadableFileStreamWrapper::PROTOCOL, UnreadableFileStreamWrapper::class);
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $files = [...new Templates()->generate($package, self::representation())];
        } finally {
            restore_error_handler();
            stream_wrapper_unregister(UnreadableFileStreamWrapper::PROTOCOL);
        }

        self::assertSame([], $files);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Failed to open stream', $warnings[0]);
    }

    /** @phpstan-ignore ergebnis.noParameterWithNullableTypeDeclaration (`Package` accepts `null` templates, which `generate()` must handle) */
    private static function package(Package\Templates|null $templates): Package
    {
        return new Package(
            new Package\Metadata(
                'GitHub',
                'Fully type safe generated GitHub REST API client',
                [],
            ),
            'api-clients',
            'github',
            'git@github.com:php-api-clients/github.git',
            'v0.2.x',
            null,
            $templates,
            new Package\Destination(
                'github',
                'src',
                'tests',
            ),
            new Namespace_(
                'ApiClients\Client\GitHub',
                'ApiClients\Tests\Client\GitHub',
            ),
            new Package\QA(
                phpcs: new Package\QA\Tool(true, null),
                phpstan: new Package\QA\Tool(
                    true,
                    'etc/phpstan-extension.neon',
                ),
                psalm: new Package\QA\Tool(false, null),
            ),
            new Package\State(
                [
                    'composer.json',
                    'composer.lock',
                ],
            ),
            [],
        );
    }

    private static function representation(): Namespaced\Representation
    {
        return new Namespaced\Representation(new Namespaced\Client('https://api.example.com', []), [], []);
    }

    private function readTemplate(string $fileName): string
    {
        $lines = file(__DIR__ . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . $fileName);

        self::assertNotFalse($lines);

        return implode('', $lines);
    }

    private function loadSpec(string $dataSetName): Representation
    {
        return Gatherer::gather(
            Reader::readFromYamlFile($dataSetName),
            new Gathering(
                $dataSetName,
                null,
                new Gathering\Schemas(
                    true,
                    true,
                ),
            ),
        );
    }
}
