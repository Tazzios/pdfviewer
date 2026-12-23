<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Content.pdfviewer
 * @copyright   (C) Tazzios
 * @license     GNU General Public License version 3 or later
 */

namespace Tazzios\Plugin\Content\Pdfviewer\Extension;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Input\Input;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Plugin to embed PDF files into Joomla articles using {pdfviewer ...}
 */
final class Pdfviewer extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
    use DatabaseAwareTrait;

    /**
     * Allowed values for the PDF.js zoom and pagemode hash parameters.
     */
    private const ZOOM_VALUES = ['auto', 'page-actual', 'page-fit', 'page-width', 'page-height'];
    private const PAGEMODE_VALUES = ['none', 'thumbs', 'bookmarks', 'attachments', 'layers'];

    /**
     * Most pages of one pdf that are shown as image at once (the images are in the page itself).
     */
    private const MAX_IMAGE_PAGES = 10;

    /**
     * Load the language file on instantiation.
     *
     * @var boolean
     */
    protected $autoloadLanguage = true;

    /**
     * Counter used to give every popup on a page its own id.
     */
    private static int $instance = 0;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepare' => 'onContentPrepare',
            'onAjaxPdfviewer'  => 'onAjaxPdfviewer',
        ];
    }

    /**
     * Event: onContentPrepare
     */
    public function onContentPrepare(EventInterface $event): void
    {
        // Joomla 5+ ContentPrepareEvent, or a generic event with the old positional arguments
        if (method_exists($event, 'getContext')) {
            $context = $event->getContext();
            $article = $event->getItem();
        } else {
            $context = $event->getArgument('context', $event->getArgument(0));
            $article = $event->getArgument('subject', $event->getArgument(1));
        }

        // Don't process when indexing for smart search
        if ($context === 'com_finder.indexer' || !\is_object($article) || !isset($article->text)) {
            return;
        }

        $article->text = $this->replaceTags((string) $article->text);
    }

    /**
     * Replaces every {pdfviewer ...} tag in the text with the viewer.
     */
    public function replaceTags(string $text): string
    {
        if (strpos($text, 'pdfviewer') === false) {
            return $text;
        }

        preg_match_all('/{\s*pdfviewer\s*(.*?)}/i', $text, $matches, PREG_SET_ORDER);

        if (!$matches) {
            return $text;
        }

        $app   = $this->getApplication();
        $input = $app->getInput();

        foreach ($matches as $match) {
            $output        = '';
            $tagparameters = $this->parseTagParameters($match[1]);

            if ($this->params->get('debug')) {
                $app->enqueueMessage(htmlspecialchars(print_r($tagparameters, true), ENT_QUOTES, 'UTF-8'));
            }

            $output = $this->renderTag($tagparameters, $input);

            // Replace only first occurrence
            $pos = strpos($text, $match[0]);

            if ($pos !== false) {
                $text = substr_replace($text, $output, $pos, \strlen($match[0]));
            }
        }

        return $text;
    }

    /**
     * Returns the html for one tag.
     */
    private function renderTag(array $tagparameters, Input $input): string
    {
        $showpdfpreview = strtolower($tagparameters['showpdfpreview'] ?? 'yes');

        // Check filename is PDF
        if (isset($tagparameters['filename'])) {
            $ext = strtolower(trim(pathinfo($tagparameters['filename'], PATHINFO_EXTENSION), '\'"'));

            if ($ext !== 'pdf') {
                $showpdfpreview = 'no';
            }
        }

        if ($showpdfpreview !== 'yes') {
            return '';
        }

        $viewer   = strtolower($tagparameters['viewer'] ?? $this->params->get('viewer', 'pdfjs'));
        $style    = strtolower($tagparameters['style'] ?? $this->params->get('style', 'embed'));
        $linktext = isset($tagparameters['linktext'])
            ? str_replace('%20', ' ', trim($tagparameters['linktext'], '"'))
            : $this->params->get('linktext');

        $sizeDefault = fn (string $dimension) => match ($style) {
            'embed' => $this->params->get('embed' . $dimension),
            'popup' => $this->params->get('popup' . $dimension),
            default => '',
        };

        $height = $tagparameters['height'] ?? $sizeDefault('height');
        $width  = $tagparameters['width'] ?? $sizeDefault('width');

        // Build file link for jdownloads or direct
        $filelink     = '';
        $jdownloadsid = '';

        if (isset($tagparameters['jdownloadsid'])) {
            if (!file_exists(JPATH_ADMINISTRATOR . '/components/com_jdownloads')) {
                return Text::_('PLG_CONTENT_PDFVIEWER_JDOWNLOADS_NOT_INSTALLED');
            }

            $jdownloadsid = (string) (int) trim($tagparameters['jdownloadsid'], " \t\n\r\0\x0B\"'");
            $filelink     = Uri::base() . 'index.php?option=com_jdownloads&task=download.send&id=' . $jdownloadsid;
        } elseif (isset($tagparameters['file'])) {
            $filelink = static::buildFileLink($tagparameters['file']);
        }

        if ($viewer === 'pdfimage') {
            // A jDownloads id, or the path of a pdf file on this site
            $source = $jdownloadsid !== ''
                ? (int) $jdownloadsid
                : static::localPdfPath((string) ($tagparameters['file'] ?? ''), Uri::root(), Uri::root(true));

            if ($source === '') {
                return Text::_('PLG_CONTENT_PDFVIEWER_IMAGE_NEEDS_JDOWNLOADS');
            }

            $page = $tagparameters['page'] ?? '';

            $imageOptions = [
                'height'      => $tagparameters['height'] ?? '',
                'navposition' => $this->navigationPosition($tagparameters['navposition'] ?? ''),
                'pagenumber'  => $this->pageNumbering($tagparameters['pagenumber'] ?? ''),
            ];

            return $this->createPdfImage($source, $page, $height, $width, $style, $linktext, $imageOptions);
        }

        // pdfjs or default
        $pagereference     = static::buildPageReference($input, $tagparameters);
        $pdfjsviewsettings = static::buildPdfJsSettings($input, $tagparameters, $pagereference);

        return $this->createPdfViewer(
            $filelink,
            $pagereference,
            $pdfjsviewsettings,
            $height,
            $width,
            $style,
            $linktext
        );
    }

    /**
     * Parse and normalize tag parameters from the {pdfviewer ...} tag
     */
    private function parseTagParameters(string $raw): array
    {
        $tagparams = preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $raw);
        $tagparams = strip_tags($tagparams);
        $tagparams = str_replace(' =', '=', $tagparams);
        // A list of pages such as page="1-2,5" contains a comma, which separates the parameters
        $tagparams = preg_replace_callback(
            '/\bpage=(["\']?)([\d,;-]+)\1(?=\s|$)/i',
            static fn (array $m) => 'page=' . str_replace(',', ';', $m[2]),
            $tagparams
        );
        $tagparams = preg_replace('~\s+(?=([^"]*"[^"]*")*[^"]*$)~', ',', $tagparams);
        $tagparams = str_replace(' ', '%20', $tagparams);

        preg_match_all('/([^,= ]+)=([^,= ]+)/', $tagparams, $r);
        $tagparameters = array_combine($r[1], $r[2]);

        return \is_array($tagparameters) ? array_change_key_case($tagparameters, CASE_LOWER) : [];
    }

    private static function buildFileLink(string $file): string
    {
        $file = trim(trim($file), '"\'');
        $file = str_replace('%20', ' ', $file);

        if ($file === '') {
            return '';
        }

        // Absolute or protocol relative URL: leave untouched
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:)?//#i', $file) || strpos($file, 'data:') === 0) {
            return $file;
        }

        $basepath = rtrim(Uri::root(true), '/');

        if (strpos($file, '/') === 0) {
            if ($basepath !== '' && strpos($file, $basepath . '/') !== 0) {
                $file = $basepath . $file;
            }

            return $file;
        }

        return $basepath . '/' . ltrim($file, '/');
    }

    /**
     * Build the #search, #page, etc. part for PDF.js viewer
     *
     * Priority of page, search and nameddest:
     * 1 highlight search, 2 url search, 3 url nameddest, 4 url page,
     * 5 tag search, 6 tag nameddest, 7 tag page
     */
    private static function buildPageReference(Input $input, array $tagparameters): string
    {
        $search        = '';
        $pagereference = '';

        // All values end up in the hash of the viewer url, so they are url encoded here
        // and the complete url is HTML escaped when it is placed in the page.
        if ($input->get('highlight', '', 'BASE64')) {
            $search        = (string) base64_decode($input->get('highlight', '', 'BASE64'));
            $search        = trim(str_replace(['[', ']', '"', ','], ['', '', '', ' '], $search));
            $pagereference = '#search=' . rawurlencode($search);
        } elseif ($input->getString('search')) {
            $search        = $input->getString('search');
            $pagereference = '#search=' . rawurlencode($search);
        } elseif ($input->getString('nameddest')) {
            $pagereference = '#nameddest=' . rawurlencode($input->getString('nameddest'));
        } elseif ($input->getInt('page')) {
            $pagereference = '#page=' . $input->getInt('page');
        } elseif (!empty($tagparameters['search'])) {
            $search        = str_replace('%20', ' ', trim($tagparameters['search'], '"'));
            $pagereference = '#search=' . rawurlencode($search);
        } elseif (!empty($tagparameters['nameddest'])) {
            $nameddest     = str_replace('%20', ' ', trim($tagparameters['nameddest'], " \"'"));
            $pagereference = '#nameddest=' . rawurlencode($nameddest);
        } elseif ((int) ($tagparameters['page'] ?? 0) > 0) {
            $pagereference = '#page=' . (int) $tagparameters['page'];
        }

        if ($search !== '') {
            $phrase = strtolower(trim($input->getString('phrase', $tagparameters['phrase'] ?? '')));

            if (\in_array($phrase, ['true', '1', 'yes'], true)) {
                $pagereference .= '&phrase=true';
            }
        }

        return $pagereference;
    }

    /**
     * Build PDF.js viewer options (zoom, pagemode, etc)
     */
    private static function buildPdfJsSettings(Input $input, array $tagparameters, string $pagereference): string
    {
        $settings = '';

        // Zoom: a keyword or a percentage, optionally followed by a position (150,0,0)
        $zoom = strtolower(trim($input->getString('zoom', $tagparameters['zoom'] ?? '')));

        if (
            $zoom !== ''
            && (\in_array($zoom, self::ZOOM_VALUES, true) || preg_match('/^\d+(\.\d+)?(,-?\d+(\.\d+)?){0,2}$/', $zoom))
        ) {
            $settings .= ($pagereference === '' ? '#zoom=' : '&zoom=') . $zoom;
        }

        // Pagemode
        $pagemode = strtolower(trim($input->getString('pagemode', $tagparameters['pagemode'] ?? '')));

        if (!\in_array($pagemode, self::PAGEMODE_VALUES, true)) {
            $pagemode = 'none';
        }

        $settings .= ($pagereference === '' && $settings === '' ? '#pagemode=' : '&pagemode=') . $pagemode;

        return $settings;
    }

    /**
     * Render the PDF viewer (iframe, popup, new window)
     */
    private function createPdfViewer(
        string $filelink,
        string $pagereference,
        string $pdfjsviewsettings,
        $height,
        $width,
        $style,
        $linktext
    ): string {
        $template = $this->getApplication()->getTemplate();
        $base     = Uri::base();

        // Path to PDF.js viewer (allow template override)
        $overridePath = 'templates/' . $template . '/html/plg_content_pdfviewer/assets/pdfjs/web/viewer.html';
        $viewerPath   = file_exists(JPATH_ROOT . '/' . $overridePath)
            ? $base . $overridePath
            : $base . 'plugins/content/pdfviewer/assets/pdfjs/web/viewer.html';

        $filelink = strtr(rawurlencode($filelink), ['%2F' => '/', '%3A' => ':']);
        $src      = static::escape($viewerPath . '?file=' . $filelink . $pagereference . $pdfjsviewsettings);
        $linktext = static::escape((string) $linktext);

        if ($style === 'embed') {
            $heightStyle = 'height:' . (int) $height . 'px;';
            $widthStyle  = 'width:' . static::cssSize($width) . ';';

            // Viewers outside the screen are loaded when they come near it, every viewer starts a complete pdf.js
            return '<iframe src="' . $src . '" loading="lazy" style="' . $widthStyle . $heightStyle
                . '" frameborder="0"></iframe>';
        }

        if ($style === 'popup') {
            // The viewer is loaded when the popup opens (data-src becomes src, see modal())
            $body = '<iframe width="100%" height="100%" data-src="' . $src . '" title="' . $linktext
                . '" frameborder="0" allowfullscreen></iframe>';

            return $this->modal(
                'pdfModal',
                $linktext,
                $width,
                static::popupHeightStyle('height', $height),
                $body
            );
        }

        if ($style === 'new') {
            return '<a class="pdfviewer_button" target="_blank" href="' . $src . '">' . $linktext . '</a>';
        }

        return '';
    }

    /**
     * Size of a popup: the setting is a maximum, the screen decides when it is smaller. A number is pixels,
     * a percentage is a part of the screen.
     *
     * @param string $unit vw for a width, vh or dvh for a height
     */
    private static function popupSize($value, string $unit, int $screenPercent): string
    {
        $value = trim((string) $value, " \t\n\r\0\x0B\"'");

        if (strtolower($value) === 'auto') {
            $max = '100' . $unit;
        } elseif (preg_match('/^(\d+)%$/', $value, $m)) {
            $max = min(100, (int) $m[1]) . $unit;
        } elseif (ctype_digit($value) && (int) $value > 0) {
            $max = (int) $value . 'px';
        } else {
            $max = '100' . $unit;
        }

        return 'min(' . $max . ',' . $screenPercent . $unit . ')';
    }

    /**
     * Height rule for a popup, with dvh (the visible screen on a phone) for browsers that know it.
     */
    private static function popupHeightStyle(string $property, $height): string
    {
        return $property . ':' . static::popupSize($height, 'vh', 90) . ';'
            . $property . ':' . static::popupSize($height, 'dvh', 90) . ';';
    }

    /**
     * Link that opens a Bootstrap modal with the given body.
     */
    private function modal(
        string $idPrefix,
        string $linktext,
        $width,
        string $contentStyle,
        string $body,
        string $bodyStyle = ''
    ): string {
        $id = $idPrefix . ++self::$instance;

        HTMLHelper::_('bootstrap.modal', '.selector', []);

        // A modal inside the article is positioned against a transformed template wrapper, so it moves
        // to the body, where it is placed on the screen. A viewer in a popup is loaded the first time the
        // popup opens, opening it again does not load it again.
        $this->getApplication()->getDocument()->getWebAssetManager()->addInlineScript(
            'document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(".pdfviewer-modal")'
            . '.forEach(function(m){document.body.appendChild(m);});});'
            . 'document.addEventListener("show.bs.modal",function(e){var f=e.target.querySelector'
            . '&&e.target.querySelector("iframe[data-src]");if(f){f.src=f.getAttribute("data-src");'
            . 'f.removeAttribute("data-src");}});',
            [],
            [],
            []
        );

        return '<a data-bs-toggle="modal" data-bs-target="#' . $id . '">' . $linktext . '</a>
                <div id="' . $id . '" class="modal fade pdfviewer-modal" tabindex="-1" style="top:0;right:0;left:0;width:100%;margin:0;">
                    <div class="modal-dialog" style="max-width:none;width:' . static::popupSize($width, 'vw', 95) . ';">
                        <div class="modal-content" style="' . $contentStyle . '">
                            <div class="modal-header">
                                ' . $linktext . '
                                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="'
                                    . static::escape(Text::_('PLG_CONTENT_PDFVIEWER_CLOSE')) . '"></button>
                            </div>
                            <div class="modal-body" style="' . $bodyStyle . '">
                                ' . $body . '
                            </div>
                        </div>
                    </div>
                </div>';
    }

    /**
     * Escape a value for use inside an HTML attribute or as text.
     */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Turn a width/height value into a safe CSS size: a number becomes pixels,
     * a number with px or % is kept, anything else falls back to 100%.
     */
    private static function cssSize($value): string
    {
        $value = trim((string) $value, " \t\n\r\0\x0B\"'");

        if (is_numeric($value)) {
            return (int) $value . 'px';
        }

        if (preg_match('/^\d+(\.\d+)?(px|%)$/', $value)) {
            return $value;
        }

        return '100%';
    }

    /**
     * Style for an embedded page image. The width is only a maximum and the height follows the
     * page proportions, unless the height is set in the tag: then it is a fixed height and
     * object-fit keeps the image from being stretched.
     *
     * mixed $height empty for automatic height, else the height in pixels
     */
    private static function imageEmbedStyle($width, $height): string
    {
        $height = trim((string) $height, " \t\n\r\0\x0B\"'");
        $css    = 'width:auto;max-width:' . static::cssSize($width) . ';';

        if ((int) $height > 0) {
            return $css . 'height:' . (int) $height . 'px;object-fit:contain;';
        }

        return $css . 'height:auto;';
    }

    /**
     * The file= value of a tag as path below the site root, or '' when it is not a pdf on this site.
     * Links to other sites are not accepted: the server does not download files to make an image.
     */
    private static function localPdfPath(string $file, string $siteUrl, string $basePath): string
    {
        $file = str_replace('%20', ' ', trim(trim($file), '"\''));

        if ($siteUrl !== '' && stripos($file, $siteUrl) === 0) {
            $file = substr($file, \strlen($siteUrl));
        } elseif (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $file)) {
            return '';
        }

        $basePath = rtrim($basePath, '/');

        if ($basePath !== '' && strpos($file, $basePath . '/') === 0) {
            $file = substr($file, \strlen($basePath));
        }

        $file = ltrim($file, '/');

        return static::pdfFileBelow(JPATH_ROOT, $file) !== '' ? $file : '';
    }

    /**
     * Full path of an existing pdf file inside the folder, or ''. Characters that Imagick reads as
     * a page number or wildcard are not accepted.
     */
    private static function pdfFileBelow(string $root, string $relative): string
    {
        if (!preg_match('/^[^\[\]*?\x00]+\.pdf$/i', $relative)) {
            return '';
        }

        $root = realpath($root);
        $file = $root === false ? false : realpath($root . '/' . $relative);

        if ($file === false || strpos($file, $root . \DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
            return '';
        }

        return $file;
    }

    /**
     * Path of a jDownloads file on the server, built from its category tree.
     */
    private function jdownloadsFilePath(int $fileId, bool $checkAccess = false): string
    {
        $uploaddir = ComponentHelper::getParams('com_jdownloads')->get('files_uploaddir');

        // The query builder has no recursive CTE, so the SQL is set as a whole and the id is bound.
        $sql = "WITH RECURSIVE n AS (
                SELECT id, parent_id, concat('/', title, '/') AS path
                FROM #__jdownloads_categories
                WHERE parent_id = 0
                UNION ALL
                SELECT c.id, c.parent_id, concat(n.path, c.title, '/')
                FROM n
                JOIN #__jdownloads_categories c ON c.parent_id = n.id
                WHERE n.path NOT LIKE concat('%/', c.id, '/%')
            )
            SELECT REPLACE(path, '/ROOT', '') AS path, file.url_download AS filename, file.published, file.access
            FROM n
            INNER JOIN #__jdownloads_files AS file ON n.id = file.catid
            WHERE file.id = :fileid";

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->setQuery($sql)
            ->bind(':fileid', $fileId, ParameterType::INTEGER);

        $filelink = '';

        foreach ((array) $db->setQuery($query)->loadAssocList() as $file) {
            $filelink = $uploaddir . $file['path'] . $file['filename'];

            // The image request must not show files the visitor may not see
            if ($checkAccess && !static::mayView($file, $this->getApplication()->getIdentity())) {
                return '';
            }
        }

        return $filelink;
    }

    /**
     * A file may be shown when it is published and its access level is one of the visitor.
     *
     * @param array $file row with published and access
     */
    private static function mayView(array $file, $user): bool
    {
        if ((int) ($file['published'] ?? 0) !== 1 || !\is_object($user)) {
            return false;
        }

        return \in_array((int) ($file['access'] ?? 0), array_map('intval', $user->getAuthorisedViewLevels()), true);
    }

    /**
     * Whole number from a tag parameter, kept between a minimum and a maximum.
     */
    private static function clamp($value, int $min, int $max, int $default): int
    {
        $value = trim((string) $value, " \t\n\r\0\x0B\"'");

        if (!ctype_digit($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    /**
     * Page indexes (counting from 0) from a page list such as "1-2,5": in order, without
     * duplicates and at most MAX_IMAGE_PAGES. Anything invalid falls back to the first page.
     *
     * @return int[]
     */
    private static function parsePageList($value): array
    {
        $value = trim((string) $value, " \t\n\r\0\x0B\"'");
        $pages = [];

        if ($value === '') {
            return [0];
        }

        foreach (preg_split('/[,;]/', $value) as $part) {
            if (preg_match('/^([1-9]\d*)-([1-9]\d*)$/', $part, $m) && (int) $m[2] >= (int) $m[1]) {
                $last = min((int) $m[2], (int) $m[1] + self::MAX_IMAGE_PAGES - 1);

                for ($page = (int) $m[1]; $page <= $last; $page++) {
                    $pages[] = $page - 1;
                }
            } elseif (preg_match('/^[1-9]\d*$/', $part)) {
                $pages[] = (int) $part - 1;
            } else {
                return [0];
            }
        }

        $pages = array_values(array_unique($pages));
        sort($pages);

        return \array_slice($pages, 0, self::MAX_IMAGE_PAGES);
    }

    /**
     * Signature that binds an image request to one file, page and width. Only the plugin can make it
     * (it uses the secret of the site), so a visitor can only ask for what an article contains.
     */
    private function imageToken(int|string $source, int $pageIndex, int $imageWidth): string
    {
        $secret = (string) $this->getApplication()->get('secret');

        // A jDownloads id, or "file:" and the path, so one can not be used as the other
        $key = \is_int($source) ? (string) $source : 'file:' . $source;

        return hash_hmac('sha256', 'pdfimage|' . $key . '|' . $pageIndex . '|' . $imageWidth, $secret);
    }

    private function isValidImageRequest(int|string $source, int $pageIndex, int $imageWidth, string $token): bool
    {
        return (\is_int($source) ? $source > 0 : $source !== '')
            && $pageIndex >= 0 && $pageIndex < 1000
            && $imageWidth >= 100 && $imageWidth <= 2400
            && hash_equals($this->imageToken($source, $pageIndex, $imageWidth), $token);
    }

    private function imageUrl(int|string $source, int $pageIndex, int $imageWidth): string
    {
        return Uri::base() . 'index.php?' . http_build_query([
            'option' => 'com_ajax',
            'plugin' => 'pdfviewer',
            'group'  => 'content',
            'format' => 'raw',
            (\is_int($source) ? 'id' : 'file') => $source,
            'page'   => $pageIndex,
            'width'  => $imageWidth,
            'token'  => $this->imageToken($source, $pageIndex, $imageWidth),
        ], '', '&amp;');
    }

    /**
     * Event: onAjaxPdfviewer. Gives one page of a jDownloads pdf as jpeg, only when the signed
     * token from the article matches, so no other file or page can be asked for.
     */
    public function onAjaxPdfviewer(EventInterface $event): void
    {
        $app   = $this->getApplication();
        $input = $app->getInput();

        $file   = $input->getString('file', '');
        $source = $file !== '' ? $file : $input->getInt('id');
        $page   = $input->getInt('page');
        $width  = $input->getInt('width');
        $token  = $input->getString('token', '');
        $image  = '';

        if ($this->isValidImageRequest($source, $page, $width, $token) && class_exists('Imagick')) {
            $filelink = \is_int($source)
                ? $this->jdownloadsFilePath($source, true)
                : static::pdfFileBelow(JPATH_ROOT, $source);

            if ($filelink !== '') {
                try {
                    $image = static::renderPage($filelink, $page, $width);
                } catch (\Exception $ex) {
                    $image = '';
                }
            }
        }

        if ($image === '') {
            http_response_code(404);
            echo '';
        } else {
            // The url is signed, so the image of a url never changes
            header('Content-Type: image/jpeg');
            header('Cache-Control: public, max-age=86400');
            echo $image;
        }

        $app->close();
    }

    /**
     * Render one page of a PDF as jpeg (requires Imagick)
     *
     * @throws \Exception when the page cannot be converted
     */
    private static function renderPage(string $filelink, int $pageIndex, int $imageWidth): string
    {
        $imgk = new \Imagick();
        $imgk->setResolution(150, 150);
        $imgk->readImage("{$filelink}[{$pageIndex}]");
        $imgk->scaleImage($imageWidth, 0);
        $imgk->setImageFormat('jpeg');
        $imgk->setImageCompressionQuality(75);
        $img = $imgk->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
        $imgk->clear();

        return (string) $img;
    }

    /**
     * Where the previous/next buttons are shown: the tag parameter, else the plugin setting, else top
     */
    private function navigationPosition($tagValue): string
    {
        $allowed = ['top', 'bottom', 'both'];
        $value   = strtolower(trim((string) $tagValue, " \t\n\r\0\x0B\"'"));

        if (\in_array($value, $allowed, true)) {
            return $value;
        }

        $setting = strtolower((string) $this->params->get('navposition', 'top'));

        return \in_array($setting, $allowed, true) ? $setting : 'top';
    }

    /**
     * Which number is shown between the buttons: the tag parameter, else the plugin setting. "count" is the
     * position in the shown pages (Page 2 of 3), "pdfpage" is the page number in the pdf (Page 5)
     */
    private function pageNumbering($tagValue): string
    {
        $value = strtolower(trim((string) $tagValue, " \t\n\r\0\x0B\"'"));

        if ($value !== 'count' && $value !== 'pdfpage') {
            $value = strtolower((string) $this->params->get('pagenumber', 'count'));
        }

        return $value === 'pdfpage' ? 'pdfpage' : 'count';
    }

    /**
     * Pages one at a time with previous/next buttons. The page that is shown stays in place while the next
     * one loads, with a loading indicator on top, so the layout does not jump.
     */
    private static function imageNavigation(
        array $urls,
        string $imgStyle,
        string $position = 'top',
        array $pdfPages = []
    ): string {
        $id = 'pdfimg' . ++self::$instance;

        // With page numbers of the pdf the status is "Page 5", otherwise "Page 2 of 3"
        $status   = $pdfPages !== [] ? 'PLG_CONTENT_PDFVIEWER_PAGE_X' : 'PLG_CONTENT_PDFVIEWER_PAGE_X_OF_Y';
        $controls = static function (string $margin) use ($status) {
            return '<div class="pdfimage_nav_controls" style="text-align:center;' . $margin . '">'
                . '<button type="button" class="btn btn-secondary btn-sm pdfimage_prev">'
                . static::escape(Text::_('PLG_CONTENT_PDFVIEWER_PREVIOUS')) . '</button> '
                . '<span class="pdfimage_status" data-template="'
                . static::escape(Text::_($status)) . '"></span> '
                . '<button type="button" class="btn btn-secondary btn-sm pdfimage_next">'
                . static::escape(Text::_('PLG_CONTENT_PDFVIEWER_NEXT')) . '</button></div>';
        };

        $html = '<div id="' . $id . '" class="pdfimage_navigation">'
            . ($position !== 'bottom' ? $controls('margin-bottom:.5rem;') : '')
            . '<div class="pdfimage_stage" style="position:relative;" aria-busy="false" aria-live="polite">';

        foreach ($urls as $index => $url) {
            $html .= '<img class="pdfimage_page" alt="" ' . ($index === 0 ? 'src="' . $url . '"' : 'hidden')
                . ' data-src="' . $url . '"'
                . (isset($pdfPages[$index]) ? ' data-page="' . ($pdfPages[$index] + 1) . '"' : '')
                . ' style="' . $imgStyle . '">';
        }

        $html .= '<div class="pdfimage_loading" role="status" style="display:none;position:absolute;top:0;right:0;'
            . 'bottom:0;left:0;align-items:center;justify-content:center;gap:.5rem;background:rgba(128,128,128,.25);">'
            . '<style>@keyframes pdfimage-spin{to{transform:rotate(360deg)}}</style>'
            . '<span style="display:inline-block;width:1.5rem;height:1.5rem;border:.2em solid currentColor;'
            . 'border-right-color:transparent;border-radius:50%;animation:pdfimage-spin .75s linear infinite;"></span>'
            . '<span>' . static::escape(Text::_('PLG_CONTENT_PDFVIEWER_LOADING')) . '</span></div></div>'
            . '<div class="pdfimage_error alert alert-danger" role="alert" hidden>'
            . static::escape(Text::_('PLG_CONTENT_PDFVIEWER_PAGE_LOAD_FAILED')) . '</div>'
            . ($position !== 'top' ? $controls('margin-top:.5rem;') : '')
            . '</div>';

        $script = 'var r=document.getElementById("' . $id . '"),p=r.querySelectorAll(".pdfimage_page"),'
            . 's=r.querySelectorAll(".pdfimage_status"),b=r.querySelectorAll(".pdfimage_prev"),'
            . 'n=r.querySelectorAll(".pdfimage_next"),l=r.querySelector(".pdfimage_loading"),'
            . 'e=r.querySelector(".pdfimage_error"),g=r.querySelector(".pdfimage_stage"),c=0,w=false;'
            . 'function ui(){var i,t=s[0].getAttribute("data-template").replace("%d",p[c].getAttribute("data-page")||c+1)'
            . '.replace("%d",p.length);'
            . 'for(i=0;i<p.length;i++){p[i].hidden=i!==c;}'
            . 'for(i=0;i<s.length;i++){s[i].textContent=t;}'
            . 'for(i=0;i<b.length;i++){b[i].disabled=w||c===0;n[i].disabled=w||c===p.length-1;}'
            . 'l.style.display=w?"flex":"none";}'
            . 'function done(i,ok){w=false;g.setAttribute("aria-busy","false");'
            . 'if(ok){c=i;e.hidden=true;}else{p[i].removeAttribute("src");e.hidden=false;}ui();}'
            . 'function go(i){if(w||i<0||i>=p.length){return;}var t=p[i];'
            . 'if(t.getAttribute("src")&&t.complete&&t.naturalWidth){c=i;e.hidden=true;ui();return;}'
            . 'w=true;g.setAttribute("aria-busy","true");e.hidden=true;ui();'
            . 't.onload=function(){t.onload=t.onerror=null;done(i,true);};'
            . 't.onerror=function(){t.onload=t.onerror=null;done(i,false);};'
            . 'if(!t.getAttribute("src")){t.setAttribute("src",t.getAttribute("data-src"));}}'
            . 'for(var i=0;i<b.length;i++){b[i].addEventListener("click",function(){go(c-1);});'
            . 'n[i].addEventListener("click",function(){go(c+1);});}'
            . 'go(0);';

        return $html . '<script>(function(){' . $script . '})();</script>';
    }

    /**
     * Render PDF pages as images (requires Imagick and jDownloads)
     *
     * @param array $options height (only when set in the tag), navposition (top, bottom or both)
     *                       and pagenumber (count or pdfpage)
     */
    private function createPdfImage(
        int|string $source,
        $pagelist,
        $height,
        $width,
        $style,
        $linktext,
        array $options = []
    ): string {
        if (!class_exists('Imagick')) {
            return Text::_('PLG_CONTENT_PDFVIEWER_IMAGE_NEEDS_IMAGICK');
        }

        return $this->pdfImageHtml($source, static::parsePageList($pagelist), $height, $width, $style, $linktext, $options);
    }

    /**
     * Html for the chosen pages. The images themselves are asked for by the browser when they are shown.
     *
     * @param int[] $pages page indexes, counting from 0
     */
    private function pdfImageHtml(
        int|string $source,
        array $pages,
        $height,
        $width,
        $style,
        $linktext,
        array $options = []
    ): string {
        // The image is made as wide as the width (a number is pixels, at most 1240: an A4 page at 150 dpi
        // is not wider). A percentage or auto follows the screen, then the image is large in a popup
        $pixels     = ctype_digit(trim((string) $width, " \t\n\r\0\x0B\"'")) ? (int) $width : 0;
        $imageWidth = static::clamp(
            $pixels > 0 ? ($style === 'popup' ? $pixels - 40 : $pixels) : ($style === 'popup' ? 1240 : 1000),
            400,
            1240,
            1000
        );
        $urls       = array_map(fn ($page) => $this->imageUrl($source, $page, $imageWidth), $pages);

        $imgTag = static function (string $url, string $imgStyle, string $class = '') {
            return '<img src="' . $url . '" alt="" style="' . $imgStyle . '"'
                . ($class !== '' ? ' class="' . $class . '"' : '') . '>';
        };

        // Only filled when the page numbers of the pdf are shown instead of the position
        $pdfPages = ($options['pagenumber'] ?? 'count') === 'pdfpage' ? $pages : [];

        if ($style === 'embed') {
            $imgStyle = static::imageEmbedStyle($width, $options['height'] ?? '');

            if (\count($urls) > 1) {
                return static::imageNavigation($urls, $imgStyle, $options['navposition'] ?? 'top', $pdfPages);
            }

            return $imgTag($urls[0], $imgStyle, 'pdfimage_embed_image');
        }

        $linktext = static::escape((string) $linktext);

        if ($style === 'popup') {
            // The whole page fits in the popup (room for the header, the buttons and the padding), so there is
            // nothing to scroll; the body still scrolls on a very small screen
            $position = $options['navposition'] ?? 'top';
            $room     = \count($urls) > 1 ? ($position === 'both' ? '13rem' : '10rem') : '7rem';
            $imgStyle = 'display:block;max-width:100%;width:auto;height:auto;margin:0 auto;object-fit:contain;'
                . 'max-height:calc(' . static::popupSize($height, 'vh', 90) . ' - ' . $room . ');'
                . 'max-height:calc(' . static::popupSize($height, 'dvh', 90) . ' - ' . $room . ');';
            $body     = \count($urls) > 1
                ? static::imageNavigation($urls, $imgStyle, $position, $pdfPages)
                : $imgTag($urls[0], $imgStyle);

            // The popup is as large as the popup settings and its body scrolls
            return $this->modal(
                'imgModal',
                $linktext,
                $width,
                static::popupHeightStyle('max-height', $height),
                $body,
                'overflow-y:auto;'
            );
        }

        if ($style === 'new') {
            return '<a class="pdfviewer_button" target="_blank" href="' . $urls[0] . '">' . $linktext . '</a>';
        }

        return '';
    }
}
