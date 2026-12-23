<?php

namespace Tazzios\Pdfviewer\Tests\Unit;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\TestApplication;
use Joomla\CMS\TestDatabase;
use Joomla\CMS\Uri\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Joomla\Event\Event;
use Tazzios\Plugin\Content\Pdfviewer\Extension\Pdfviewer;

/**
 * Event like Joomla 5's ContentPrepareEvent.
 */
final class ContentPrepareEvent extends Event
{
    public function getContext(): string
    {
        return $this->getArgument('context');
    }

    public function getItem(): object
    {
        return $this->getArgument('subject');
    }
}

/**
 * Tests for the {pdfviewer ...} content plugin.
 */
final class ContentPluginTest extends TestCase
{
    private const DEFAULT_PARAMS = [
        'viewer'      => 'pdfjs',
        'style'       => 'Embed',
        'linktext'    => 'Download',
        'embedwidth'  => '100%',
        'embedheight' => '800',
        'popupwidth'  => '800',
        'popupheight' => '800',
        'debug'       => '0',
    ];

    protected function setUp(): void
    {
        Factory::$application = new TestApplication();
        Factory::$database    = new TestDatabase();
        Uri::$base            = 'https://example.org/';
        Uri::$rootPath        = '';
        ComponentHelper::$params = [];
    }

    /**
     * Runs the plugin over a piece of article text and returns the result.
     */
    private function render(string $text, array $request = [], array $params = [], string $context = 'com_content.article'): string
    {
        Factory::$application = new TestApplication($request);

        $plugin = new Pdfviewer(['params' => array_merge(self::DEFAULT_PARAMS, $params)]);
        $plugin->setApplication(Factory::$application);
        $plugin->setDatabase(Factory::$database);

        $article = (object) ['text' => $text];
        $event   = new ContentPrepareEvent('onContentPrepare', [
            'context' => $context,
            'subject' => $article,
            'params'  => null,
            'page'    => 0,
        ]);

        $plugin->onContentPrepare($event);

        return $article->text;
    }

    /**
     * Returns the decoded src attribute of the first iframe or the href of the first link.
     */
    private function viewerUrl(string $html): string
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');

        foreach ($doc->getElementsByTagName('iframe') as $iframe) {
            return $iframe->getAttribute('src') ?: $iframe->getAttribute('data-src');
        }

        foreach ($doc->getElementsByTagName('a') as $link) {
            if ($link->hasAttribute('href')) {
                return $link->getAttribute('href');
            }
        }

        $this->fail('No viewer url found in: ' . $html);
    }

    /**
     * Returns every attribute name used on any element, to detect injected event handlers.
     */
    private function attributeNames(string $html): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        $names = [];

        foreach ($doc->getElementsByTagName('*') as $element) {
            foreach ($element->attributes as $attribute) {
                $names[] = strtolower($attribute->name);
            }
        }

        return $names;
    }

    private function assertNoEventHandlers(string $html): void
    {
        $handlers = array_filter($this->attributeNames($html), static fn ($name) => str_starts_with($name, 'on'));
        $this->assertSame([], array_values($handlers), 'Output contains an injected event handler: ' . $html);
        $this->assertStringNotContainsStringIgnoringCase('<script', $html);
    }

    public function testTextWithoutTagIsUntouched(): void
    {
        $text = '<p>Just an article about pdf files.</p>';

        $this->assertSame($text, $this->render($text));
    }

    public function testSmartSearchIndexerIsSkipped(): void
    {
        $text = '<p>{pdfviewer file=/docs/a.pdf}</p>';

        $this->assertSame($text, $this->render($text, [], [], 'com_finder.indexer'));
    }

    public function testEmbedsRelativeFileWithDefaults(): void
    {
        $html = $this->render('<p>{pdfviewer file=/docs/manual.pdf }</p>');

        $this->assertStringContainsString('<iframe', $html);
        $this->assertStringNotContainsString('{pdfviewer', $html);
        $this->assertSame(
            'https://example.org/plugins/content/pdfviewer/assets/pdfjs/web/viewer.html?file=/docs/manual.pdf#pagemode=none',
            $this->viewerUrl($html)
        );
        $this->assertStringContainsString('width:100%;', $html);
        $this->assertStringContainsString('height:800px;', $html);
    }

    public function testRelativeFileGetsSubfolderOfTheSite(): void
    {
        Uri::$rootPath = '/test';

        $html = $this->render('{pdfviewer file=/docs/manual.pdf}');

        $this->assertStringContainsString('?file=/test/docs/manual.pdf', $this->viewerUrl($html));
    }

    public function testAbsoluteUrlIsKept(): void
    {
        $html = $this->render('{pdfviewer file=https://cdn.example.com/a.pdf}');

        $this->assertStringContainsString('?file=https://cdn.example.com/a.pdf', $this->viewerUrl($html));
    }

    public function testFileNameWithSpacesAndBrackets(): void
    {
        $html = $this->render('{pdfviewer file="/docs/my file (1)+2.pdf"}');

        $this->assertStringContainsString('?file=/docs/my%20file%20%281%29%2B2.pdf', $this->viewerUrl($html));
    }

    public function testEveryTagIsReplaced(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf} text { pdfviewer file=/b.pdf }');

        $this->assertSame(2, substr_count($html, '<iframe'));
        $this->assertStringContainsString('file=/a.pdf', $html);
        $this->assertStringContainsString('file=/b.pdf', $html);
    }

    public function testParametersAreCaseInsensitiveAndAllowSpaceBeforeEquals(): void
    {
        $html = $this->render('{pdfviewer FILE =/a.pdf PAGE=3 }');

        $this->assertStringEndsWith('?file=/a.pdf#page=3&pagemode=none', $this->viewerUrl($html));
    }

    public function testNonPdfFilenameShowsNothing(): void
    {
        $this->assertSame('<p></p>', $this->render('<p>{pdfviewer file=/a.docx filename="report.docx"}</p>'));
    }

    public function testShowPdfPreviewNoShowsNothing(): void
    {
        $this->assertSame('', $this->render('{pdfviewer file=/a.pdf showpdfpreview=No}'));
    }

    public function testJdownloadsNotInstalledMessage(): void
    {
        $this->assertSame('jdownloads is not installed', $this->render('{pdfviewer jdownloadsid=4}'));
    }

    #[DataProvider('pageReferenceProvider')]
    public function testPageReferenceFromTag(string $tag, string $expectedEnd): void
    {
        $this->assertStringEndsWith($expectedEnd, $this->viewerUrl($this->render($tag)));
    }

    public static function pageReferenceProvider(): array
    {
        return [
            'page'             => ['{pdfviewer file=/a.pdf page=5}', '#page=5&pagemode=none'],
            'page zero'        => ['{pdfviewer file=/a.pdf page=0}', '#pagemode=none'],
            'search'           => ['{pdfviewer file=/a.pdf search="foo bar"}', '#search=foo%20bar&pagemode=none'],
            'search phrase'    => ['{pdfviewer file=/a.pdf search="foo bar" phrase=true}', '#search=foo%20bar&phrase=true&pagemode=none'],
            'search over page' => ['{pdfviewer file=/a.pdf search=foo page=5}', '#search=foo&pagemode=none'],
            'nameddest'        => ['{pdfviewer file=/a.pdf nameddest=chapter2}', '#nameddest=chapter2&pagemode=none'],
            'zoom'             => ['{pdfviewer file=/a.pdf zoom=page-width}', '#zoom=page-width&pagemode=none'],
            'pagemode'         => ['{pdfviewer file=/a.pdf pagemode=bookmarks}', '#pagemode=bookmarks'],
            'page zoom mode'   => ['{pdfviewer file=/a.pdf page=2 zoom=page-fit pagemode=thumbs}', '#page=2&zoom=page-fit&pagemode=thumbs'],
        ];
    }

    #[DataProvider('urlPriorityProvider')]
    public function testUrlParametersTakePriority(array $request, string $expectedEnd): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf search=tagsearch page=9}', $request);

        $this->assertStringEndsWith($expectedEnd, $this->viewerUrl($html));
    }

    public static function urlPriorityProvider(): array
    {
        return [
            'no url params'     => [[], '#search=tagsearch&pagemode=none'],
            'url page'          => [['page' => '4'], '#page=4&pagemode=none'],
            'url search'        => [['search' => 'hello', 'page' => '4'], '#search=hello&pagemode=none'],
            'url nameddest'     => [['nameddest' => 'intro', 'page' => '4'], '#nameddest=intro&pagemode=none'],
            'smart search wins' => [['highlight' => base64_encode('["alpha","beta"]'), 'search' => 'hello'], '#search=alpha%20beta&pagemode=none'],
            'url phrase'        => [['search' => 'a b', 'phrase' => 'true'], '#search=a%20b&phrase=true&pagemode=none'],
            'url zoom'          => [['zoom' => 'page-height'], '#search=tagsearch&zoom=page-height&pagemode=none'],
        ];
    }

    public function testPopupStyle(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf style=popup linktext="Open the manual"}');

        $this->assertStringContainsString('data-bs-toggle="modal"', $html);
        $this->assertStringContainsString('Open the manual', $html);
        // the settings are maximums, a small screen decides when it is smaller
        $this->assertStringContainsString('width:min(800px,95vw);', $html);
        $this->assertStringContainsString('height:min(800px,90vh);height:min(800px,90dvh);', $html);
        $this->assertDoesNotMatchRegularExpression('/(^|[;"])(width|height):\d+px/', $html);
        $this->assertStringContainsString('viewer.html?file=/a.pdf', $this->viewerUrl($html));
    }

    public function testPopupIdsAreUniqueOnOnePage(): void
    {
        $html = $this->render(str_repeat('{pdfviewer file=/a.pdf style=popup}', 5));

        preg_match_all('/id="(pdfModal[^"]+)"/', $html, $ids);
        $this->assertCount(5, $ids[1]);
        $this->assertCount(5, array_unique($ids[1]));

        preg_match_all('/data-bs-target="#([^"]+)"/', $html, $targets);
        $this->assertSame($ids[1], $targets[1]);
    }

    public function testNewWindowStyle(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf style=new}');

        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('>Download</a>', $html);
    }

    public function testDefaultStyleFromPluginSettings(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf}', [], ['style' => 'New', 'linktext' => 'Bekijk']);

        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('>Bekijk</a>', $html);
    }

    public function testCustomSize(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf width=80% height=500}');

        $this->assertStringContainsString('width:80%;height:500px;', $html);

        $html = $this->render('{pdfviewer file=/a.pdf width=640 height=480}');

        $this->assertStringContainsString('width:640px;height:480px;', $html);
    }

    public function testTemplateOverrideOfViewer(): void
    {
        $dir = JPATH_ROOT . '/templates/cassiopeia/html/plg_content_pdfviewer/assets/pdfjs/web';
        @mkdir($dir, 0777, true);
        touch($dir . '/viewer.html');

        try {
            $html = $this->render('{pdfviewer file=/a.pdf}');
            $this->assertStringStartsWith(
                'https://example.org/templates/cassiopeia/html/plg_content_pdfviewer/assets/pdfjs/web/viewer.html?file=',
                $this->viewerUrl($html)
            );
        } finally {
            unlink($dir . '/viewer.html');
        }
    }

    public function testPdfImageNeedsJdownloads(): void
    {
        $this->assertSame(
            'The pdfimage viewer needs jdownloadsid= or file= with a PDF file on this site.',
            $this->render('{pdfviewer file=/a.pdf viewer=pdfimage}')
        );
    }

    // ---------------------------------------------------------------------
    // Security: visitors control the url parameters, so nothing from the
    // request may break out of the HTML attribute it is placed in.
    // ---------------------------------------------------------------------

    #[DataProvider('maliciousRequestProvider')]
    public function testUrlParametersCannotInjectHtml(array $request): void
    {
        foreach (['embed', 'popup', 'new'] as $style) {
            $html = $this->render('{pdfviewer file=/a.pdf style=' . $style . '}', $request);

            $this->assertNoEventHandlers($html);
            $this->assertStringContainsString('viewer.html?file=/a.pdf', $this->viewerUrl($html));
        }
    }

    public static function maliciousRequestProvider(): array
    {
        $payload = '" onload="alert(1)" x="';

        return [
            'search'    => [['search' => $payload]],
            'nameddest' => [['nameddest' => $payload]],
            'zoom'      => [['zoom' => $payload]],
            'pagemode'  => [['pagemode' => $payload]],
            'phrase'    => [['search' => 'a', 'phrase' => $payload]],
            'highlight' => [['highlight' => base64_encode('["' . $payload . '"]')]],
            'highlight raw' => [['highlight' => base64_encode('x" onmouseover="alert(1)')]],
        ];
    }

    public function testUnknownZoomAndPagemodeFromUrlAreIgnored(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf}', ['zoom' => 'bogus', 'pagemode' => 'bogus']);

        $this->assertStringEndsWith('?file=/a.pdf#pagemode=none', $this->viewerUrl($html));
    }

    public function testNumericZoomIsAllowed(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf}', ['zoom' => '150']);

        $this->assertStringEndsWith('#zoom=150&pagemode=none', $this->viewerUrl($html));
    }

    public function testLinktextAndSizeFromTagAreEscaped(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf style=popup linktext="a&quot;b" width="1px;background:url(x)"}');

        $this->assertNoEventHandlers($html);
        $this->assertStringNotContainsString('background:url', $html);
    }

    public function testJdownloadsIdIsCastToInteger(): void
    {
        @mkdir(JPATH_ADMINISTRATOR . '/components/com_jdownloads', 0777, true);

        try {
            $html = $this->render('{pdfviewer jdownloadsid="4 OR 1"}');
            $this->assertStringContainsString(
                'file=https://example.org/index.php%3Foption%3Dcom_jdownloads%26task%3Ddownload.send%26id%3D4#',
                $this->viewerUrl($html)
            );
        } finally {
            rmdir(JPATH_ADMINISTRATOR . '/components/com_jdownloads');
        }
    }

    private function plugin(): Pdfviewer
    {
        Factory::$application         = new TestApplication();
        Factory::$application->config['secret'] = 'test-secret';

        $plugin = new Pdfviewer(['params' => self::DEFAULT_PARAMS]);
        $plugin->setApplication(Factory::$application);
        $plugin->setDatabase(Factory::$database);

        return $plugin;
    }

    private function call(Pdfviewer $plugin, string $method, ...$args)
    {
        return (new \ReflectionMethod(Pdfviewer::class, $method))->invoke($plugin, ...$args);
    }

    public function testPdfImageNeedsImagick(): void
    {
        if (extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is installed; this test covers the missing extension path.');
        }

        @mkdir(JPATH_ADMINISTRATOR . '/components/com_jdownloads', 0777, true);

        try {
            $this->assertSame(
                'The pdfimage viewer needs the PHP Imagick extension',
                $this->render('{pdfviewer jdownloadsid=4 viewer=pdfimage}')
            );
        } finally {
            rmdir(JPATH_ADMINISTRATOR . '/components/com_jdownloads');
        }
    }

    public function testPdfImageQueryUsesIntegerId(): void
    {
        $this->call($this->plugin(), 'jdownloadsFilePath', 4);

        $sql = implode("\n", Factory::$database->queries);
        $this->assertStringContainsString('file.id = :fileid', $sql);
        $this->assertStringContainsString('BIND :fileid, 4', $sql);
    }

    public function testImageTokenAcceptsOnlyTheSignedRequest(): void
    {
        $plugin = $this->plugin();
        $token  = $this->call($plugin, 'imageToken', 4, 1, 1000);

        $this->assertTrue($this->call($plugin, 'isValidImageRequest', 4, 1, 1000, $token));

        // another file, page or width, or a made up token
        $this->assertFalse($this->call($plugin, 'isValidImageRequest', 5, 1, 1000, $token));
        $this->assertFalse($this->call($plugin, 'isValidImageRequest', 4, 2, 1000, $token));
        $this->assertFalse($this->call($plugin, 'isValidImageRequest', 4, 1, 2000, $token));
        $this->assertFalse($this->call($plugin, 'isValidImageRequest', 4, 1, 1000, ''));
        $this->assertFalse($this->call($plugin, 'isValidImageRequest', 4, 1, 1000, str_repeat('a', 64)));
    }

    public function testImageTokenDependsOnTheSiteSecret(): void
    {
        $plugin = $this->plugin();
        $token  = $this->call($plugin, 'imageToken', 4, 1, 1000);

        Factory::$application->config['secret'] = 'another-secret';

        $this->assertFalse($this->call($plugin, 'isValidImageRequest', 4, 1, 1000, $token));
    }

    public function testImageRequestOutsideTheLimitsIsRefused(): void
    {
        $plugin = $this->plugin();

        foreach ([[0, 1, 1000], [4, -1, 1000], [4, 1000, 1000], [4, 1, 50], [4, 1, 5000]] as [$id, $page, $width]) {
            $token = $this->call($plugin, 'imageToken', $id, $page, $width);

            $this->assertFalse($this->call($plugin, 'isValidImageRequest', $id, $page, $width, $token));
        }
    }

    public function testFileMustBePublishedAndVisibleToTheVisitor(): void
    {
        $user = new class () {
            public function getAuthorisedViewLevels(): array
            {
                return [1, 2];
            }
        };

        $this->assertTrue($this->call($this->plugin(), 'mayView', ['published' => 1, 'access' => 1], $user));
        $this->assertFalse($this->call($this->plugin(), 'mayView', ['published' => 0, 'access' => 1], $user));
        $this->assertFalse($this->call($this->plugin(), 'mayView', ['published' => 1, 'access' => 3], $user));
        $this->assertFalse($this->call($this->plugin(), 'mayView', ['published' => 1, 'access' => 1], null));
    }

    public function testPdfImageHtmlHasSignedUrlsAndLoadsOnlyTheFirstPage(): void
    {
        $html = $this->call($this->plugin(), 'pdfImageHtml', 4, [0, 1, 4], '800', '100%', 'embed', '', []);

        $this->assertSame(1, substr_count($html, ' src="https://example.org/index.php?option=com_ajax'));
        $this->assertSame(3, substr_count($html, ' data-src="'));
        $this->assertSame(2, substr_count($html, ' hidden data-src="'));
        $this->assertStringContainsString('plugin=pdfviewer&amp;group=content', $html);
        $this->assertStringContainsString('page=4&amp;width=1000&amp;token=', $html);
        $this->assertStringNotContainsString('base64', $html);
        $this->assertStringContainsString('Page %d of %d', $html);
    }

    public function testSinglePageHasNoNavigation(): void
    {
        $html = $this->call($this->plugin(), 'pdfImageHtml', 4, [2], '800', '100%', 'embed', '', []);

        $this->assertStringNotContainsString('pdfimage_prev', $html);
        $this->assertStringContainsString('page=2&amp;width=', $html);
    }

    #[DataProvider('imageEmbedSizes')]
    public function testPdfImageEmbedKeepsAspectRatio(string $width, string $height, string $maxWidth, string $heightPx): void
    {
        $method = new \ReflectionMethod(Pdfviewer::class, 'imageEmbedStyle');
        $style  = $method->invoke(null, $width, $height);

        // The width is only a maximum, so a fixed height can not stretch the image.
        $this->assertStringContainsString('width:auto;', $style);
        $this->assertStringContainsString('max-width:' . $maxWidth . ';', $style);
        $this->assertStringContainsString('height:' . $heightPx . ';', $style);
        $this->assertStringContainsString('object-fit:contain;', $style);
        $this->assertDoesNotMatchRegularExpression('/(^|;)width:(?!auto)/', $style);
    }

    public static function imageEmbedSizes(): array
    {
        return [
            'default 100%'  => ['100%', '800', '100%', '800px'],
            'pixels'        => ['600', '600', '600px', '600px'],
            'invalid width' => ['1px;background:url(x)', '500', '100%', '500px'],
        ];
    }

    #[DataProvider('clampValues')]
    public function testImageNumberParametersAreClamped($value, int $expected): void
    {
        $method = new \ReflectionMethod(Pdfviewer::class, 'clamp');

        $this->assertSame($expected, $method->invoke(null, $value, 72, 300, 150));
    }

    public static function clampValues(): array
    {
        return [
            'missing'   => [null, 150],
            'text'      => ['abc', 150],
            'negative'  => ['-5', 150],
            'too small' => ['10', 72],
            'too large' => ['9999', 300],
            'in range'  => ['200', 200],
            'quoted'    => ['"200"', 200],
        ];
    }

    public function testPdfImageEmbedHasAutoHeightUnlessSetInTheTag(): void
    {
        $method = new \ReflectionMethod(Pdfviewer::class, 'imageEmbedStyle');

        foreach (['', '0', 'abc'] as $height) {
            $style = $method->invoke(null, '100%', $height);

            $this->assertStringContainsString('height:auto;', $style);
            $this->assertStringContainsString('max-width:100%;', $style);
            $this->assertStringNotContainsString('object-fit', $style);
        }

        $this->assertStringContainsString('height:500px;object-fit:contain;', $method->invoke(null, '100%', '500'));
    }

    #[DataProvider('pageLists')]
    public function testPdfImagePageList(string $value, array $expected): void
    {
        $method = new \ReflectionMethod(Pdfviewer::class, 'parsePageList');

        $this->assertSame($expected, $method->invoke(null, $value));
    }

    public static function pageLists(): array
    {
        return [
            'empty'            => ['', [0]],
            'single page'      => ['3', [2]],
            'range and page'   => ['1-2,5', [0, 1, 4]],
            'semicolon'        => ['1-2;5', [0, 1, 4]],
            'quoted'           => ['"2,4"', [1, 3]],
            'sorted'           => ['5,1', [0, 4]],
            'no duplicates'    => ['1-3,2,3', [0, 1, 2]],
            'invalid text'     => ['abc', [0]],
            'invalid range'    => ['5-2', [0]],
            'zero'             => ['0', [0]],
            'partly invalid'   => ['1,x', [0]],
            'at most 10 pages' => ['1-50', [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]],
        ];
    }

    public function testPageListWithCommaIsNotSplitIntoParameters(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf page="3,5" zoom=page-fit}');

        $this->assertStringContainsString('#page=3', $this->viewerUrl($html));
    }

    #[DataProvider('popupSizes')]
    public function testPopupSizeIsAMaximumForTheScreen(string $value, string $unit, int $percent, string $expected): void
    {
        $method = new \ReflectionMethod(Pdfviewer::class, 'popupSize');

        $this->assertSame($expected, $method->invoke(null, $value, $unit, $percent));
    }

    public static function popupSizes(): array
    {
        return [
            'pixels width'   => ['1000', 'vw', 95, 'min(1000px,95vw)'],
            'pixels height'  => ['800', 'vh', 90, 'min(800px,90vh)'],
            'dvh'            => ['800', 'dvh', 90, 'min(800px,90dvh)'],
            'percent width'  => ['70%', 'vw', 95, 'min(70vw,95vw)'],
            'percent height' => ['60%', 'vh', 90, 'min(60vh,90vh)'],
            'over 100%'      => ['300%', 'vw', 95, 'min(100vw,95vw)'],
            'invalid'        => ['1px;background:url(x)', 'vw', 95, 'min(100vw,95vw)'],
            'empty'          => ['', 'vh', 90, 'min(100vh,90vh)'],
            'auto'           => ['auto', 'vw', 95, 'min(100vw,95vw)'],
            'full screen'    => ['100%', 'vh', 90, 'min(100vh,90vh)'],
        ];
    }

    public function testImagePopupFitsTheModalAndScrolls(): void
    {
        $html = $this->call($this->plugin(), 'pdfImageHtml', 4, [0], '800', '1000', 'popup', 'Open', []);

        $this->assertStringContainsString('width:min(1000px,95vw);', $html);
        $this->assertStringContainsString('max-height:min(800px,90vh);max-height:min(800px,90dvh);', $html);
        $this->assertStringContainsString('overflow-y:auto;', $html);
        $this->assertStringContainsString('max-width:100%;width:auto;height:auto;', $html);
        // the whole page fits in the popup: the height of the popup minus the header and the padding
        $this->assertStringContainsString('max-height:calc(min(800px,90vh) - 7rem);max-height:calc(min(800px,90dvh) - 7rem);', $html);
        $this->assertStringContainsString('object-fit:contain;', $html);
    }

    public function testPopupMovesToTheBodyToStayInsideTheScreen(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf style=popup}');

        $this->assertStringContainsString('class="modal fade pdfviewer-modal"', $html);
        // old Bootstrap 2 rules of some templates (div.modal.fade {top:-100px}) must not move it
        $this->assertStringContainsString('style="top:0;right:0;left:0;width:100%;margin:0;"', $html);
        $this->assertStringContainsString('document.body.appendChild', implode('', Factory::$application->document->scripts['inline']));
    }

    public function testEmbeddedViewerIsLoadedLazily(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf}');

        $this->assertStringContainsString('<iframe src="', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
    }

    public function testPopupViewerIsLoadedWhenThePopupOpens(): void
    {
        $html = $this->render('{pdfviewer file=/a.pdf style=popup linktext="Open the manual"}');

        // closed popup: no src yet, the address waits in data-src, the title stays for screen readers
        $this->assertDoesNotMatchRegularExpression('/<iframe[^>]* src=/', $html);
        $this->assertMatchesRegularExpression('/<iframe[^>]* data-src="[^"]*viewer\.html\?file=\/a\.pdf/', $html);
        $this->assertStringContainsString('title="Open the manual"', $html);
        $this->assertStringNotContainsString('<script', $html);

        $script = implode('', Factory::$application->document->scripts['inline']);
        $this->assertStringContainsString('show.bs.modal', $script);
        $this->assertStringContainsString('removeAttribute("data-src")', $script);
    }

    /**
     * @dataProvider imageWidthProvider
     */
    public function testImageWidthFollowsTheWidth(string $width, string $style, int $expected): void
    {
        $html = $this->call($this->plugin(), 'pdfImageHtml', 4, [0], '800', $width, $style, 'text', []);

        $this->assertStringContainsString('width=' . $expected . '&amp;token=', $html);
    }

    public static function imageWidthProvider(): array
    {
        return [
            'embed pixels'        => ['600', 'embed', 600],
            'embed small'         => ['200', 'embed', 400],
            'embed large'         => ['3000', 'embed', 1240],
            'embed percentage'    => ['100%', 'embed', 1000],
            'embed auto'          => ['auto', 'embed', 1000],
            'popup pixels'        => ['800', 'popup', 760],
            'popup large'         => ['2000', 'popup', 1240],
            'popup small'         => ['300', 'popup', 400],
            'popup percentage'    => ['100%', 'popup', 1240],
        ];
    }

    private function navigationOrder(string $html): array
    {
        $order = [];

        foreach (['pdfimage_prev' => 'class="btn btn-secondary btn-sm pdfimage_prev"', 'pdfimage_page' => 'class="pdfimage_page"'] as $name => $needle) {
            $offset = 0;

            while (($pos = strpos($html, $needle, $offset)) !== false) {
                $order[$pos] = $name;
                $offset      = $pos + 1;
            }
        }

        ksort($order);

        return array_values($order);
    }

    /**
     * @dataProvider navigationPositionProvider
     */
    public function testNavigationButtonsPosition(string $setting, string $tag, array $expected): void
    {
        $plugin = new Pdfviewer(['params' => self::DEFAULT_PARAMS + ['navposition' => $setting]]);
        $plugin->setApplication(Factory::$application = new TestApplication());
        $plugin->setDatabase(Factory::$database);
        Factory::$application->config['secret'] = 'test-secret';

        $position = $this->call($plugin, 'navigationPosition', $tag);
        $html     = $this->call($plugin, 'pdfImageHtml', 4, [0, 1], '800', '100%', 'embed', '', ['navposition' => $position]);

        $this->assertSame($expected, $this->navigationOrder($html));
    }

    public static function navigationPositionProvider(): array
    {
        return [
            'default top'               => ['top', '', ['pdfimage_prev', 'pdfimage_page', 'pdfimage_page']],
            'setting bottom'            => ['bottom', '', ['pdfimage_page', 'pdfimage_page', 'pdfimage_prev']],
            'setting both'              => ['both', '', ['pdfimage_prev', 'pdfimage_page', 'pdfimage_page', 'pdfimage_prev']],
            'tag overrules the setting' => ['top', 'bottom', ['pdfimage_page', 'pdfimage_page', 'pdfimage_prev']],
            'invalid tag uses setting'  => ['bottom', 'sideways', ['pdfimage_page', 'pdfimage_page', 'pdfimage_prev']],
            'invalid setting is top'    => ['x', '', ['pdfimage_prev', 'pdfimage_page', 'pdfimage_page']],
        ];
    }

    public function testNavigationHasLoadingIndicatorAndErrorMessage(): void
    {
        $html = $this->call($this->plugin(), 'pdfImageHtml', 4, [0, 1], '800', '100%', 'embed', '', []);

        $this->assertStringContainsString('class="pdfimage_loading" role="status"', $html);
        $this->assertStringContainsString('aria-busy="false"', $html);
        $this->assertStringContainsString('Loading…', $html);
        $this->assertStringContainsString('class="pdfimage_error alert alert-danger" role="alert" hidden', $html);
        $this->assertStringContainsString('The page could not be loaded.', $html);
        $this->assertStringContainsString('t.onerror', $html);
    }
}
