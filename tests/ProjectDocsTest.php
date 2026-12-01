<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Документы пакета написаны для проекта, который ставит модуль с Packagist: они не отсылают к внутренней
 * инфраструктуре сопровождающих, а каждая относительная ссылка ведёт на файл, который есть в пакете.
 */
final class ProjectDocsTest extends TestCase
{
    private const string ROOT = __DIR__.'/..';

    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        $files = array_merge(glob(self::ROOT.'/*.md') ?: [], glob(self::ROOT.'/docs/*.md') ?: []);
        sort($files);
        foreach ($files as $file) {
            $relative = substr($file, \strlen(self::ROOT) + 1);
            yield $relative => [$relative];
        }
    }

    #[DataProvider('documents')]
    public function testDocumentDoesNotPointToInternalInfrastructure(string $file): void
    {
        self::assertDoesNotMatchRegularExpression('~стенд|gitlab|/home/~iu', (string) file_get_contents(self::ROOT.'/'.$file), $file);
    }

    #[DataProvider('documents')]
    public function testRelativeLinksLeadToExistingFiles(string $file): void
    {
        preg_match_all('~\]\((?!https?://|mailto:|#)([^)#\s]+)~', (string) file_get_contents(self::ROOT.'/'.$file), $links);
        foreach ($links[1] as $link) {
            self::assertFileExists(\dirname(self::ROOT.'/'.$file).'/'.$link, $file.' → '.$link);
        }
        $this->addToAssertionCount(1);
    }

    public function testPackageHasTheDocumentsAProjectExpects(): void
    {
        foreach (['README.md', 'CHANGELOG.md', 'UPGRADE.md', 'SECURITY.md', 'LICENSE', 'docs/install.md'] as $file) {
            self::assertFileExists(self::ROOT.'/'.$file);
        }
    }
}
