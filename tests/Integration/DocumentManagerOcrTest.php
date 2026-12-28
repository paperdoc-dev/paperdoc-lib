<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Integration;

use Paperdoc\Contracts\{DocumentElementInterface, DocumentInterface, ParserInterface};
use Paperdoc\Document\{Blockquote, Bookmark, CodeBlock, Document, Heading, HorizontalRule, Image, ListBlock, PageBreak, Paragraph, Section, Table, TableCell, TableOfContents, TableRow, TextRun, TextZone};
use Paperdoc\Document\Style\ParagraphStyle;
use Paperdoc\Support\DocumentManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * When open() hands a section over to OCR, and what it leaves alone.
 *
 * The OCR engine is a shell script named `tesseract`, first in the PATH:
 * nothing here depends on Tesseract being installed.
 */
#[RequiresOperatingSystemFamily('Linux')]
class DocumentManagerOcrTest extends TestCase
{
    private const EXTENSION = 'paperdococrfixture';

    /** The document the fixture parser returns, whatever the file. */
    private static ?Document $parsed = null;

    private static bool $parserRegistered = false;

    private string $dir;

    private string|false $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paperdoc_ocr_test_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->path = getenv('PATH');
        putenv("PATH={$this->dir}:{$this->path}");

        $this->engineReads('Text read in the picture');
        file_put_contents($this->file(), '');

        if (! self::$parserRegistered) {
            DocumentManager::registerParser(self::fixtureParser());
            self::$parserRegistered = true;
        }
    }

    protected function tearDown(): void
    {
        putenv($this->path === false ? 'PATH' : "PATH={$this->path}");
        self::$parsed = null;

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /* -------------------------------------------------------------
     | Automatic mode
     |------------------------------------------------------------- */

    #[DataProvider('structuredElements')]
    public function test_a_section_with_structured_content_is_left_alone(DocumentElementInterface $element): void
    {
        self::$parsed = Document::make('docx')->addSection(self::illustratedSection($element));

        $document = DocumentManager::open($this->file());

        $this->assertContains($element, $document->getSections()[0]->getElements());
        $this->assertSame([], $document->getSections()[0]->getMetadata());
    }

    #[DataProvider('structuredElements')]
    public function test_a_batch_leaves_structured_content_alone(DocumentElementInterface $element): void
    {
        self::$parsed = Document::make('docx')->addSection(self::illustratedSection($element));

        [$document] = DocumentManager::openBatch([$this->file()]);

        $this->assertContains($element, $document->getSections()[0]->getElements());
    }

    /**
     * @return iterable<string, array{DocumentElementInterface}>
     */
    public static function structuredElements(): iterable
    {
        yield 'table' => [Table::make()->setHeaders(['Region', 'Sales'])];
        $list = ListBlock::make();
        $list->addText('first');
        $zone = TextZone::make(0, 0, 100, 40);
        $zone->addText('positioned');

        yield 'list' => [$list];
        yield 'heading' => [Heading::make('Invoice', 1)];
        yield 'heading written as a paragraph' => [
            Paragraph::make(ParagraphStyle::make()->setHeadingLevel(1))->addRun(TextRun::make('Invoice')),
        ];
        yield 'code block' => [CodeBlock::make('echo 1;', 'php')];
        yield 'quotation' => [Blockquote::make()->addText('quoted')];
        yield 'text zone' => [$zone];
        yield 'table of contents' => [TableOfContents::make()];
        yield 'blank form' => [Table::make()->addRow(TableRow::make()->addCell(TableCell::make()))];
        yield 'element type unknown to the library' => [new class implements DocumentElementInterface {
            public function getType(): string
            {
                return 'formula';
            }

            public function jsonSerialize(): mixed
            {
                return ['type' => 'formula'];
            }
        }];
    }

    /**
     * A photo report, an illustrated slide: many pictures for little text
     * do not make a scanned page of it.
     *
     * @param list<string> $paragraphs
     */
    #[DataProvider('bodyTexts')]
    public function test_body_text_outnumbered_by_pictures_is_left_alone(array $paragraphs): void
    {
        $section = self::illustratedSection(...array_map(self::paragraph(...), $paragraphs));
        self::$parsed = Document::make('docx')->addSection($section);

        $document = DocumentManager::open($this->file());

        $this->assertSame($paragraphs, self::texts($document));
        $this->assertContains('image', self::types($document));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function bodyTexts(): iterable
    {
        yield 'a sentence' => [['The north pillar shows a 12 cm crack: the bridge must be closed to traffic before Monday.']];
        yield 'captions' => [['North pillar, seen from the bank', 'Crack at 2.40 m', 'Deck, eastern joint']];
        yield 'Chinese, half as many characters for the same text' => [['北侧桥墩出现十二厘米裂缝，该桥必须在星期一之前对所有车辆关闭，并立即开始维修工作。']];
    }

    public function test_a_page_number_does_not_hide_a_scanned_page(): void
    {
        self::$parsed = Document::make('pdf')->addSection(
            self::illustratedSection(self::paragraph('Annual report 2024 - Page 12 of 240')),
        );

        $document = DocumentManager::open($this->file());

        $this->assertNotContains('image', self::types($document));
        $this->assertSame('Text read in the picture', self::texts($document)[0]);
    }

    /**
     * A real file, and an engine named by its full path in the settings, as on
     * a host whose web server has no usable PATH.
     */
    #[DataProvider('illustratedContents')]
    public function test_an_illustrated_document_converts_with_its_content(DocumentElementInterface $element): void
    {
        DocumentManager::save(
            Document::make('docx')->addSection(self::illustratedSection($element)),
            $this->dir . '/report.docx',
        );

        $output = $this->runPhp($this->settings() . <<<'CODE'

            DocumentManager::convert(__DIR__ . '/report.docx', __DIR__ . '/report.csv', 'csv');
            echo file_get_contents(__DIR__ . '/report.csv');
            CODE);

        $this->assertStringContainsString('North pillar', $output);
        $this->assertStringNotContainsString('Text read in the picture', $output);
    }

    /**
     * @return iterable<string, array{DocumentElementInterface}>
     */
    public static function illustratedContents(): iterable
    {
        yield 'table' => [Table::make()->setHeaders(['North pillar', '12 cm'])];
        yield 'sentence' => [self::paragraph('North pillar: a 12 cm crack, the bridge must be closed to traffic before Monday.')];
    }

    public function test_a_scanned_page_is_still_read(): void
    {
        self::$parsed = Document::make('pdf')->addSection(
            Section::make('page')
                ->addElement(Bookmark::make('p1'))
                ->addElement(self::picture())
                ->addElement(new HorizontalRule())
                ->addElement(new PageBreak()),
        );

        $document = DocumentManager::open($this->file());

        $this->assertSame(['paragraph'], self::types($document));
        $this->assertSame('Text read in the picture', self::texts($document)[0]);
        $this->assertTrue($document->getSections()[0]->getMetadata()['ocr_processed']);
    }

    public function test_a_batch_only_reads_the_scanned_sections(): void
    {
        self::$parsed = Document::make('pdf')
            ->addSection(Section::make('scan')->addElement(self::picture()))
            ->addSection(Section::make('data')->addElement(self::picture())->addElement(Table::make()->setHeaders(['A'])));

        [$document] = DocumentManager::openBatch([$this->file()]);

        $this->assertSame(['paragraph'], self::types($document, 0));
        $this->assertSame(['image', 'table'], self::types($document, 1));
    }

    public function test_an_explicit_request_reads_every_section_with_a_picture(): void
    {
        self::$parsed = Document::make('docx')->addSection(
            Section::make('page')->addElement(self::picture())->addElement(Table::make()->setHeaders(['A'])),
        );

        $document = DocumentManager::open($this->file(), ['ocr' => true]);

        $this->assertSame(['paragraph'], self::types($document));
    }

    /* -------------------------------------------------------------
     | What the post-processing pipeline found
     |------------------------------------------------------------- */

    public function test_a_detected_title_becomes_a_heading_not_markdown_text(): void
    {
        $this->engineReads("GENERAL TERMS OF SALE\n\nThese conditions apply to every order\nplaced with the company.");
        self::$parsed = Document::make('pdf')->addSection(Section::make('page')->addElement(self::picture()));

        $document = DocumentManager::open($this->file());

        $elements = $document->getSections()[0]->getElements();
        $title = $elements[0];
        $this->assertInstanceOf(Paragraph::class, $title);
        $this->assertSame(2, $title->getStyle()?->getHeadingLevel());
        $this->assertSame('general terms of sale', mb_strtolower($title->getPlainText()));

        $this->assertSame("These conditions apply to every order\nplaced with the company.", self::texts($document)[1]);
    }

    /**
     * StructureDetector writes titles of level 2 and 3; any other mark was in the picture.
     */
    public function test_a_number_sign_read_in_the_picture_is_text(): void
    {
        $this->engineReads('# 42 Elm Street apartments');
        self::$parsed = Document::make('pdf')->addSection(Section::make('page')->addElement(self::picture()));

        $document = DocumentManager::open($this->file());

        $this->assertSame(['# 42 Elm Street apartments'], self::texts($document));
        $this->assertSame([null], self::headingLevels($document));
    }

    public function test_nothing_is_taken_for_markdown_when_the_detector_does_not_write_any(): void
    {
        $this->engineReads('## not a title but a comment in lower case');
        $document = DocumentManager::create('docx');
        $document->openSection()->addElement(self::picture());
        DocumentManager::save($document, $this->dir . '/scan.docx');

        $output = $this->runPhp($this->settings(['structure' => ['emit_markdown' => false]]) . <<<'CODE'

            foreach (DocumentManager::open(__DIR__ . '/scan.docx')->getSections()[0]->getElements() as $element) {
                echo $element->getPlainText(), '|', $element->getStyle()?->getHeadingLevel() ?? 'text', "\n";
            }
            CODE);

        $this->assertSame("## not a title but a comment in lower case|text\n", $output);
    }

    /* -------------------------------------------------------------
     | Documents that need no OCR
     |------------------------------------------------------------- */

    /**
     * Setting OCR up looks for the engine with a shell command: about ten
     * times the cost of converting a small document.
     */
    #[DataProvider('contentsToOpen')]
    public function test_the_ocr_stack_is_only_set_up_for_a_scanned_page(string $content, bool $scanned): void
    {
        $document = DocumentManager::create('docx');
        $section = $document->openSection();
        foreach (explode('+', $content) as $element) {
            $section->addElement($element === 'picture' ? self::picture() : Table::make()->setHeaders(['Region']));
        }
        DocumentManager::save($document, $this->dir . '/file.docx');

        $output = $this->runPhp($this->settings() . <<<'CODE'

            DocumentManager::open(__DIR__ . '/file.docx');
            DocumentManager::openBatch([__DIR__ . '/file.docx']);
            echo json_encode([
                class_exists(Paperdoc\Ocr\OcrManager::class, false),
                class_exists(Paperdoc\Ocr\TesseractOcrProcessor::class, false),
            ]);
            CODE);

        $this->assertSame([$scanned, $scanned], json_decode($output));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function contentsToOpen(): iterable
    {
        yield 'text' => ['table', false];
        yield 'text with a logo' => ['picture+table', false];
        yield 'scan' => ['picture', true];
    }

    /* -------------------------------------------------------------
     | Hosts without exec()
     |------------------------------------------------------------- */

    public function test_a_text_document_converts_where_processes_are_forbidden(): void
    {
        $output = $this->runPhp(
            'echo DocumentManager::convertString("# Titre\n\nCorps.", "md", "html");',
            ['disable_functions=exec,shell_exec,proc_open,popen,system,passthru'],
        );

        $this->assertStringContainsString('<h1', $output);
        $this->assertStringContainsString('Corps.', $output);
    }

    public function test_a_document_with_a_logo_opens_where_processes_are_forbidden(): void
    {
        $document = DocumentManager::create('docx');
        $document->openSection()->addElement(self::picture())->addElement(Table::make()->setHeaders(['Region']));
        DocumentManager::save($document, $this->dir . '/invoice.docx');

        $output = $this->runPhp(
            'echo DocumentManager::renderAs(DocumentManager::open(' . var_export($this->dir . '/invoice.docx', true) . '), "csv");',
            ['disable_functions=exec,shell_exec,proc_open,popen,system,passthru'],
        );

        $this->assertStringContainsString('Region', $output);
    }

    /* -------------------------------------------------------------
     | LLM
     |------------------------------------------------------------- */

    /**
     * Nothing was scanned, so there is nothing to restructure: asking a model
     * about an empty page would replace the text of the section with its answer.
     */
    public function test_a_model_is_not_asked_about_a_document_without_picture(): void
    {
        $output = $this->runPhp(
            <<<'CODE'
                function config(string $key, mixed $default = null): mixed
                {
                    // Nothing listens on this port: any request ends in an LlmException.
                    return ['llm' => ['enabled' => true, 'provider' => 'ollama', 'base_url' => 'http://127.0.0.1:1', 'model' => 'none']];
                }
                echo DocumentManager::convertString("Body text.", "md", "csv", ["ocr" => true, "llm" => true]);
                CODE,
        );

        $this->assertStringContainsString('Body text.', $output);
    }

    /* -------------------------------------------------------------
     | Helpers
     |------------------------------------------------------------- */

    private function file(): string
    {
        return $this->dir . '/scan.' . self::EXTENSION;
    }

    private function engineReads(string $text): void
    {
        file_put_contents($this->dir . '/answer.txt', $text);
        file_put_contents($this->dir . '/tesseract', "#!/bin/sh\n/bin/cat " . escapeshellarg($this->dir . '/answer.txt') . "\n");
        chmod($this->dir . '/tesseract', 0700);
    }

    /**
     * Code giving an application the shipped settings, with the engine of this test.
     *
     * @param array<string, mixed> $postProcessing
     */
    private function settings(array $postProcessing = []): string
    {
        return 'function config(string $key, mixed $default = null): mixed
            {
                $settings = require ' . var_export(dirname(__DIR__, 2) . '/config/paperdoc.php', true) . ';

                return array_replace_recursive($settings, ' . var_export(['ocr' => [
                    'tesseract' => ['binary' => $this->dir . '/tesseract'],
                    'post_processing' => $postProcessing,
                ]], true) . ');
            }';
    }

    /**
     * @param list<string> $settings php.ini directives
     */
    private function runPhp(string $code, array $settings = []): string
    {
        $script = $this->dir . '/script.php';
        file_put_contents($script, "<?php\nuse Paperdoc\\Support\\DocumentManager;\nrequire "
            . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n{$code}\n");

        $command = [PHP_BINARY, '-d', 'display_errors=stderr'];
        foreach ($settings as $setting) {
            array_push($command, '-d', $setting);
        }

        $process = proc_open([...$command, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame([0, ''], [$exitCode, $errors]);

        return $output;
    }

    private static function picture(): Image
    {
        return Image::fromData(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/Images/paperdoc-logo.png'),
            'image/png',
            100,
            40,
        );
    }

    /**
     * Pictures enough for the elements to weigh less than `min_text_ratio`.
     */
    private static function illustratedSection(DocumentElementInterface ...$elements): Section
    {
        $section = Section::make('page');
        for ($i = 0; $i < 12 * count($elements); $i++) {
            $section->addElement(self::picture());
        }
        foreach ($elements as $element) {
            $section->addElement($element);
        }

        return $section;
    }

    private static function paragraph(string $text): Paragraph
    {
        return Paragraph::make()->addRun(TextRun::make($text));
    }

    /**
     * @return list<string>
     */
    private static function types(DocumentInterface $document, int $section = 0): array
    {
        return array_values(array_map(
            static fn (DocumentElementInterface $element): string => $element->getType(),
            $document->getSections()[$section]->getElements(),
        ));
    }

    /**
     * @return list<string>
     */
    private static function texts(DocumentInterface $document): array
    {
        $texts = [];
        foreach ($document->getSections()[0]->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $texts[] = $element->getPlainText();
            }
        }

        return $texts;
    }

    /**
     * @return list<int|null>
     */
    private static function headingLevels(DocumentInterface $document): array
    {
        $levels = [];
        foreach ($document->getSections()[0]->getElements() as $element) {
            if ($element instanceof Paragraph) {
                $levels[] = $element->getStyle()?->getHeadingLevel();
            }
        }

        return $levels;
    }

    private static function fixtureParser(): ParserInterface
    {
        return new class (self::EXTENSION, static fn (): ?Document => self::$parsed) implements ParserInterface {
            public function __construct(private string $extension, private \Closure $document) {}

            public function supports(string $extension): bool
            {
                return $extension === $this->extension;
            }

            public function parse(string $filename): DocumentInterface
            {
                return ($this->document)() ?? throw new \LogicException('No document prepared for this test.');
            }
        };
    }
}
