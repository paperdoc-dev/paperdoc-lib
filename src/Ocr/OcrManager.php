<?php

declare(strict_types=1);

namespace Paperdoc\Ocr;

use Paperdoc\Contracts\DocumentElementInterface;
use Paperdoc\Contracts\OcrProcessorInterface;
use Paperdoc\Document\Blockquote;
use Paperdoc\Document\CodeBlock;
use Paperdoc\Document\Heading;
use Paperdoc\Document\Image;
use Paperdoc\Document\ListBlock;
use Paperdoc\Document\Paragraph;
use Paperdoc\Document\Section;
use Paperdoc\Document\Table;
use Paperdoc\Document\TableOfContents;
use Paperdoc\Document\TextZone;
use Paperdoc\Exceptions\PaperdocException;
use Paperdoc\Ocr\PostProcessing\PostProcessingPipeline;
use Paperdoc\Support\Cast;

class OcrManager
{
    private OcrProcessorInterface $processor;

    /** The processor, with $processTimeout applied to the calls that bypass the ProcessPool. */
    private OcrProcessorInterface $boundedProcessor;

    private string $language;

    private float $minTextRatio;

    private ?string $detectedLanguage = null;

    private ?PostProcessingPipeline $pipeline = null;

    private int $poolSize;

    private int $processTimeout;

    /**
     * Text a scanned page may hold in loose paragraphs (page number, running header), in
     * columns: a Han character says as much as two letters.
     */
    private const SCANNED_PAGE_MAX_TEXT = 60;

    private const SCRIPT_LANGUAGE_MAP = [
        'latin'      => 'eng',
        'arabic'     => 'ara',
        'cyrillic'   => 'rus',
        'han'        => 'chi_sim',
        'hangul'     => 'kor',
        'japanese'   => 'jpn',
        'devanagari' => 'hin',
        'greek'      => 'ell',
        'hebrew'     => 'heb',
        'thai'       => 'tha',
        'georgian'   => 'kat',
        'armenian'   => 'hye',
    ];

    /**
     * Frequent function words of the detectable languages, lower case and without accents.
     *
     * They identify a language where accents cannot: the first pass reads the page with the
     * "eng" model, which renders almost every accented letter as "é". Single letters are left
     * out, garbled text is full of them.
     *
     * @var array<string, string>
     */
    private const FUNCTION_WORDS = [
        'eng' => 'the and of to in is that for with was are by this be on as at from or an it which not have has',
        'fra' => 'le la les des du de et est une un dans pour que qui par sur au aux avec ce cette sont ne pas nous vous il en ou se sa son ses leur ete',
        'deu' => 'der die das und ist von zu den dem des ein eine einer mit auf fur uber im in nicht sich auch werden wird an als bei nach aus oder',
        'spa' => 'el la los las de del en un una que con por para su sus es se al como mas no lo esta este son fue tambien despues segun',
        'por' => 'os as do da dos das de em no na nos nas um uma que com por para se ao aos pelo pela mais foi ser como nao tambem ate voce sao',
        'ita' => 'il lo la le gli di del della dei delle degli nel nella al alla che un una per con non si da dal sono ha in come questo piu perche',
        'pol' => 'nie do na to jest od oraz przez dla po jak za ze sie jako przy tego lub',
        'ron' => 'de la cu pe nu in si din pentru un care sunt ca mai sau prin este se ale',
        'nor' => 'og er det en til av som ikke den har et de med for fra om ved pa',
    ];

    /**
     * Accented letters of each language: the one that accounts for most of the accents of a
     * text wins. Only decides when the function words do not (tables, headings, forms).
     * A letter that hardly occurs in a language is left out of its list ("ü" in French).
     *
     * @var array<string, string>
     */
    private const DIACRITICS = [
        'fra' => 'çéèêëàâùûîïôœæÿ',
        'deu' => 'äöüß',
        'spa' => 'áéíóúüñ¿¡',
        'por' => 'áâãàçéêíóôõú',
        'ita' => 'àèéìòù',
        'pol' => 'ąćęłńóśźż',
        'ron' => 'ăâîșțşţ',
        'nor' => 'åæø',
    ];

    private const UNACCENTED = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ă' => 'a', 'ą' => 'a',
        'ç' => 'c', 'ć' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ę' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ł' => 'l', 'ñ' => 'n', 'ń' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ś' => 's', 'ș' => 's', 'ş' => 's',
        'ț' => 't', 'ţ' => 't', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ź' => 'z', 'ż' => 'z',
    ];

    private const LATIN_VOWELS = '/[aeiouyàáâãäåæèéêëìíîïòóôõöøùúûüýÿœāăąēĕėęěĩīĭįıōŏőũūŭůűųŷơư\x{1EA0}-\x{1EF9}]/u';

    private const ROMAN_NUMERAL = '/^(?=[IVXLCDM])M{0,3}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})$/D';

    /** E-mail address or URL: their symbols and letter patterns are nothing like prose. */
    private const ADDRESS = '~[\p{L}\p{N}]@[\p{L}\p{N}.-]+\.\p{L}{2,}|https?://\S{3,}|\bwww\.\S+\.\S~iu';

    /** Whatever may be an address, its @ often misread: "salesQacme.com", "www.acme.com,". */
    private const ADDRESS_TOKEN = '~(?<!\S)\S*(?:@|://|[\p{L}\p{N}]\.\p{L}{2,})\S*~u';

    /**
     * @param OcrProcessorInterface $processor      OCR driver
     * @param string                $language        Language code or 'auto' for detection
     * @param float                 $minTextRatio    Threshold for scanned-page detection
     * @param int                   $poolSize        Max concurrent OCR processes (0 = auto-detect)
     * @param int                   $processTimeout  Timeout per OCR process in seconds (0 = no limit)
     */
    public function __construct(
        OcrProcessorInterface $processor,
        string $language = 'auto',
        float $minTextRatio = 0.1,
        ?PostProcessingPipeline $pipeline = null,
        int $poolSize = 0,
        int $processTimeout = 60,
    ) {
        $this->processor = $processor;
        $this->language = $language;
        $this->minTextRatio = $minTextRatio;
        $this->pipeline = $pipeline;
        $this->poolSize = $poolSize > 0 ? $poolSize : ProcessPool::detectCpuCores();
        $this->processTimeout = $processTimeout;
        $this->boundedProcessor = $processor instanceof TesseractOcrProcessor
            ? $processor->withTimeout($processTimeout)
            : $processor;
    }

    public function getProcessor(): OcrProcessorInterface
    {
        return $this->processor;
    }

    public function getDetectedLanguage(): ?string
    {
        return $this->detectedLanguage;
    }

    public function setPipeline(?PostProcessingPipeline $pipeline): void
    {
        $this->pipeline = $pipeline;
    }

    public function getPipeline(): ?PostProcessingPipeline
    {
        return $this->pipeline;
    }

    // ──────────────────────────────────────────────────────────────
    //  Scanned-page detection
    // ──────────────────────────────────────────────────────────────

    /**
     * Whether the section looks like a scanned page: pictures, and next to no text.
     *
     * The OCR text replaces the content of the section, so a table, a list, a heading or any
     * other block of real text rules a scan out, however many pictures surround it. So do
     * paragraphs that say more than a page number or a running header.
     */
    public function needsOcr(Section $section): bool
    {
        $elements = $section->getElements();

        if (empty($elements)) {
            return false;
        }

        $textCount = 0;
        $textWidth = 0;
        $imageCount = 0;

        foreach ($elements as $element) {
            if (self::isStructuredText($element)) {
                return false;
            }

            if ($element instanceof Paragraph) {
                $textCount++;
                $textWidth += mb_strwidth(trim($element->getPlainText()));
            } elseif ($element->getType() === 'image') {
                $imageCount++;
            }
        }

        if ($imageCount === 0 || $textWidth > self::SCANNED_PAGE_MAX_TEXT) {
            return false;
        }

        $total = count($elements);

        return ($textCount / $total) < $this->minTextRatio;
    }

    private static function isStructuredText(DocumentElementInterface $element): bool
    {
        if ($element instanceof Paragraph && $element->getStyle()?->getHeadingLevel() === null) {
            return false;
        }

        return self::holdsText($element);
    }

    private static function holdsText(DocumentElementInterface $element): bool
    {
        if ($element instanceof TableOfContents) {
            return true;
        }

        if ($element instanceof Paragraph || $element instanceof Heading) {
            return trim($element->getPlainText()) !== '';
        }

        if ($element instanceof CodeBlock) {
            return trim($element->getCode()) !== '';
        }

        $children = [];
        if ($element instanceof Table) {
            foreach ($element->getRows() as $row) {
                foreach ($row->getCells() as $cell) {
                    array_push($children, ...$cell->getElements());
                }
            }
        } elseif ($element instanceof ListBlock) {
            foreach ($element->getItems() as $item) {
                if (trim($item->getPlainText()) !== '') {
                    return true;
                }
                array_push($children, ...$item->getBlocks());
            }
        } elseif ($element instanceof Blockquote) {
            $children = $element->getElements();
        } elseif ($element instanceof TextZone) {
            $children = $element->getParagraphs();
        }

        foreach ($children as $child) {
            if (self::holdsText($child)) {
                return true;
            }
        }

        return false;
    }

    // ──────────────────────────────────────────────────────────────
    //  Language detection
    // ──────────────────────────────────────────────────────────────

    /**
     * Resolve the language to use for OCR.
     *
     * When configured as 'auto', the first image of the section is sampled:
     *   1. Script detection (Tesseract --psm 0) to identify the writing system
     *   2. For Latin script, a quick OCR pass + function words and diacritics
     *      narrow it down to a specific language (fra, deu, spa, …)
     *
     * A detected language the engine has no pack for is replaced by an installed one.
     */
    public function resolveLanguage(Section $section): string
    {
        if ($this->language !== 'auto') {
            return $this->language;
        }

        if ($this->detectedLanguage !== null) {
            return $this->detectedLanguage;
        }

        $firstImage = $this->findFirstImage($section);
        if ($firstImage === null) {
            $this->detectedLanguage = 'eng';

            return 'eng';
        }

        $tmpPath = $this->saveImageToTemp($firstImage);

        try {
            $this->detectedLanguage = $this->detectFromImage($tmpPath);
        } finally {
            @unlink($tmpPath);
        }

        return $this->detectedLanguage;
    }

    private function detectFromImage(string $imagePath): string
    {
        // Step 1: always run a Latin-based sample
        try {
            $sample = $this->sampleText($imagePath);
        } catch (OcrTimeoutException) {
            // Script detection would hang on the same image.
            return 'eng';
        }

        // Step 2: if sample has enough text, analyse diacritics to pick the language
        if (mb_strlen($sample) >= 20) {
            $detected = self::detectLanguageFromText($sample);

            // If a specific Latin language is identified, use it
            if ($detected !== 'eng') {
                return $this->installedLanguage($detected);
            }

            // Check if the sample looks like real Latin text
            $latinLetters = preg_match_all('/[a-zA-ZÀ-ÿ]/u', $sample);
            $totalLetters = preg_match_all('/\\p{L}/u', $sample);

            if ($totalLetters > 0 && $latinLetters / $totalLetters > 0.6) {
                return $this->installedLanguage('eng');
            }
        }

        // Step 3: OSD fallback for non-Latin scripts
        $scriptInfo = $this->boundedProcessor->detectScript($imagePath);
        $script = $scriptInfo['script'] ?? null;
        $confidence = $scriptInfo['confidence'] ?? 0.0;

        if ($script !== null && $confidence >= 5.0) {
            $normalized = strtolower($script);
            if (isset(self::SCRIPT_LANGUAGE_MAP[$normalized])) {
                return $this->installedLanguage(self::SCRIPT_LANGUAGE_MAP[$normalized]);
            }
        }

        return $this->installedLanguage('eng');
    }

    private function sampleText(string $imagePath): string
    {
        // 'eng' is almost universally available
        foreach (['eng', null] as $language) {
            try {
                return $this->boundedProcessor->recognize($imagePath, $language ?? $this->installedLanguage('eng'));
            } catch (OcrTimeoutException $e) {
                throw $e;
            } catch (\Throwable) {
                // Next language, then no sample at all
            }
        }

        return '';
    }

    /**
     * The language itself when the engine can load it, otherwise 'eng' or whatever is installed:
     * tesseract refuses to run with a missing pack, and the page would come back empty.
     */
    private function installedLanguage(string $language): string
    {
        $installed = $this->boundedProcessor instanceof TesseractOcrProcessor
            ? array_values(array_diff($this->boundedProcessor->availableLanguages(), ['osd', 'equ']))
            : [];

        if ($installed === [] || in_array($language, $installed, true)) {
            return $language;
        }

        return in_array('eng', $installed, true) ? 'eng' : $installed[0];
    }

    /**
     * Identify the Latin-script language of a text by its function words, or by its
     * diacritics when it has too few of them. Returns 'eng' without evidence.
     */
    public static function detectLanguageFromText(string $text): string
    {
        if (mb_strlen($text) < 10) {
            return 'eng';
        }

        // The words of an address belong to no language: "com" would be a Portuguese one.
        $text = Cast::asString(preg_replace(self::ADDRESS_TOKEN, ' ', $text), $text);

        return self::detectByFunctionWords($text) ?? self::detectByDiacritics(mb_strtolower($text));
    }

    private static function detectByFunctionWords(string $text): ?string
    {
        // An article that opens a name ("Los Angeles", "La Jolla") tells nothing about the text
        // around it. German is another matter: it capitalises every noun.
        $text = Cast::asString(preg_replace('/\b\p{Lu}\p{Ll}+(?=\h\p{Lu}\p{Ll})/u', '$0_', $text), $text);

        $languages = [];
        foreach (self::FUNCTION_WORDS as $language => $words) {
            foreach (explode(' ', $words) as $word) {
                $languages[$word][] = $language;
            }
        }

        // A word shared by several languages is worth proportionally less.
        $scores = [];
        $found = [];
        preg_match_all('/(\p{L}+)(_?)/u', strtr(mb_strtolower($text), self::UNACCENTED), $matches, PREG_SET_ORDER);
        foreach ($matches as [, $word, $opensName]) {
            foreach ($languages[$word] ?? [] as $language) {
                if ($opensName === '' || $language === 'deu') {
                    $scores[$language] = ($scores[$language] ?? 0.0) + 1 / count($languages[$word]);
                    $found[$language][$word] = true;
                }
            }
        }

        arsort($scores);
        $language = array_key_first($scores);
        [$best, $second] = [...array_values($scores), 0.0, 0.0];

        if ($language === null || $best < 1.5 || $best < 1.25 * $second) {
            return null;
        }

        // One word is not enough, however often it comes back: "Par value", "MIT License".
        return $language === 'eng' || count($found[$language] ?? []) >= 2 ? $language : null;
    }

    private static function detectByDiacritics(string $lower): string
    {
        $best = 'eng';
        $bestScore = 0;

        foreach (self::DIACRITICS as $language => $letters) {
            $score = (int) preg_match_all("/[{$letters}]/u", $lower);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $language;
            }
        }

        return $best;
    }

    // ──────────────────────────────────────────────────────────────
    //  Section / image processing
    // ──────────────────────────────────────────────────────────────

    /**
     * Run OCR on all embedded images in a section and return the combined text.
     *
     * When multiple images are found, they are processed in parallel
     * using a ProcessPool for significantly faster throughput.
     */
    public function processSection(Section $section, ?string $language = null): string
    {
        $language ??= $this->resolveLanguage($section);

        $images = [];
        foreach ($section->getElements() as $element) {
            if ($element instanceof Image && $element->hasData()) {
                $images[] = $element;
            }
        }

        if (empty($images)) {
            return '';
        }

        try {
            $texts = count($images) === 1
                ? [$this->processImage($images[0], $language)]
                : $this->processImagesParallel($images, $language);
        } catch (OcrTimeoutException) {
            // As in the pool: a page that takes too long has no text.
            $texts = [];
        }

        return $this->postProcess(
            implode("\n\n", array_filter($texts, fn (string $t) => $t !== '')),
            $language,
        );
    }

    /**
     * Process multiple sections in parallel using a single ProcessPool.
     *
     * All images from all sections are submitted to the pool at once,
     * then results are grouped back per section and post-processed.
     *
     * @param  list<Section> $sections
     * @return array<int, string> section index => processed text
     */
    public function processSections(array $sections, ?string $language = null): array
    {
        $language ??= $this->resolveLanguageFromSections($sections);

        $pool = new ProcessPool($this->poolSize, $this->processTimeout);
        $tmpPaths = [];
        /** @var array<int, list<string>> $sectionImageKeys */
        $sectionImageKeys = [];

        $jobId = 0;
        foreach ($sections as $sIdx => $section) {
            $sectionImageKeys[$sIdx] = [];

            foreach ($section->getElements() as $element) {
                if (! ($element instanceof Image) || ! $element->hasData()) {
                    continue;
                }

                $tmpPath = $this->saveImageToTemp($element);
                $tmpPaths[$jobId] = $tmpPath;
                $key = (string) $jobId;

                $pool->submit($this->processor->buildCommand($tmpPath, $language), $key);
                $sectionImageKeys[$sIdx][] = $key;
                $jobId++;
            }
        }

        if ($jobId === 0) {
            $empty = [];
            foreach (array_keys($sectionImageKeys) as $sIdx) {
                $empty[$sIdx] = '';
            }

            return $empty;
        }

        try {
            $results = $pool->run();
        } finally {
            foreach ($tmpPaths as $path) {
                @unlink($path);
            }
        }

        $output = [];
        foreach ($sectionImageKeys as $sIdx => $keys) {
            $texts = [];
            foreach ($keys as $key) {
                $text = $results[$key] ?? '';
                if ($text !== '') {
                    $texts[] = $text;
                }
            }

            $output[$sIdx] = $this->postProcess(implode("\n\n", $texts), $language);
        }

        return $output;
    }

    /**
     * Apply noise cleaning and post-processing pipeline.
     */
    private function postProcess(string $text, string $language): string
    {
        if ($text === '') {
            return '';
        }

        $cleaned = self::cleanOcrNoise($text);

        if ($this->pipeline !== null) {
            $context = ['language' => $language];
            $cleaned = $this->pipeline->process($cleaned, $context);
        }

        return $cleaned;
    }

    /**
     * Process multiple images in parallel using the ProcessPool.
     *
     * @param  Image[] $images
     * @return string[]
     */
    private function processImagesParallel(array $images, string $language): array
    {
        $pool = new ProcessPool($this->poolSize, $this->processTimeout);
        $tmpPaths = [];

        foreach ($images as $i => $image) {
            $tmpPath = $this->saveImageToTemp($image);
            $tmpPaths[$i] = $tmpPath;
            $cmd = $this->processor->buildCommand($tmpPath, $language);
            $pool->submit($cmd, (string) $i);
        }

        try {
            $results = $pool->run();
        } finally {
            foreach ($tmpPaths as $path) {
                @unlink($path);
            }
        }

        $ordered = [];
        for ($i = 0, $count = count($images); $i < $count; $i++) {
            $key = (string) $i;
            $ordered[] = array_key_exists($key, $results) ? $results[$key] : '';
        }

        return $ordered;
    }

    /**
     * Resolve language from the first image across multiple sections.
     *
     * @param list<Section> $sections
     */
    private function resolveLanguageFromSections(array $sections): string
    {
        if ($this->language !== 'auto') {
            return $this->language;
        }

        if ($this->detectedLanguage !== null) {
            return $this->detectedLanguage;
        }

        foreach ($sections as $section) {
            $firstImage = $this->findFirstImage($section);
            if ($firstImage !== null) {
                $tmpPath = $this->saveImageToTemp($firstImage);

                try {
                    $this->detectedLanguage = $this->detectFromImage($tmpPath);
                } finally {
                    @unlink($tmpPath);
                }

                return $this->detectedLanguage;
            }
        }

        $this->detectedLanguage = 'eng';

        return 'eng';
    }

    public function processImage(Image $image, ?string $language = null): string
    {
        if (! $image->hasData()) {
            return '';
        }

        $language ??= $this->language === 'auto' ? ($this->detectedLanguage ?? 'eng') : $this->language;
        $tmpPath = $this->saveImageToTemp($image);

        try {
            return $this->boundedProcessor->recognize($tmpPath, $language);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function saveImageToTemp(Image $image): string
    {
        $ext = match ($image->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/tiff' => 'tiff',
            'image/bmp'  => 'bmp',
            default      => 'png',
        };

        $tmpPath = sys_get_temp_dir() . '/paperdoc_ocr_' . uniqid() . '.' . $ext;

        if (file_put_contents($tmpPath, $image->getData()) === false) {
            throw new PaperdocException("Impossible d'écrire le fichier temporaire : {$tmpPath}");
        }

        return $tmpPath;
    }

    // ──────────────────────────────────────────────────────────────
    //  Generic noise filtering (language-agnostic)
    // ──────────────────────────────────────────────────────────────

    /**
     * Remove noise lines typically produced by OCR on logos,
     * stamps, signatures, borders and other graphical elements.
     *
     * Every heuristic here is purely statistical / structural —
     * no dictionaries, no bigram tables, no language-specific data.
     */
    public static function cleanOcrNoise(string $text): string
    {
        $lines = explode("\n", $text);
        $cleaned = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                $cleaned[] = '';

                continue;
            }

            if (self::isNoiseLine($trimmed)) {
                continue;
            }

            $cleaned[] = self::cleanLineEdges($trimmed);
        }

        $result = Cast::asString(preg_replace('/\n{3,}/', "\n\n", implode("\n", $cleaned)));

        return trim($result);
    }

    // ──────────────────────────────────────────────────────────────
    //  Noise detection — every check is language-agnostic
    // ──────────────────────────────────────────────────────────────

    private static function isNoiseLine(string $line): bool
    {
        if (preg_match(self::ADDRESS, $line) === 1) {
            return false;
        }

        // Dot leaders ("Annex ........ 7") and form blanks ("Name: ______") are layout, not noise
        $line = Cast::asString(preg_replace('/([.·…_-])(?:\s?\1){2,}/u', '$1', $line), $line);

        $letters = Cast::asString(preg_replace('/[^\p{L}]/u', '', $line));
        $letterCount = mb_strlen($letters);
        $lineLen = mb_strlen($line);
        $words = preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);

        // ── token fragmentation ─────────────────────────────────
        // Measured in letters: one-letter words are common next to long ones ("в соответствии с").
        // Not for caseless scripts: tesseract puts spaces between Han characters.
        if ($wordCount >= 4 && $letterCount > 0) {
            $singleLetterTokens = count(preg_grep('/^[\p{Lu}\p{Ll}]$/u', $words) ?: []);
            if ($singleLetterTokens / $letterCount > 0.4) {
                return true;
            }
        }

        $rest = self::withoutOrdinarySymbols($line);

        // ── structured numbers: dates, amounts, phone numbers, IBAN, page numbers ─
        if (self::isNumericContent($rest)) {
            return false;
        }

        // ── no actual word (3+ letters in a row, 2 in a caseless script, or "Pa-na-ma") ─
        $hasCaselessWord = preg_match('/\p{Lo}[\p{L}\p{M}\s]*\p{Lo}/u', $line) === 1;
        if (! $hasCaselessWord && preg_match('/[\p{L}\p{M}]{3,}|[\p{L}\p{M}]+(?:-[\p{L}\p{M}]+){2,}/u', $line) !== 1) {
            return true;
        }

        // ── letter density: garbled lines are symbol/digit-heavy ─
        $nonSpaceChars = mb_strlen(Cast::asString(preg_replace('/\s/u', '', $line)));
        $wordChars = (int) preg_match_all('/[\p{L}\p{M}]/u', $line);
        if ($nonSpaceChars > 0 && ($wordChars / $nonSpaceChars) < 0.4) {
            return true;
        }

        // ── character diversity (catches "NDDODODOMONON", "OOOIOOOCOI") ─
        if ($letterCount >= 5 && $letterCount <= 30) {
            $chars = mb_str_split(mb_strtolower($letters));
            $unique = count(array_unique($chars));

            if ($unique <= 5 && $unique / count($chars) < 1 / 3) {
                return true;
            }
        }

        // ── noise symbols (brackets, pipes, math, …) ────────────
        $symbolCount = preg_match_all('/[|()[\]<>{}+=&#@*^~\\\\]/u', $rest);
        if ($symbolCount >= 2 && $lineLen < 40) {
            return true;
        }
        if ($symbolCount >= 3) {
            return true;
        }

        // ── stray bracket glued to a letter in short lines ──────
        if ($lineLen < 30 && preg_match('/\p{L}\]/u', $rest) === 1 && $wordCount <= 5) {
            return true;
        }

        // ── short lines: every word must look like a natural word ─
        if ($lineLen < 25 && ! self::hasNaturalWords($line)) {
            return true;
        }

        // ── medium lines with many garbled tokens ───────────────
        if ($wordCount >= 4 && $lineLen < 50) {
            $garbled = 0;
            $checked = 0;
            foreach ($words as $w) {
                $clean = Cast::asString(preg_replace('/[^\p{L}]/u', '', $w));
                $wLen = mb_strlen($clean);
                if ($wLen < 3) {
                    continue;
                }
                $checked++;
                if (! self::isNaturalWord($clean)) {
                    $garbled++;
                }
            }
            if ($checked >= 3 && $garbled / $checked > 0.5) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lines whose information is in their digits: at least two of them (or one next to a
     * currency, percent, § or ° sign), no noise symbol, and little else than letters and digits.
     */
    private static function isNumericContent(string $line): bool
    {
        if (preg_match('/[|[\]<>{}=@^~\\\\]/u', $line) === 1) {
            return false;
        }

        if (preg_match('/\p{Nd}\s?[\p{Sc}%]|[\p{Sc}§№°º]\s?\p{Nd}/u', $line) === 1) {
            return true;
        }

        $digits = (int) preg_match_all('/\p{Nd}/u', $line);
        $alphanumeric = (int) preg_match_all('/[\p{L}\p{M}\p{N}]/u', $line);
        $nonSpaceChars = mb_strlen(Cast::asString(preg_replace('/\s/u', '', $line)));

        return $digits >= 2 && $alphanumeric / max(1, $nonSpaceChars) >= 0.6;
    }

    /**
     * The line without the symbols that belong to ordinary text: matched brackets around some
     * text, a parenthesis opened or closed on another line, "&", "+", "=", "*", "#" next to
     * words and numbers, pipes between the cells of a row, tick boxes, and the sign that opens
     * "< 5 years".
     */
    private static function withoutOrdinarySymbols(string $line): string
    {
        $text = '([^()[\]<>]*[\p{L}\p{N}…][^()[\]<>]*|\.)';

        do {
            $before = $line;
            $line = Cast::asString(
                preg_replace(["/\\({$text}\\)/u", "/\\[{$text}\\]/u", "/<{$text}>/u"], '$1', $line),
                $line,
            );
        } while ($line !== $before);

        return Cast::asString(preg_replace([
            '/(?<=[\p{L}\p{N}])\)(?=[\s\p{P}]|$)|(?<=\s|^)\((?=[\p{L}\p{N}])/u',
            '/(?<=[\p{L}\p{N}])\s?[&+=*]\s?(?=[\p{L}\p{N}])/u',
            '/(?<=\p{L})\+{1,2}(?=\s|$)|[#+](?=\p{N})/u',
            '/(?<=[\p{L}\p{M}\p{N}]{2})\s\|\s(?=[\p{L}\p{N}][\p{L}\p{M}\p{N}])/u',
            '/(?<=\s|^)(?:\(\s?[xX]?\s?\)|\[\s?[xX]?\s?\])\s?(?=\p{L}{2})/u',
            '/^[<>=~]\s?(?=\p{N}{2}|\p{N}\s\p{L}{3})/u',
        ], ' ', $line), $line);
    }

    // ──────────────────────────────────────────────────────────────
    //  Word naturalness (language-agnostic)
    //
    //  Real words in the Latin script share:
    //   • a mix of vowels and consonants
    //   • reasonable character diversity
    //   • no long runs of identical characters
    //
    //  Other scripts have no such vowel/consonant model here: only
    //  repetition gives a garbled word away.
    // ──────────────────────────────────────────────────────────────

    private static function isNaturalWord(string $word): bool
    {
        $lower = mb_strtolower($word);
        $len = mb_strlen($lower);

        if ($len < 3 || preg_match(self::ROMAN_NUMERAL, $word) === 1) {
            return true;
        }

        $diversity = count(array_unique(mb_str_split($lower))) / $len;

        // Consecutive identical characters (≥ 3); German compounds do hold three in a row
        if (preg_match('/(.)\1{2,}/u', $lower) === 1 && $diversity < 0.50) {
            return false;
        }

        if (preg_match('/[^\p{Latin}]/u', $lower) === 1) {
            return true;
        }

        $vowels = (int) preg_match_all(self::LATIN_VOWELS, $lower);

        // Words with no vowels or no consonants are suspicious, unless they are acronyms
        if ($vowels === 0 || $vowels === $len) {
            return $len <= 3 || ($len <= 5 && mb_strtoupper($word) === $word);
        }

        // Extreme vowel ratios are suspicious
        $vRatio = $vowels / $len;
        if ($vRatio < 0.10 || $vRatio > 0.90) {
            return false;
        }

        // Low character diversity within the word
        return $len < 4 || $diversity >= 1 / 3;
    }

    /**
     * Check if a line has at least one word that looks like natural language.
     */
    private static function hasNaturalWords(string $line): bool
    {
        $lineLen = mb_strlen($line);
        $words = preg_split('/\s+/u', $line) ?: [];
        $checked = 0;
        $natural = 0;

        foreach ($words as $w) {
            $clean = Cast::asString(preg_replace('/[^\p{L}]/u', '', $w));
            if (mb_strlen($clean) < 3 && preg_match('/\p{Lo}/u', $clean) !== 1) {
                continue;
            }
            $checked++;
            if (self::isNaturalWord($clean)) {
                $natural++;
            }
        }

        if ($checked === 0) {
            return false;
        }

        if ($lineLen < 15) {
            return $natural >= $checked;
        }

        return $natural > 0;
    }

    // ──────────────────────────────────────────────────────────────
    //  Edge cleaning — strip OCR artefacts at line boundaries
    //
    //  Symbols only: a letter or a digit at the edge of a line is far
    //  more often a word ("A copy…", "3 rue…", "…the terms of") than
    //  a margin artefact.
    // ──────────────────────────────────────────────────────────────

    private static function cleanLineEdges(string $line): string
    {
        // Leading parenthesized uppercase prefix "(G ", "(A " that is never closed
        $line = Cast::asString(preg_replace('/^\(\p{Lu}{1,2}\s+(?![^(]*\))/u', '', $line), $line);
        // Leading 1-3 noise symbols + space; bullets, dashes, « », &, +, currency and § are text,
        // and so are a tick box and the sign of "< 5 years" or "~ 50 people"
        $line = Cast::asString(preg_replace('/^(?![<>=~]\s?\p{N}|\[\s\])(?:[|\\\\\/[\]{}<>)=~^_`´¨¬¦\'".,:;!?]|\((?![^(]*\))){1,3}\s+/u', '', $line), $line);

        // Garbled prefix before a valid capitalised word in long lines
        if (mb_strlen($line) > 30) {
            $line = self::stripGarbledPrefix($line);
        }

        // Trailing noise symbols standing on their own but not quoted, and pipes wherever they are glued
        $line = Cast::asString(preg_replace('/(?:(?<![«“„"\s])\s+[|\\\\[\]{}<>~^=_(]{1,2}|\s*\|{1,2})(?:\s+\p{P}{1,2})?$/u', '', $line), $line);

        return trim($line);
    }

    /**
     * If the line starts with short garbled tokens followed by a valid
     * capitalised word, drop the garbled prefix.
     */
    private static function stripGarbledPrefix(string $line): string
    {
        return Cast::asString(
            preg_replace_callback(
                '/^((?:\S{1,8}\s+){2,5})(\\p{Lu}\\p{Ll}{3,})/u',
                function (array $m): string {
                    $tokens = preg_split('/\s+/', trim(Cast::asString($m[1]))) ?: [];
                    $garbled = 0;
                    $checked = 0;

                    foreach ($tokens as $tok) {
                        $clean = Cast::asString(preg_replace('/[^\\p{L}]/u', '', $tok));
                        $len = mb_strlen($clean);

                        if ($len === 0) {
                            continue;
                        }
                        if ($len <= 2) {
                            continue; // skip short function words in any language
                        }

                        $checked++;

                        if (! self::isNaturalWord($clean)) {
                            $garbled++;
                        }
                    }

                    if ($checked >= 2 && $garbled / $checked >= 0.6) {
                        return Cast::asString($m[2]);
                    }

                    return Cast::asString($m[0]);
                },
                $line,
            ),
            $line,
        );
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    private function findFirstImage(Section $section): ?Image
    {
        foreach ($section->getElements() as $element) {
            if ($element instanceof Image && $element->hasData()) {
                return $element;
            }
        }

        return null;
    }
}
