<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\PostProcessing\NgramScorer;

class NgramScorerTest extends TestCase
{
    private const CORPUS = "please review the following document before the meeting. the document is attached. "
        . "l'entreprise a signé le contrat. la société générale est une banque. le contrat de l'entreprise est signé. "
        . 'la porte est ouverte. ';

    /** @return array<string, array{string, string}> */
    public static function corrections(): array
    {
        return [
            'comma'             => ['the following docunent, before the meeting', 'the following document, before the meeting'],
            'brackets'          => ['the (docunent) is attached', 'the (document) is attached'],
            'quotes'            => ['the "docunent" is attached.', 'the "document" is attached.'],
            'single quotes'     => ["the 'docunent' is attached", "the 'document' is attached"],
            'digits'            => ['the docunent2024 is attached', 'the document2024 is attached'],
            'hyphen'            => ['the pre-docunent is attached', 'the pre-document is attached'],
            'capitals'          => ['the DOCUNENT, is attached', 'the DOCUMENT, is attached'],
            'elision'           => ["le contrat de l'entreprlse, est signé", "le contrat de l'entreprise, est signé"],
            'accented letter'   => ['la societé générale est une banque', 'la société générale est une banque'],
            'two in a line'     => ['the docunent, the docunent; attached', 'the document, the document; attached'],
        ];
    }

    #[DataProvider('corrections')]
    public function test_correction_replaces_the_letters_only(string $line, string $expected): void
    {
        $context = [];

        $this->assertSame($expected, $this->scorer()->process($line, $context));
        $this->assertNotSame([], $context['ngram_corrections'] ?? []);
    }

    /** @return array<string, array{string}> */
    public static function knownText(): array
    {
        return [
            'elision and comma'       => ["le contrat de l'entreprise, est signé"],
            'elision never seen'      => ["la société d'entreprise est une banque"],
            'typographic apostrophe'  => ['le contrat de l’entreprise, est signé'],
            'hyphenated known words'  => ['la porte-document est ouverte'],
        ];
    }

    #[DataProvider('knownText')]
    public function test_known_words_are_left_alone(string $line): void
    {
        $context = [];

        $this->assertSame($line, $this->scorer()->process($line, $context));
        $this->assertSame([], $context);
    }

    public function test_protected_words_are_left_alone(): void
    {
        $context = [];
        $scorer = $this->scorer()->setProtectedWords(['docunent' => 1]);

        $this->assertSame('the docunent, is attached', $scorer->process('the docunent, is attached', $context));
    }

    public function test_training_after_a_correction_is_taken_into_account(): void
    {
        $context = [];
        $scorer = $this->scorer();
        $this->assertSame('the invoise is attached', $scorer->process('the invoise is attached', $context));

        $scorer->train(str_repeat('the invoice is attached. ', 20));
        $this->assertSame('the invoice is attached', $scorer->process('the invoise is attached', $context));
    }

    public function test_saved_model_gives_the_same_corrections(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'pd_ngram_');
        $this->scorer()->saveModel($file);
        $loaded = NgramScorer::loadModel($file);
        unlink($file);

        $context = [];
        $this->assertSame('the (document) is attached', $loaded->process('the (docunent) is attached', $context));
    }

    private function scorer(): NgramScorer
    {
        $scorer = new NgramScorer();
        $scorer->train(str_repeat(self::CORPUS, 20));

        return $scorer;
    }
}
