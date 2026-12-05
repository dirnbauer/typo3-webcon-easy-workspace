<?php

declare(strict_types=1);

namespace Webconsulting\WebconEasyWorkspace\Tests\Unit\Localization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Localization\Loader\XliffLoader;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Every label file the extension ships is read by TYPO3's own XLIFF loader
 * the way a backend with `requireApprovedLocalizations` (Core's default)
 * reads it: every unit has a target and none is skipped.
 *
 * XLIFF 2.0 keeps a translation's state on `<segment>`; Core's loader reads
 * it there and skips `initial` and `translated` (XliffLoader::parseXliff2()).
 * Until 1.12 the files carried `state="translated"` on `<target>`, where
 * XLIFF 2.0 has no such attribute and Core does not look: the labels were
 * shown by accident of placement, and any tool that moved the state to its
 * proper place would have hidden every German label. The units are
 * `<segment state="final">` now, and this test keeps them so.
 */
final class LabelFilesTest extends UnitTestCase
{
    private const string LANGUAGE_DIRECTORY = __DIR__ . '/../../../Resources/Private/Language';

    /**
     * @return \Generator<string, array{string}>
     */
    public static function labelFiles(): \Generator
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::LANGUAGE_DIRECTORY, \FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'xlf') {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);
        foreach ($paths as $path) {
            yield substr($path, strlen(self::LANGUAGE_DIRECTORY) + 1) => [$path];
        }
    }

    #[Test]
    public function theExtensionShipsItsLabelFiles(): void
    {
        self::assertSame(
            ['Modules/de.easy_workspace.xlf', 'Modules/easy_workspace.xlf', 'de.locallang.xlf', 'locallang.xlf'],
            array_keys(iterator_to_array(self::labelFiles())),
        );
    }

    #[Test]
    #[DataProvider('labelFiles')]
    public function coreReadsEveryUnit(string $path): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['LANG']['requireApprovedLocalizations'] = true;
        $xml = simplexml_load_file($path);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);
        $xml->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:2.0');
        $units = $xml->xpath('//x:unit') ?: [];
        self::assertNotSame([], $units);

        $locale = (string)($xml['trgLang'] ?? 'en');
        $messages = new XliffLoader()->load($path, $locale, 'test')->all('test');

        $skipped = [];
        foreach ($units as $unit) {
            $id = (string)$unit['id'];
            if (!array_key_exists($id, $messages) || trim((string)$messages[$id]) === '') {
                $skipped[] = $id;
            }
        }
        self::assertSame([], $skipped, 'Units Core skips or reads empty in ' . basename($path));
    }

    #[Test]
    #[DataProvider('labelFiles')]
    public function everyUnitIsFinalOnItsSegmentAndHasATarget(string $path): void
    {
        $xml = simplexml_load_file($path);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);
        $xml->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:2.0');

        $wrong = [];
        foreach ($xml->xpath('//x:unit') ?: [] as $unit) {
            $id = (string)$unit['id'];
            $unit->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:2.0');
            foreach ($unit->xpath('x:segment') ?: [] as $segment) {
                $segment->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:2.0');
                $state = (string)($segment['state'] ?? '');
                if (!in_array($state, ['reviewed', 'final'], true)) {
                    $wrong[] = $id . ': segment state "' . $state . '"';
                }
                $target = $segment->xpath('x:target') ?: [];
                if ($target === [] || trim((string)$target[0]) === '') {
                    $wrong[] = $id . ': no target';
                } elseif (isset($target[0]['state'])) {
                    $wrong[] = $id . ': state on <target> (XLIFF 2.0 keeps it on <segment>)';
                }
            }
        }
        self::assertSame([], $wrong, basename($path));
    }
}
