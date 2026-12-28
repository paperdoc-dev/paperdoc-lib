<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Document\{Image, Section};
use Paperdoc\Ocr\{OcrManager, ProcessPool, TesseractOcrProcessor};

class LanguageDetectionTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            array_map(unlink(...), glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function texts(): array
    {
        return [
            'Spanish'                    => ['spa', 'La información de la reunión se envió después a la dirección. También se aprobó la resolución económica.'],
            'Spanish without accents'    => ['spa', 'El importe total de la factura se debe pagar en un plazo de treinta dias por transferencia.'],
            'Italian'                    => ['ita', "La società è stata costituita nel 2010. Perché l'attività è cresciuta più del previsto, la città ha deciso così."],
            'Portuguese'                 => ['por', 'A informação está disponível na página. Você também pode pedir a opinião técnica do serviço público.'],
            'French'                     => ['fra', 'La société a été créée en 2010. Le siège est situé à Paris, près de la gare.'],
            'French without sentences'   => ['fra', 'Désignation Quantité Prix unitaire Montant à régler'],
            'German'                     => ['deu', 'Die Größe der Straße wurde für die Prüfung geändert, über die Brücke führt ein Weg.'],
            'Polish'                     => ['pol', 'Niniejsza umowa określa warunki świadczenia usług na rzecz klienta oraz zasady płatności.'],
            'Romanian'                   => ['ron', 'Prezentul contract are ca obiect prestarea de servicii pentru client în condițiile descrise în anexa din contract.'],
            'Norwegian'                  => ['nor', 'Denne avtalen gjelder levering av tjenester til kunden og er bindende når den er signert.'],
            'English'                    => ['eng', 'The quarterly report was prepared for the board of directors.'],
            'English with foreign names' => ['eng', 'The café résumé of José Muñoz was sent to the board for approval, and it is attached.'],
            'no evidence at all'         => ['eng', 'Invoice 42 Total 300 Payment thirty days'],
            // The words of an address are those of no language.
            'English invoice with addresses' => ['eng', "ACME Corporation\nInvoice 2024-118\nsales@acme.com  www.acme.com\nCustomer: Globex, billing@globex.com\nPrinter 2 150.00 300.00\nTotal due 345.00"],
            'French invoice with addresses'  => ['fra', "FACTURE 2024-118\nSociété Dupont contact@dupont.com www.dupont.com\nClient : Martin martin@exemple.com\nDésignation Quantité Prix\nTotal TTC 345,00"],
            'German invoice with addresses'  => ['deu', "Rechnung Nr. 118\ninfo@firma.com www.firma.com\nKunde: Müller GmbH mueller@kunde.com\nBetrag zahlbar bis 30 Tage nach Erhalt der Rechnung"],
            'German invoice, one umlaut'     => ['deu', "Rechnung Nr. 118\nKunde: Müller GmbH\nMenge Preis Betrag\nDrucker 2 150,00"],
            'addresses misread by the engine' => ['eng', "INVOICE 2024-118\nsalesQacme.com www.acme.com\nCustomer: Globex, billingglobex.com\ncontacteodupont.com, infoOmueller.com.\nTotal due 345.00"],
            // One word repeated, or an article inside a name, is no evidence.
            'English bond schedule'          => ['eng', "Bond schedule\nPar value 1,000\nPar amount 5,000\nPar call 2029\nCoupon rate 5%"],
            'English with an acronym'        => ['eng', "MIT License\nCopyright MIT Press\nMIT Technology Review\nCambridge Massachusetts"],
            'English with Spanish places'    => ['eng', "Los Angeles, San Diego, Las Vegas, El Paso\nHotel del Coronado\nLa Jolla, Santa Fe, Los Alamos\nReservation list 2024"],
            'German nouns are no names'      => ['deu', "Die Rechnung\nDer Betrag\nDas Konto"],
            // What the "eng" model reads on such a page: accents are lost or come out as é.
            'Spanish sampled in English'    => ['spa', 'La informacion de la reunién se envio después a la direcci6n general.'],
            'Italian sampled in English'    => ['ita', 'La societa é stata costituita nel 2010 nella citta di Milano.'],
            'Portuguese sampled in English' => ['por', "A informacao esta disponivel na pagina principal do servico.\nVocé também pode pedir a opinido técnica."],
            'French sampled in English'     => ['fra', 'Le présent contrat a pour objet de définir les conditions dans lesquelles le prestataire livre.'],
        ];
    }

    #[DataProvider('texts')]
    public function test_language_of_latin_text(string $expected, string $text): void
    {
        $this->assertSame($expected, OcrManager::detectLanguageFromText($text));
    }

    /** @return array<string, array{list<string>, string, string}> */
    public static function installations(): array
    {
        $french = 'Le présent contrat a pour objet de définir les conditions dans lesquelles le client';

        return [
            'pack installed'              => [['eng', 'fra', 'osd'], $french, 'fra'],
            'stock install, English only' => [['eng', 'osd'], $french, 'eng'],
            'only another language'       => [['osd', 'deu'], $french, 'deu'],
            'no list, trust detection'    => [[], $french, 'fra'],
        ];
    }

    /** @param list<string> $installed */
    #[DataProvider('installations')]
    public function test_detected_language_is_one_the_engine_can_load(array $installed, string $sample, string $expected): void
    {
        $manager = new OcrManager($this->engine($installed, $sample));

        $this->assertSame([$sample], $manager->processSections([$this->scan()]));
        $this->assertSame($expected, $manager->getDetectedLanguage());
    }

    public function test_detected_script_is_checked_against_the_installed_packs(): void
    {
        $osd = 'Script: Cyrillic\nScript confidence: 9.1';

        $manager = new OcrManager($this->engine(['eng', 'osd', 'rus'], '', $osd));
        $this->assertSame('rus', $manager->resolveLanguage($this->scan()));

        $manager = new OcrManager($this->engine(['eng', 'osd'], '', $osd));
        $this->assertSame('eng', $manager->resolveLanguage($this->scan()));
    }

    public function test_language_chosen_by_the_caller_is_never_replaced(): void
    {
        $manager = new OcrManager($this->engine(['eng'], 'text'), 'fra');

        $this->assertSame('fra', $manager->resolveLanguage($this->scan()));
    }

    private function scan(): Section
    {
        $section = new Section('scan');
        $section->addElement(Image::fromData('png', 'image/png'));

        return $section;
    }

    /**
     * Stub that behaves like tesseract: -l fails unless the language is installed.
     *
     * @param list<string> $installed
     */
    private function engine(array $installed, string $text, string $osd = ''): TesseractOcrProcessor
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('exec') || ! ProcessPool::isSupported()) {
            $this->markTestSkipped('Needs a POSIX shell, exec() and proc_open().');
        }

        $this->dir ??= sys_get_temp_dir() . '/paperdoc_lang_' . bin2hex(random_bytes(6));
        if (! is_dir($this->dir)) {
            mkdir($this->dir);
        }

        $list = $installed === []
            ? 'exit 1'
            : sprintf('printf "List of available languages (%d):\n%s\n"', count($installed), implode('\n', $installed));
        $known = $installed === [] ? '*' : implode('|', $installed);

        $path = $this->dir . '/tesseract' . count(glob($this->dir . '/*') ?: []);
        file_put_contents($path, <<<SH
            #!/bin/sh
            case "\$*" in *--list-langs*) {$list}; exit;; *'--psm 0'*) printf "{$osd}\n"; exit;; esac
            case "\$4" in {$known}) echo "{$text}";; *) exit 1;; esac
            SH);
        chmod($path, 0755);

        return new TesseractOcrProcessor($path);
    }
}
