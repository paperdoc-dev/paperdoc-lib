<?php

declare(strict_types=1);

namespace Paperdoc\Support;

use Paperdoc\Contracts\DocumentInterface;
use Paperdoc\Contracts\LlmAugmenterInterface;
use Paperdoc\Contracts\ParserInterface;
use Paperdoc\Document\Document;
use Paperdoc\Document\{Bookmark, HorizontalRule, Image, PageBreak, Paragraph, Section, Table, TableCell, TableRow, TextRun};
use Paperdoc\Enum\Format;
use Paperdoc\Exceptions\{PaperdocException, ParserException, RendererException};
use Paperdoc\Factory\{DocumentFactory, ParserFactory};
use Paperdoc\Llm\LlmAugmenter;
use Paperdoc\Ocr\{OcrManager, TesseractOcrProcessor};
use Paperdoc\Ocr\PostProcessing\{PipelineFactory, StructureDetector};
use Paperdoc\Parsers\CsvParser;

/**
 * Point d'entrée principal de Paperdoc.
 *
 * API unifiée : create(), open(), save(), renderAs(), convert().
 */
final class DocumentManager
{
    /**
     * Text a scanned page may hold in loose paragraphs (a page number, a
     * running header), in columns: a Han character says as much as two letters.
     */
    private const SCANNED_PAGE_MAX_TEXT = 60;

    /**
     * Temporary files of the openString() calls in progress.
     *
     * @var array<string, true>
     */
    private static array $temporaryFiles = [];

    private static bool $removesTemporaryFilesOnShutdown = false;

    /* -------------------------------------------------------------
     | Create
     |------------------------------------------------------------- */

    /**
     * Crée un nouveau document vierge.
     *
     * @example $doc = DocumentManager::create('pdf');
     * @example $doc = DocumentManager::create(Format::PDF);
     */
    public static function create(Format|string $format, string $title = ''): DocumentInterface
    {
        return DocumentFactory::createDocument($format, $title);
    }

    /* -------------------------------------------------------------
     | Open / Parse
     |------------------------------------------------------------- */

    /**
     * Ouvre et parse un document existant.
     *
     * @param array{ocr?: bool|string, llm?: bool, language?: string, format?: Format|string} $options
     *   - ocr: true = force OCR, false = skip, 'auto' = auto-detect (default from config)
     *   - llm: true = enable LLM augmentation, false = skip (default from config)
     *   - language: OCR language code (default from config)
     *   - format: format of the file, when its extension does not tell (default: from the extension)
     *
     * @example $doc = DocumentManager::open('scan.pdf', ['ocr' => true, 'llm' => true]);
     * @example $doc = DocumentManager::open($_FILES['doc']['tmp_name'], ['format' => 'pdf']);
     */
    public static function open(string $filename, array $options = []): DocumentInterface
    {
        return self::applyOcr(self::parseFile($filename, $options), $options);
    }

    /**
     * Open multiple files in batch, running OCR in parallel across all documents.
     *
     * @param  string[] $filenames
     * @param  array{ocr?: bool|string, llm?: bool, language?: string, format?: Format|string} $options
     * @return DocumentInterface[]
     */
    public static function openBatch(array $filenames, array $options = []): array
    {
        $config = self::resolveConfig();
        $ocr = Cast::asMap($config['ocr'] ?? null);
        $ocrMode = $options['ocr'] ?? ($ocr['enabled'] ?? 'auto');
        $language = Cast::asString($options['language'] ?? $ocr['language'] ?? 'auto', 'auto');

        $documents = [];
        foreach ($filenames as $filename) {
            $documents[] = self::parseFile($filename, $options);
        }

        $work = self::prepareOcr($documents, $ocrMode, $config, $language);

        if ($work !== null) {
            [$ocrManager, $sectionsToProcess] = $work;
            self::processSections($sectionsToProcess, $ocrManager, $language, $config);
        }

        return $documents;
    }

    /* -------------------------------------------------------------
     | Save
     |------------------------------------------------------------- */

    /**
     * Sauvegarde un document dans le format spécifié.
     *
     * @param string|null $format Si null, utilise $document->getFormat()
     *
     * @example DocumentManager::save($doc, 'output.pdf', 'pdf');
     *
     * @throws RendererException when the document cannot be rendered or written
     * @throws \InvalidArgumentException when the format is unknown
     */
    public static function save(
        DocumentInterface $document,
        string $filename,
        Format|string|null $format = null,
    ): void {
        $format ??= $document->getFormat();
        $renderer = DocumentFactory::getRenderer($format);
        self::guardRenderer($format, static fn () => $renderer->save($document, $filename));
    }

    /* -------------------------------------------------------------
     | Render (string output without file)
     |------------------------------------------------------------- */

    /**
     * Rend un document dans le format spécifié et retourne le résultat en string.
     *
     * @example DocumentManager::renderAs($doc, 'md');
     *
     * @throws RendererException when the document cannot be rendered
     * @throws \InvalidArgumentException when the format is unknown
     */
    public static function renderAs(DocumentInterface $document, Format|string $format): string
    {
        $renderer = DocumentFactory::getRenderer($format);

        return self::guardRenderer($format, static fn (): string => $renderer->render($document));
    }

    /* -------------------------------------------------------------
     | Convert
     |------------------------------------------------------------- */

    /**
     * Raccourci : ouvre + convertit + sauvegarde.
     *
     * @example DocumentManager::convert('data.csv', 'output.pdf', 'pdf');
     */
    /**
     * @param array{ocr?: bool|string, llm?: bool, language?: string, format?: Format|string} $options
     */
    public static function convert(
        string $sourceFile,
        string $targetFile,
        Format|string $targetFormat,
        array $options = [],
    ): void {
        $document = self::open($sourceFile, $options);
        self::save($document, $targetFile, $targetFormat);
    }

    /* -------------------------------------------------------------
     | String I/O
     |------------------------------------------------------------- */

    /**
     * Parse un document depuis son contenu brut, sans fichier source.
     *
     * @param array{ocr?: bool|string, llm?: bool, language?: string} $options
     *
     * @example $doc = DocumentManager::openString('# Title', Format::MD);
     */
    public static function openString(string $content, Format|string $format, array $options = []): DocumentInterface
    {
        $extension = self::extensionOf($format);

        // Both checks come first: the extension ends the name of the file written below, and
        // a registered parser may accept anything, including a path out of the directory.
        if (strpbrk($extension, "/\\\0") !== false) {
            throw new \InvalidArgumentException("Aucun parser disponible pour l'extension : .{$extension}");
        }

        $parser = ParserFactory::getParserForExtension($extension);

        // The parsers read files. The content may be confidential and /tmp is
        // shared: it goes to a directory only this user can enter, under a
        // name nobody can guess.
        $name = 'paperdoc_' . bin2hex(random_bytes(16));
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $name;
        $tmp = $directory . DIRECTORY_SEPARATOR . $name . '.' . $extension;

        self::removeOnShutdown($tmp);

        try {
            if (! @mkdir($directory, 0700) || @file_put_contents($tmp, $content) !== strlen($content)) {
                throw new ParserException("Impossible d'écrire le fichier temporaire : {$tmp}");
            }

            $document = $parser->parse($tmp);
        } finally {
            self::removeTemporaryFile($tmp);
        }

        // Most parsers name a document without title after its file.
        if ($document->getTitle() === pathinfo($tmp, PATHINFO_FILENAME)) {
            $document->setTitle('');
        }

        // There is no source file. Front matter may claim one, which thumbnail() would open.
        if (isset($document->getMetadata()['source_file'])) {
            $document->setMetadata('source_file', '');
        }

        return self::applyOcr($document, $options);
    }

    /**
     * Convertit un contenu brut d'un format vers un autre, en mémoire.
     *
     * @param  array{ocr?: bool|string, llm?: bool, language?: string}  $options
     *
     * @example $html = DocumentManager::convertString('# Title', 'md', 'html');
     */
    public static function convertString(
        string $content,
        Format|string $from,
        Format|string $to,
        array $options = [],
    ): string {
        return self::renderAs(self::openString($content, $from, $options), $to);
    }

    /**
     * PHP skips `finally` when the script ends in a fatal error (memory limit,
     * execution time) or calls exit(); shutdown functions still run.
     */
    private static function removeOnShutdown(string $tmp): void
    {
        self::$temporaryFiles[$tmp] = true;

        if (! self::$removesTemporaryFilesOnShutdown) {
            self::$removesTemporaryFilesOnShutdown = true;
            register_shutdown_function(static function (): void {
                foreach (array_keys(self::$temporaryFiles) as $tmp) {
                    self::removeTemporaryFile($tmp);
                }
            });
        }
    }

    private static function removeTemporaryFile(string $tmp): void
    {
        @unlink($tmp);
        @rmdir(dirname($tmp));
        unset(self::$temporaryFiles[$tmp]);
    }

    public static function openJson(string $json): DocumentInterface
    {
        return Document::fromJson($json);
    }

    public static function toJson(DocumentInterface $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /* -------------------------------------------------------------
     | Thumbnail (dynamic)
     |------------------------------------------------------------- */

    /**
     * Get a thumbnail of the file the document was opened from or, failing
     * that, of the first image found in the document.
     * Always recomputes from current image data – no file saved.
     *
     * @return array{data: string, mimeType: string, width: int, height: int}|null
     */
    public static function thumbnail(
        DocumentInterface $document,
        int $maxWidth = ThumbnailGenerator::DEFAULT_WIDTH,
        int $maxHeight = ThumbnailGenerator::DEFAULT_HEIGHT,
        int $quality = ThumbnailGenerator::DEFAULT_QUALITY,
    ): ?array {
        return $document->getThumbnail($maxWidth, $maxHeight, $quality);
    }

    /**
     * Get a thumbnail as a data URI string (ready for <img src="...">).
     */
    public static function thumbnailDataUri(
        DocumentInterface $document,
        int $maxWidth = ThumbnailGenerator::DEFAULT_WIDTH,
        int $maxHeight = ThumbnailGenerator::DEFAULT_HEIGHT,
        int $quality = ThumbnailGenerator::DEFAULT_QUALITY,
    ): ?string {
        return $document->getThumbnailDataUri($maxWidth, $maxHeight, $quality);
    }

    /**
     * Get a thumbnail as a raw base64 string (no data URI prefix).
     */
    public static function thumbnailBase64(
        DocumentInterface $document,
        int $maxWidth = ThumbnailGenerator::DEFAULT_WIDTH,
        int $maxHeight = ThumbnailGenerator::DEFAULT_HEIGHT,
        int $quality = ThumbnailGenerator::DEFAULT_QUALITY,
    ): ?string {
        return $document->getThumbnailBase64($maxWidth, $maxHeight, $quality);
    }

    /* -------------------------------------------------------------
     | Renderer/Parser Registration
     |------------------------------------------------------------- */

    /**
     * @param class-string<\Paperdoc\Contracts\RendererInterface> $rendererClass
     */
    public static function registerRenderer(string $format, string $rendererClass): void
    {
        DocumentFactory::registerRenderer($format, $rendererClass);
    }

    public static function registerParser(\Paperdoc\Contracts\ParserInterface $parser): void
    {
        ParserFactory::registerParser($parser);
    }

    /* -------------------------------------------------------------
     | Parsers and renderers (internal)
     |------------------------------------------------------------- */

    /**
     * The document of a file, which remembers where it comes from: its
     * thumbnail is a picture of that file.
     *
     * @param array{format?: Format|string, ...} $options
     *
     * @throws \InvalidArgumentException when no parser reads the format
     */
    private static function parseFile(string $filename, array $options): DocumentInterface
    {
        $document = self::parserFor($filename, $options)->parse($filename);
        $document->setMetadata('source_file', realpath($filename) ?: $filename);

        if ($document instanceof Document && isset($options['format'])) {
            $document->setSourceFormat(ltrim(self::extensionOf($options['format']), '.'));
        }

        return $document;
    }

    /**
     * @param array{format?: Format|string, ...} $options
     *
     * @throws \InvalidArgumentException when no parser reads the format
     */
    private static function parserFor(string $filename, array $options): ParserInterface
    {
        if (! isset($options['format'])) {
            return ParserFactory::getParser($filename);
        }

        $extension = self::extensionOf($options['format']);
        $parser = ParserFactory::getParserForExtension($extension);

        // CsvParser goes by the name of the file, which says nothing here. On a
        // copy: the factory hands the same parser out for the files to come.
        return $parser instanceof CsvParser ? $parser->forExtension($extension) : $parser;
    }

    private static function extensionOf(Format|string $format): string
    {
        return $format instanceof Format ? $format->extension() : strtolower($format);
    }

    /**
     * Counterpart of the guard of the parsers: whatever a renderer did not
     * anticipate is reported as a RendererException carrying its cause.
     *
     * @template T
     *
     * @param  \Closure(): T $render
     * @return T
     */
    private static function guardRenderer(Format|string $format, \Closure $render): mixed
    {
        try {
            return $render();
        } catch (PaperdocException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw RendererException::forFormat(DocumentFactory::normalizeFormat($format), $e->getMessage(), $e);
        }
    }

    /* -------------------------------------------------------------
     | OCR + LLM Pipeline (internal)
     |------------------------------------------------------------- */

    /**
     * @param array{ocr?: bool|string, llm?: bool, language?: string, format?: Format|string} $options
     */
    private static function applyOcr(DocumentInterface $document, array $options): DocumentInterface
    {
        $config = self::resolveConfig();
        $ocr = Cast::asMap($config['ocr'] ?? null);
        $llm = Cast::asMap($config['llm'] ?? null);
        $ocrMode = $options['ocr'] ?? ($ocr['enabled'] ?? 'auto');
        $llmEnabled = $options['llm'] ?? ($llm['enabled'] ?? false);
        $language = Cast::asString($options['language'] ?? $ocr['language'] ?? 'auto', 'auto');

        $work = self::prepareOcr([$document], $ocrMode, $config, $language);

        if ($work === null) {
            return $document;
        }

        [$ocrManager, $sectionsToProcess] = $work;

        $llmAugmenter = Cast::asBool($llmEnabled) ? self::buildLlmAugmenter($config) : null;

        // Without LLM: batch all sections through the parallel pool
        if ($llmAugmenter === null) {
            self::processSections($sectionsToProcess, $ocrManager, $language, $config);
        } else {
            // With LLM: process sequentially (LLM calls can't be batched the same way)
            foreach ($sectionsToProcess as $section) {
                self::processSection($section, $ocrManager, $llmAugmenter, $language, $config);
            }
        }

        return $document;
    }

    /**
     * The sections to read with OCR and the manager to do it with, or null
     * when there is nothing to do.
     *
     * The OCR stack runs external commands as soon as it is set up. It is
     * therefore built last, once a section is known to need it: a document
     * without embedded picture opens at no cost, and on a host where PHP
     * may not start processes.
     *
     * @param  DocumentInterface[] $documents
     * @param  array<string, mixed> $config
     * @return array{OcrManager, non-empty-list<Section>}|null
     */
    private static function prepareOcr(array $documents, mixed $ocrMode, array $config, string $language): ?array
    {
        $automatic = $ocrMode === 'auto';

        if ($ocrMode !== true && ! $automatic) {
            return null;
        }

        $sections = [];
        foreach ($documents as $document) {
            foreach ($document->getSections() as $section) {
                if (self::holdsEmbeddedImage($section) && ! ($automatic && self::holdsOwnContent($section))) {
                    $sections[] = $section;
                }
            }
        }

        if ($sections === []) {
            return null;
        }

        $ocrManager = self::buildOcrManager($config, $language);

        if ($automatic) {
            $sections = array_values(array_filter($sections, $ocrManager->needsOcr(...)));
        }

        if ($sections === [] || ! $ocrManager->getProcessor()->isAvailable()) {
            return null;
        }

        return [$ocrManager, $sections];
    }

    private static function holdsEmbeddedImage(Section $section): bool
    {
        foreach ($section->getElements() as $element) {
            if ($element instanceof Image && $element->hasData()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the section holds anything a scanned page cannot hold.
     *
     * The recognised text replaces the whole section, and automatic mode is
     * only a guess: it may cost a page number, never a table, a list, a
     * heading… or a sentence lost among photographs. Listing what is allowed
     * rather than what is not keeps element types added later on the safe side.
     */
    private static function holdsOwnContent(Section $section): bool
    {
        $text = 0;

        foreach ($section->getElements() as $element) {
            if ($element instanceof Paragraph && $element->getStyle()?->getHeadingLevel() === null) {
                $text += mb_strwidth(trim($element->getPlainText()));

                if ($text > self::SCANNED_PAGE_MAX_TEXT) {
                    return true;
                }

                continue;
            }

            if (! $element instanceof Image
                && ! $element instanceof Bookmark
                && ! $element instanceof HorizontalRule
                && ! $element instanceof PageBreak
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the sections in parallel and replaces their content with the text found.
     *
     * @param non-empty-list<Section> $sections
     * @param array<string, mixed>    $config
     */
    private static function processSections(
        array $sections,
        OcrManager $ocrManager,
        string $language,
        array $config,
    ): void {
        $results = $ocrManager->processSections($sections, $language === 'auto' ? null : $language);

        foreach ($results as $idx => $ocrText) {
            if ($ocrText !== '') {
                self::applySectionFromOcrText($sections[$idx], $ocrText, self::marksUpStructure($ocrManager, $config));
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function processSection(
        Section $section,
        OcrManager $ocrManager,
        ?LlmAugmenterInterface $llmAugmenter,
        string $language,
        array $config,
    ): void {
        $ocrText = $ocrManager->processSection($section, $language === 'auto' ? null : $language);

        if ($ocrText === '' && $llmAugmenter === null) {
            return;
        }

        if ($llmAugmenter !== null) {
            $imagePath = self::extractFirstImagePath($section, $ocrManager);

            try {
                $structured = $llmAugmenter->structureDocument($ocrText, $imagePath, [
                    'language' => $language,
                ]);
            } finally {
                if ($imagePath !== null) {
                    @unlink($imagePath);
                }
            }

            self::applySectionFromStructured($section, $structured);
            $section->setMetadata('ocr_confidence', $structured['confidence']);
        } else {
            self::applySectionFromOcrText($section, $ocrText, self::marksUpStructure($ocrManager, $config));
        }

        $section->setMetadata('ocr_processed', true);
    }

    /**
     * Save the first embedded image to a temp file for LLM vision input.
     */
    private static function extractFirstImagePath(Section $section, OcrManager $ocrManager): ?string
    {
        foreach ($section->getElements() as $element) {
            if ($element instanceof Image && $element->hasData()) {
                return $ocrManager->saveImageToTemp($element);
            }
        }

        return null;
    }

    /**
     * @param array{title: string, paragraphs: string[], tables: array<int, string[][]>, confidence: float} $structured
     */
    private static function applySectionFromStructured(Section $section, array $structured): void
    {
        $section->clearElements();

        if ($structured['title'] !== '') {
            $section->addHeading($structured['title'], 1);
        }

        foreach ($structured['paragraphs'] as $text) {
            if (trim($text) !== '') {
                $section->addText($text);
            }
        }

        foreach ($structured['tables'] as $tableData) {
            if ($tableData === []) {
                continue;
            }

            $table = new Table();
            $isFirst = true;

            foreach ($tableData as $rowData) {
                $row = new TableRow();

                if ($isFirst) {
                    $row->setHeader();
                }

                foreach ($rowData as $cellText) {
                    $cell = new TableCell();
                    $cell->addElement(
                        (new Paragraph())->addRun(new TextRun($cellText))
                    );
                    $row->addCell($cell);
                }

                $table->addRow($row);
                $isFirst = false;
            }

            $section->addElement($table);
        }
    }

    /**
     * Whether the recognised text comes back as light Markdown.
     *
     * @param array<string, mixed> $config
     */
    private static function marksUpStructure(OcrManager $ocrManager, array $config): bool
    {
        $postProcessing = Cast::asMap(Cast::asMap($config['ocr'] ?? null)['post_processing'] ?? null);
        $structure = Cast::asMap($postProcessing['structure'] ?? null);

        if (! Cast::asBool($structure['emit_markdown'] ?? true, true)) {
            return false;
        }

        foreach ($ocrManager->getPipeline()?->getLayers() ?? [] as $layer) {
            if ($layer instanceof StructureDetector) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param bool $markedUp the text went through {@see StructureDetector}, which writes the titles
     *                       it recognises as Markdown headings of level 2 or 3: any other "#" was
     *                       read in the picture
     */
    private static function applySectionFromOcrText(Section $section, string $ocrText, bool $markedUp): void
    {
        $section->clearElements();

        foreach (preg_split('/\n{2,}/', $ocrText) ?: [] as $block) {
            $text = trim($block);

            if ($markedUp && preg_match('/^(#{2,3}) (.+)$/D', $text, $heading) === 1) {
                $section->addHeading($heading[2], strlen($heading[1]));
            } elseif ($text !== '') {
                $section->addText($text);
            }
        }

        $section->setMetadata('ocr_processed', true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveConfig(): array
    {
        if (function_exists('config')) {
            /** @var mixed $config */
            $config = config('paperdoc', []);

            return Cast::asMap($config);
        }

        $configPath = __DIR__ . '/../../config/paperdoc.php';

        if (file_exists($configPath)) {
            /** @var mixed $config */
            $config = require $configPath;

            return Cast::asMap($config);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function buildOcrManager(array $config, string $language): OcrManager
    {
        $ocrConfig = Cast::asMap($config['ocr'] ?? null);
        $tesseractConfig = Cast::asMap($ocrConfig['tesseract'] ?? null);

        $binary = Cast::asString($tesseractConfig['binary'] ?? null, 'tesseract');
        $rawOptions = $tesseractConfig['options'] ?? [];
        $options = [];
        if (is_array($rawOptions)) {
            foreach ($rawOptions as $option) {
                if (is_string($option)) {
                    $options[] = $option;
                }
            }
        }
        $minTextRatio = Cast::asFloat($ocrConfig['min_text_ratio'] ?? null, 0.1);

        $ppConfig = Cast::asMap($ocrConfig['post_processing'] ?? null);
        $pipeline = PipelineFactory::fromConfig($ppConfig);

        $poolSize = $ocrConfig['pool_size'] ?? 0;
        if ($poolSize === 'auto') {
            $poolSize = 0;
        }
        $processTimeout = Cast::asInt($ocrConfig['process_timeout'] ?? null, 60);

        $processor = new TesseractOcrProcessor($binary, $options);

        return new OcrManager(
            $processor,
            $language,
            $minTextRatio,
            $pipeline,
            Cast::asInt($poolSize),
            $processTimeout,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function buildLlmAugmenter(array $config): ?LlmAugmenterInterface
    {
        $llmConfig = Cast::asMap($config['llm'] ?? null);

        if (Cast::asString($llmConfig['api_key'] ?? null) === ''
            && Cast::asString($llmConfig['provider'] ?? null, 'openai') !== 'ollama'
        ) {
            return null;
        }

        return new LlmAugmenter($llmConfig);
    }
}
