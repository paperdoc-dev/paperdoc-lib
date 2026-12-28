<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Support;

use Paperdoc\Support\Ole2\Ole2Writer;
use Paperdoc\Support\ThumbnailGenerator;
use Paperdoc\Tests\Support\StubsThumbnailConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * How LibreOffice is started: on files written by strangers, which may
 * point it at the network or at a more permissive import filter.
 */
class ThumbnailGeneratorLibreOfficeTest extends TestCase
{
    use StubsThumbnailConverters;

    /** Keeps the settings and the document it is given and "converts" to converted.pdf. */
    private const LIBREOFFICE = <<<'SH'
        for document; do :; done
        cp "$document" "$DIR/opened"
        while [ $# -gt 0 ]; do
            case "$1" in
                --outdir) out=$2; shift;;
                -env:UserInstallation=file://*) profile=${1#-env:UserInstallation=file://};;
            esac
            shift
        done
        profile=$(printf '%s' "$profile" | sed 's/%20/ /g')
        ls -ld "$profile" | cut -c1-10 > "$DIR/profile-mode"
        cp "$profile/user/registrymodifications.xcu" "$DIR/settings.xcu"
        cp "$DIR/converted.pdf" "$out/document.pdf"
        SH;

    protected function setUp(): void
    {
        file_put_contents(
            $this->dir . '/converted.pdf',
            $this->pdf('BT /F1 12 Tf (What LibreOffice made of the document) Tj ET'),
        );
    }

    /** @return array<string, array{string, string}> */
    public static function filters(): array
    {
        return [
            'doc' => ['doc', 'MS Word 97'],
            'docx' => ['docx', 'MS Word 2007 XML'],
            'xls' => ['xls', 'MS Excel 97'],
            'xlsx' => ['xlsx', 'Calc MS Excel 2007 XML'],
            'ppt' => ['ppt', 'MS PowerPoint 97'],
            'pptx' => ['pptx', 'Impress MS PowerPoint 2007 XML'],
            'odt' => ['odt', 'writer8'],
            'ods' => ['ods', 'calc8'],
            'odp' => ['odp', 'impress8'],
            'odg' => ['odg', 'draw8'],
            'rtf' => ['rtf', 'Rich Text Format'],
            'txt' => ['txt', 'Text'],
            'md' => ['md', 'Text'],
            'markdown' => ['markdown', 'Text'],
            'html' => ['html', 'HTML (StarWriter)'],
            'htm' => ['htm', 'HTML (StarWriter)'],
            'csv' => ['csv', 'Text - txt - csv (StarCalc):44,34,76,1,,0,false,false'],
            'tsv' => ['tsv', 'Text - txt - csv (StarCalc):9,34,76,1,,0,false,false'],
        ];
    }

    /** Left to itself LibreOffice imports HTML whatever the extension. */
    #[RequiresPhpExtension('zip')]
    #[RequiresPhpExtension('gd')]
    #[DataProvider('filters')]
    public function test_the_extension_decides_the_import_filter(string $extension, string $filter): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        $file = $this->dir . "/upload.{$extension}";

        $isPackage = in_array($extension, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'odg'], true);

        if ($isPackage) {
            $this->zip($file, ['[Content_Types].xml' => '<Types/>']);
        } else {
            file_put_contents($file, '<html><body>é</body></html>');
        }

        $this->assertNotNull(ThumbnailGenerator::fromFile($this->dir . "/upload.{$extension}"));

        $calls = $this->calls('soffice');
        $this->assertCount(1, $calls);
        $this->assertContains("--infilter={$filter}", $calls[0]);
        $opened = (string) end($calls[0]);

        // The formats that can refer to a file of the server are given as a copy.
        if ($isPackage || in_array($extension, ['html', 'htm', 'rtf'], true)) {
            $this->assertStringEndsWith("/document.{$extension}", $opened);
        } else {
            $this->assertSame($file, $opened);
        }
    }

    /** @return array<string, array{list<string>, string}> streams of the file, filter */
    public static function versionsOfWord(): array
    {
        return [
            'Word 6 and 95' => [['WordDocument'], 'MS WinWord 6.0'],
            'Word 97' => [['WordDocument', '1Table'], 'MS Word 97'],
            'Word 97, other table' => [['WordDocument', '0Table'], 'MS Word 97'],
            'not a document of Word' => [['Workbook'], 'MS Word 97'],
        ];
    }

    /**
     * The filter of Word 97 makes nothing of an older file.
     *
     * @param list<string> $streams
     */
    #[DataProvider('versionsOfWord')]
    public function test_the_filter_follows_the_version_of_word(array $streams, string $filter): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        $writer = new Ole2Writer();

        foreach ($streams as $stream) {
            $writer->addStream($stream, str_repeat('x', 100));
        }

        file_put_contents($this->dir . '/letter.doc', $writer->build());
        ThumbnailGenerator::fromFile($this->dir . '/letter.doc');

        $this->assertContains("--infilter={$filter}", $this->calls('soffice')[0]);
    }

    /** Without a memory limit nothing else would stop a file of any size from being read. */
    public function test_a_very_large_word_file_is_not_read_to_know_its_version(): void
    {
        $this->installCommand('soffice');
        file_put_contents($this->dir . '/letter.doc', (new Ole2Writer())->addStream('WordDocument', 'x')->build());
        $file = fopen($this->dir . '/letter.doc', 'r+');
        $this->assertNotFalse($file);
        ftruncate($file, 40_000_000);
        fclose($file);

        ThumbnailGenerator::fromFile($this->dir . '/letter.doc');

        $this->assertContains('--infilter=MS Word 97', $this->calls('soffice')[0]);
    }

    /** @return array<string, array{string, string}> */
    public static function encodings(): array
    {
        return [
            'UTF-8' => ['é', '76'],
            'UTF-8 with a mark' => ["\xEF\xBB\xBFé", '76'],
            'Windows-1252' => ["\xE9", '1'],
            'UTF-16 little endian' => ["\xFF\xFE\xE9\0", '65535'],
            'UTF-16 big endian' => ["\xFE\xFF\0\xE9", '65535'],
            'UTF-8, cut in the middle of a character where the sample ends' => [str_repeat("é\n", 100_000), '76'],
            'UTF-8, the same with carriage returns only' => ["\r" . str_repeat("ab,é\r", 50_000), '76'],
            'UTF-8, the same without a line break' => ['a' . str_repeat('é', 150_000), '76'],
        ];
    }

    #[DataProvider('encodings')]
    public function test_the_encoding_of_a_csv_is_given(string $content, string $charset): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        file_put_contents($this->dir . '/data.csv', $content);

        ThumbnailGenerator::fromFile($this->dir . '/data.csv');

        $this->assertContains("--infilter=Text - txt - csv (StarCalc):44,34,{$charset},1,,0,false,false", $this->calls('soffice')[0]);
    }

    public function test_the_network_is_closed_before_the_document_is_opened(): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        file_put_contents($this->dir . '/page.html', '<p>x</p>');

        ThumbnailGenerator::fromFile($this->dir . '/page.html');

        $settings = $this->settings($this->dir . '/settings.xcu');
        $network = '/org.openoffice.Inet/Settings/';
        $this->assertSame('2', $settings[$network . 'ooInetProxyType'] ?? null, 'Manual proxy.');
        $this->assertSame('', $settings[$network . 'ooInetNoProxy'] ?? null, 'Loopback included.');

        foreach (['HTTP', 'HTTPS', 'FTP'] as $protocol) {
            $this->assertSame('127.0.0.1', $settings["{$network}ooInet{$protocol}ProxyName"] ?? null);
            $this->assertSame('9', $settings["{$network}ooInet{$protocol}ProxyPort"] ?? null);
        }

        $scripting = '/org.openoffice.Office.Common/Security/Scripting/';
        $this->assertSame('true', $settings[$scripting . 'BlockUntrustedRefererLinks'] ?? null);
        $this->assertSame('true', $settings[$scripting . 'DisableMacrosExecution'] ?? null);
        $this->assertSame('none', $settings["/org.openoffice.TypeDetection.GraphicFilter/Filters/org.openoffice.TypeDetection.GraphicFilter:Filter['svg_Import']/FormatName"] ?? null);
        $this->assertSame("drwx------\n", file_get_contents($this->dir . '/profile-mode'));
    }

    /** @return array<string, array{string, string}> */
    public static function outcomes(): array
    {
        return [
            'converted' => ['', '300'],
            'no file produced' => ['rm "$out/document.pdf"', 'null'],
            'error' => ['exit 1', 'null'],
        ];
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('outcomes')]
    public function test_nothing_is_left_in_the_temporary_directory(string $end, string $width): void
    {
        $tmp = $this->dir . '/my tmp';
        mkdir($tmp);
        $this->installCommand('soffice', self::LIBREOFFICE . "\n" . $end);
        file_put_contents($this->dir . '/page.html', '<p>x</p>');

        $this->assertSame($width, $this->runPhp(
            'echo json_encode(ThumbnailGenerator::fromFile($dir . "/page.html")["width"] ?? null);',
            ['sys_temp_dir' => $tmp],
        ));
        $this->assertFileExists($this->dir . '/settings.xcu', 'The profile was found: its path is a valid URL.');
        $this->assertSame(['.', '..'], scandir($tmp));
    }

    /** @return array<string, array{string, string, string}> converter, its script, file it works on */
    public static function convertersThatHang(): array
    {
        return [
            'LibreOffice' => ['soffice', "sleep 8\n" . self::LIBREOFFICE, 'page.html'],
            // ImageMagick runs Ghostscript too, without a time limit.
            'Ghostscript' => ['gs', 'case "$*" in *png16m*) sleep 8;; esac; for a; do case "$a" in -sOutputFile=*) cp "$DIR/page.png" "${a#-sOutputFile=}";; esac; done', 'drawing.pdf'],
        ];
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('convertersThatHang')]
    public function test_a_converter_that_does_not_finish_is_stopped(string $converter, string $script, string $file): void
    {
        mkdir($this->dir . '/tmp');
        $this->installCommand($converter, $script);
        file_put_contents($this->dir . '/page.png', $this->png(20, 10));
        file_put_contents($this->dir . '/page.html', '<p>x</p>');
        file_put_contents($this->dir . '/drawing.pdf', $this->pdf('0 0 50 50 re f'));

        $this->assertSame('null', $this->runPhp(
            "ThumbnailGenerator::setTimeout(1); echo json_encode(ThumbnailGenerator::fromFile(\$dir . '/{$file}'));",
            ['sys_temp_dir' => $this->dir . '/tmp'],
        ));
        $this->assertNotSame([], $this->calls($converter));
        $this->assertSame(['.', '..'], scandir($this->dir . '/tmp'));
    }

    public function test_the_timeout_cannot_be_negative(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ThumbnailGenerator::setTimeout(-1);
    }

    /* ---------------------------------------------------------------
     | Files of the server
     |--------------------------------------------------------------- */

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        $page = '<html><head><base href="file:///srv/secret/"><link rel="stylesheet" href="secret.css">'
            . '<style>@import "secret.css"; p { color: red; background: URL( "secret.png" ) } b { background: u\72l(secret.png) }</style></head>'
            . '<body BACKGROUND = "file:///srv/secret.png" bgcolor="#eeeeee"><!-- secret --><script>secret</script>'
            . '<p align="center" style="background-image:url(secret.png);font-size:20px">Text é</p>'
            . '<table background="secret.png"><tr><td background="secret.png" colspan="2">Cell</td></tr></table>'
            . '<img src="secret.png" width="20"><img src="data:image/png;base64,AAAA"><img src="data:image/svg+xml,secret">'
            . '<iframe src="secret.html"></iframe><object data="secret.png"></object><embed src="secret.png">'
            . '<input type="image" src="secret.png"><a href="file:///srv/secret.txt">Link</a></body></html>';
        $utf7 = strtr($page, ['BACKGROUND' => '+AEI-ACKGROUND', 'é' => '+AOk-', '\\' => '+AFw-', '+' => '+-', '<head>' => '<head><meta charset="utf-7">']);

        return [
            'UTF-8' => [$page],
            'Windows-1252' => [mb_convert_encoding($page, 'Windows-1252', 'UTF-8')],
            'UTF-16' => ["\xFF\xFE" . mb_convert_encoding($page, 'UTF-16LE', 'UTF-8')],
            'an encoding that hides the attribute' => [$utf7],
        ];
    }

    /** LibreOffice draws the background of a page even when it refuses links. */
    #[DataProvider('pages')]
    public function test_a_page_is_converted_without_what_it_refers_to(string $page): void
    {
        $opened = $this->openedFor('page.html', $page);

        $this->assertMatchesRegularExpression('/^[\x20-\x7E\s]+$/D', $opened);
        $this->assertDoesNotMatchRegularExpression('/ background\s*=|url|@import|<(base|link|script|iframe|object|!--)/i', $opened);
        $this->assertStringNotContainsString('src="secret', $opened);
        $this->assertStringNotContainsString('secret.txt', $opened);

        foreach (['bgcolor="#eeeeee"', 'color: red', 'font-size:20px', 'align="center"', 'colspan="2"', 'data:image/png;base64,AAAA', 'href="#"'] as $kept) {
            $this->assertStringContainsString($kept, $opened);
        }

        $text = preg_replace(['~<style>.*?</style>~s', '/<[^>]*>/', '/\s+/'], ['', ' ', ' '], $opened);
        $this->assertSame('Text é Cell Link', trim(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return array<string, array{string, string}> the page, its text */
    public static function textsOfPages(): array
    {
        return [
            'declared encoding' => ["<meta charset=windows-1250><p>\xB3\xF3d\x9F", '<p>łódź'],
            'declared encoding that is not the one' => ["<meta charset=utf-16><p>\xE9", '<p>é'],
            'UTF-8 with a wrong byte' => ["<meta charset='utf-8'><p>é\xFF.", '<p>é?.'],
            'no encoding' => ["<p>\xE9\x80", '<p>é€'],
            'comments' => ['<p>a<!-- > -->b<!-->c<!-- d', '<p>abc'],
            'less than' => ['<p>1 < 2 &lt; 3 > 2 <3<', '<p>1 &lt; 2 &lt; 3 &gt; 2 &lt;3&lt;'],
            'style sheet in a comment' => ['<style><!-- p { color: red } --></style>a', '<style> p { color: red } </style>a'],
            'tag without an end' => ['<p>a<b class="x', '<p>a<b class="&quot;x">'],
            'text longer than what is written at once' => ['<p>' . str_repeat('aé', 60_000), '<p>' . str_repeat('aé', 60_000)],
        ];
    }

    #[DataProvider('textsOfPages')]
    public function test_the_text_of_a_page_is_converted_as_it_is(string $page, string $expected): void
    {
        $opened = $this->openedFor('page.html', $page);

        $this->assertSame($expected, mb_decode_numericentity($opened, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'));
    }

    /** @return array<string, array{string, bool}> code that makes the page, whether it is converted */
    public static function longPages(): array
    {
        return [
            'many tags' => ['str_repeat("<b>", 4_000_000)', false],
            'a tag with many attributes' => ['"<p " . implode(" ", array_map(static fn ($i) => "a$i", range(1, 1_000_000))) . ">text"', true],
            'a long attribute' => ['"<p title=\"\" alt=\"" . str_repeat("\x80", 10_000_000) . "\">text"', true],
            'a long style sheet' => ['"<style>" . str_repeat("\x80", 10_000_000) . "</style>text"', true],
            'a long text' => ['"<p>" . str_repeat("\x80", 10_000_000)', true],
            'a large image' => ['"<img src=\"data:image/png;base64," . str_repeat("AAAA", 2_500_000) . "\">"', true],
        ];
    }

    #[DataProvider('longPages')]
    public function test_a_long_page_does_not_exhaust_the_process(string $page, bool $converted): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);

        $this->runPhp(
            "ini_set('memory_limit', '1G'); file_put_contents(\"\$dir/page.html\", {$page}); gc_mem_caches(); ini_set('memory_limit', '128M'); ThumbnailGenerator::fromFile(\"\$dir/page.html\");",
            ['memory_limit' => '1G', 'max_execution_time' => '10'],
        );
        $this->assertCount($converted ? 1 : 0, $this->calls('soffice'));
    }

    /** INCLUDEPICTURE is the instruction of a field; what is shown is its result. */
    public function test_the_fields_of_an_rtf_file_are_not_run(): void
    {
        $opened = $this->openedFor('letter.rtf', '{\rtf1\ansi {\field{\*\fldinst {INCLUDE}PICTURE "/srv/secret.png" \\\\d}{\fldrslt result}}}');

        $this->assertSame('{\rtf1\ansi {\field{\*\fldinsx {INCLUDE}PICTURE "/srv/secret.png" \\\\d}{\fldrslt result}}}', $opened);
    }

    #[RequiresPhpExtension('zip')]
    public function test_the_relationships_of_a_package_do_not_refer_to_files(): void
    {
        $types = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $this->installCommand('soffice', self::LIBREOFFICE);
        $this->zip($this->dir . '/deck.pptx', [
            'ppt/slides/_rels/slide1.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . "<Relationship Id=\"r1\" Type=\"{$types}/image\" Target=\"file:///srv/secret.png\" TargetMode=\"External\"/>"
                . "<Relationship Id=\"r2\" Type=\"{$types}/hyperlink\" Target=\"../secret.png\" TargetMode=\"External\"/>"
                . "<Relationship Id=\"r3\" Type=\"{$types}/hyperlink\" Target=\"https://example.com/\" TargetMode=\"External\"/>"
                . "<Relationship Id=\"r4\" Type=\"{$types}/image\" Target=\"../media/image1.png\"/></Relationships>",
            'ppt/media/image1.png' => 'image',
        ]);

        ThumbnailGenerator::fromFile($this->dir . '/deck.pptx');

        $opened = new \ZipArchive();
        $this->assertTrue($opened->open($this->dir . '/opened'));
        preg_match_all('/Target="([^"]*)"/', (string) $opened->getFromName('ppt/slides/_rels/slide1.xml.rels'), $m);
        $this->assertSame(['about:blank', 'about:blank', 'https://example.com/', '../media/image1.png'], $m[1]);
        $this->assertSame('image', $opened->getFromName('ppt/media/image1.png'));
        $opened->close();
    }

    /** @return array<string, array{string, string, string, int}> extension, name of the parts, content, how many */
    public static function packagesTooLongToCheck(): array
    {
        return [
            'one part' => ['docx', '_rels/%d.rels', str_repeat('<Relationship/>', 1_200_000), 1],
            'many parts' => ['docx', '_rels/%d.rels', str_repeat('<Relationship/>', 60_000), 60],
            'many embedded documents' => ['odt', 'Object %d/content.xml', str_repeat('<a/>', 2_000_000), 60],
        ];
    }

    #[RequiresPhpExtension('zip')]
    #[RequiresPhpExtension('xmlreader')]
    #[DataProvider('packagesTooLongToCheck')]
    public function test_a_package_that_would_take_too_long_to_check_is_not_converted(string $extension, string $name, string $content, int $count): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        $this->zip("{$this->dir}/upload.{$extension}", array_combine(
            array_map(static fn (int $i): string => sprintf($name, $i), range(1, $count)),
            array_fill(0, $count, "<x>{$content}</x>"),
        ));

        $this->assertSame('null', $this->runPhp(
            "echo json_encode(ThumbnailGenerator::fromFile(\"\$dir/upload.{$extension}\"));",
            ['memory_limit' => '256M', 'max_execution_time' => '20'],
        ));
        $this->assertSame([], $this->calls('soffice'));
    }

    /** One reader could take the first one, and the other the second. */
    #[RequiresPhpExtension('zip')]
    public function test_a_package_with_two_parts_of_the_same_name_is_not_converted(): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        $this->zip($this->dir . '/a.zip', ['_rels/.rels' => '<Relationships/>', '_rels/.relz' => '<Relationships/>']);
        file_put_contents($this->dir . '/deck.pptx', str_replace('.relz', '.rels', (string) file_get_contents($this->dir . '/a.zip')));

        ThumbnailGenerator::fromFile($this->dir . '/deck.pptx');

        $this->assertSame([], $this->calls('soffice'));
    }

    /** @return array<string, array{string, bool}> content of the document, whether it is converted */
    public static function openDocuments(): array
    {
        return [
            'image of the server' => ['<draw:image xlink:href="file:///srv/secret.png"/>', false],
            'path on the server' => ['<draw:image xlink:href="/srv/secret.png"/>', false],
            'path outside of the package' => ['<draw:image xlink:href="../../secret.png"/>', false],
            'path of Windows' => ['<draw:image xlink:href="C:\secret.png"/>', false],
            'path with character references' => ['<draw:image xlink:href="&#102;ile&#58;///srv/secret.png"/>', false],
            'prefix of its own' => ['<style:background-image xmlns:x="http://www.w3.org/1999/xlink" x:href="file:///srv/secret.png"/>', false],
            'section' => ['<text:section-source xlink:href="file:///srv/secret.odt"/>', false],
            'button' => ['<form:button form:image-data="file:///srv/secret.png"/>', false],
            'part that is not well-formed' => ['<draw:image>', false],
            'tag with a great many attributes' => ['<text:p ' . implode(' ', array_map(static fn (int $i): string => "a{$i}=''", range(1, 80_000))) . '/>', false],
            'text with a great many signs' => ['<text:p>' . str_repeat('= ', 5000) . '</text:p>', true],
            'image of the package' => ['<draw:image xlink:href="Pictures/image1.png"/><draw:object xlink:href="./Object 1"/>', true],
            'chart' => ['<draw:object xlink:href=".."/>', true],
            'hyperlink to a file' => ['<text:a xlink:href="file:///srv/report.odt">Report</text:a>', true],
            'image of the web, which the proxy refuses' => ['<draw:image xlink:href="https://example.com/a.png"/>', true],
        ];
    }

    #[RequiresPhpExtension('xmlreader')]
    #[RequiresPhpExtension('zip')]
    #[DataProvider('openDocuments')]
    public function test_an_opendocument_file_that_refers_to_another_is_not_converted(string $content, bool $converted): void
    {
        $content = '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
            . ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0"'
            . ' xmlns:form="urn:oasis:names:tc:opendocument:xmlns:form:1.0" xmlns:xlink="http://www.w3.org/1999/xlink">' . $content . '</office:document-content>';
        $this->installCommand('soffice', self::LIBREOFFICE);

        foreach (['content.xml', 'styles.xml', 'Object 1/content.xml'] as $i => $part) {
            $this->zip($this->dir . '/document.odt', ['mimetype' => 'application/vnd.oasis.opendocument.text', $part => $content]);
            ThumbnailGenerator::fromFile($this->dir . '/document.odt');

            $this->assertCount($converted ? $i + 1 : 0, $this->calls('soffice'), $part);
        }
    }

    #[RequiresPhpExtension('zip')]
    public function test_an_opendocument_file_that_cannot_be_read_is_not_converted(): void
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        $page = '<?xml version="1.0" encoding="UTF-7"?><x +AGg-ref="file:///srv/secret.png"/>';

        foreach (['<!DOCTYPE x [<!ENTITY e "file:///srv/secret.png">]><x href="&e;"/>', $page, mb_convert_encoding('<x/>', 'UTF-16', 'UTF-8')] as $content) {
            $this->zip($this->dir . '/document.odt', ['content.xml' => $content]);

            $this->assertNull(ThumbnailGenerator::fromFile($this->dir . '/document.odt'));
        }

        $this->assertSame([], $this->calls('soffice'));
    }

    /**
     * A red image of the server, referred to in the ways LibreOffice follows
     * although links are refused.
     *
     * @return array<string, array{string}>
     */
    public static function documentsWithAFileOfTheServer(): array
    {
        return ['background of a page' => ['html'], 'field' => ['rtf'], 'SVG image of a package' => ['docx']];
    }

    /** With the program itself, when it is installed (about 20 s each). */
    #[RequiresPhpExtension('zip')]
    #[RequiresPhpExtension('gd')]
    #[DataProvider('documentsWithAFileOfTheServer')]
    public function test_libreoffice_draws_no_file_of_the_server(string $extension): void
    {
        $this->useLibreOffice();
        $red = imagecreatetruecolor(200, 200);
        imagefill($red, 0, 0, 0xFF0000);
        imagepng($red, $this->dir . '/secret.png');
        $file = "{$this->dir}/upload.{$extension}";

        match ($extension) {
            'html' => file_put_contents($file, "<html><body background=\"file://{$this->dir}/secret.png\"><p>Text.</p></body></html>"),
            'rtf' => file_put_contents($file, "{\\rtf1\\ansi Text.\\par {\\field{\\*\\fldinst INCLUDEPICTURE \"{$this->dir}/secret.png\" \\\\\\\\d}{\\fldrslt x}}\\par}"),
            default => $this->zip($file, $this->docxWithImage(
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="200" height="200">'
                . "<image width=\"200\" height=\"200\" xlink:href=\"file://{$this->dir}/secret.png\"/></svg>",
            )),
        };

        $thumbnail = imagecreatefromstring(ThumbnailGenerator::fromFile($file)['data'] ?? 'no thumbnail');
        $this->assertNotFalse($thumbnail);
        $redPixels = 0;

        for ($i = 0, $width = imagesx($thumbnail); $i < $width * imagesy($thumbnail); $i++) {
            $color = imagecolorsforindex($thumbnail, (int) imagecolorat($thumbnail, $i % $width, intdiv($i, $width)));
            $redPixels += $color['red'] > 200 && $color['green'] < 80 && $color['blue'] < 80 ? 1 : 0;
        }

        $this->assertSame(0, $redPixels);
    }

    /** With the program itself, when it is installed (about 20 s: it starts from an empty profile). */
    public function test_libreoffice_fetches_nothing(): void
    {
        $this->useLibreOffice();

        // Answers nothing but keeps what it is asked.
        file_put_contents($this->dir . '/router.php', '<?php file_put_contents(__DIR__ . "/requests.log", $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); http_response_code(404);');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $discard = ['file', '/dev/null', 'w'];
        $server = proc_open([PHP_BINARY, '-S', $address, $this->dir . '/router.php'], [1 => $discard, 2 => $discard], $pipes);
        $this->assertNotFalse($server);

        try {
            for ($i = 0; $i < 50 && @file_get_contents("http://{$address}/ready", false, stream_context_create(['http' => ['ignore_errors' => true]])) === false; $i++) {
                usleep(100_000);
            }

            file_put_contents($this->dir . '/upload.html', '<html><head><link rel="stylesheet" href="http://' . $address . '/style.css"></head>'
                . '<body background="http://' . $address . '/background.png"><p>Text.</p><img src="http://' . $address . '/image.png"></body></html>');

            ThumbnailGenerator::fromFile($this->dir . '/upload.html');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $this->assertSame("/ready\n", file_get_contents($this->dir . '/requests.log'));
    }

    private function useLibreOffice(): void
    {
        $this->useSystemConverters();

        if (! ThumbnailGenerator::capabilities()['libreoffice']) {
            $this->markTestSkipped('LibreOffice is not installed.');
        }
    }

    /** What LibreOffice was given to open for a file with this content. */
    private function openedFor(string $name, string $content): string
    {
        $this->installCommand('soffice', self::LIBREOFFICE);
        file_put_contents($this->dir . '/' . $name, $content);

        ThumbnailGenerator::fromFile($this->dir . '/' . $name);

        return (string) file_get_contents($this->dir . '/opened');
    }

    /** @return array<string, string> the parts of a document that shows an SVG image */
    private function docxWithImage(string $svg): array
    {
        $rels = static fn (string $type, string $target): string => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . "<Relationship Id=\"r1\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/{$type}\" Target=\"{$target}\"/></Relationships>";
        $a = 'http://schemas.openxmlformats.org/drawingml/2006';

        return [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="svg" ContentType="image/svg+xml"/>'
                . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => $rels('officeDocument', 'word/document.xml'),
            'word/_rels/document.xml.rels' => $rels('image', 'media/image1.svg'),
            'word/media/image1.svg' => $svg,
            'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
                . " xmlns:wp=\"{$a}/wordprocessingDrawing\" xmlns:a=\"{$a}/main\" xmlns:pic=\"{$a}/picture\"><w:body><w:p><w:r><w:drawing><wp:inline>"
                . "<wp:extent cx=\"4000000\" cy=\"4000000\"/><wp:docPr id=\"1\" name=\"i\"/><a:graphic><a:graphicData uri=\"{$a}/picture\"><pic:pic>"
                . '<pic:nvPicPr><pic:cNvPr id="1" name="i"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="r1"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="4000000" cy="4000000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
                . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p></w:body></w:document>',
        ];
    }

    /**
     * @return array<string, string> path and name of every setting => value
     */
    private function settings(string $file): array
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->load($file));
        $settings = [];

        foreach ($dom->getElementsByTagName('item') as $item) {
            foreach ($item->getElementsByTagName('prop') as $prop) {
                $settings[$item->getAttribute('oor:path') . '/' . $prop->getAttribute('oor:name')] = $prop->textContent;
            }
        }

        return $settings;
    }
}
