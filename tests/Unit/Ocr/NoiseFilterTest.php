<?php

declare(strict_types=1);

namespace Paperdoc\Tests\Unit\Ocr;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Paperdoc\Ocr\OcrManager;

/**
 * Losing text is worse than keeping noise: whatever may be text must come out unchanged,
 * and only lines that cannot be are dropped.
 */
class NoiseFilterTest extends TestCase
{
    public function test_clean_lines_pass_unchanged(): void
    {
        $lines = [
            'Invoice for services rendered',
            '12/03/2024',
            '+33 1 23 45 67 89',
            'FR76 3000 6000 0112 3456 7890 189',
            'Page 3',
            '42',
            '5 €',
            '$ 300',
            '€ 1 250,00',
            '20 %',
            'TVA',
            'SNCF',
            'XIII',
            'Chapitre III',
            'Madame Anne-Marie Lemaire',
            'Mississippi',
            'Nonno Anna',
            'www.acme.fr',
            'contact@acme-corp.fr',
            'https://example.com/?a=1&b=2&c=3',
            'Dupont & Fils',
            'Smith & Sons & Co',
            'A modern government journal about the',
            'I hereby accept the terms of',
            '3 rue de la Paix, 75002 Paris',
            'le Président de la République a',
            'the Company shall deliver the goods to',
            'Chapter 5',
            'UK Government spending review',
            'Prix (HT) et taxes (TVA)',
            '(1) displays an appropriate notice',
            '(A suivre)',
            '(UK Government)',
            'a) Introduction',
            'b) Conditions de paiement [2]',
            'voir note (1)',
            'Loi du 6 janvier 1978 (2024)',
            'Réf #123',
            'n = 12',
            'age > 18',
            'Licence C++',
            '- Premier point',
            '• Deuxième point',
            '* Troisième point',
            '– Quatrième point',
            '« Le client »',
            '"I agree"',
            '"A modern approach"',
            '§ 3',
            'Introduction .......... 3',
            'Annexe ........................... 7',
            'Nom : ______________',
            'Signature : ____',
            'texte coupé [...]',
            'Schifffahrt',
            'Stilllegung der Anlage',
            'Szczęść Boże',
            'Sør-Trøndelag',
            'Tønder',
            'Krzysztof Brzęczyszczykiewicz',
            'Le terme est de trente semestres',
            'Les sels des dessous',
            'Счёт на оплату услуг',
            'Общая сумма к оплате за этот месяц',
            'Итого к оплате за март',
            'Договор',
            'Σύνολο προς πληρωμή',
            'Τιμολόγιο',
            'فاتورة ضريبية مبسطة',
            'المبلغ الإجمالي المستحق للدفع',
            'من',
            'חשבונית מס קבלה',
            '增值税专用发票开具说明',
            '增 值 税 专 用 发 票',
            '发票',
            '合计 金额',
            '請求書',
            'ご請求金額 12,000円',
            'कुल राशि देय',
            'ใบแจ้งหนี้',
            '세금계산서',
            'Հաշիվ ապրանքագիր',
            'ანგარიშფაქტურა',
            'Oui',
            'Non applicable',
            'Total : 5 €',
            'N° de facture : 2024-118',
            'Tel. 04.72.10.30.40',
            'Mme O\'Brien-Dubois',
            '10.0.12.254',
            'A4 210 x 297 mm',
            '50% de remise',
            'TOTAL TTC',
            '& Fils',
            '+ frais de port',
            'N° 5',
            '( voir annexe )',
            'pixels) generic paint programs or (for',
            '<name of author>',
            'Prix en $ US',
            'Montant : 1 250,00 €',
            'Le tableau doit commencer par « { ».',
            '< 5 ans',
            '> 100 kg',
            '~ 50 personnes',
            '= 345,00',
            'Nom | Prénom | Âge',
            'Total | 345,00',
            '(X) Oui ( ) Non',
            '[ ] Livré [x] Facturé',
            'Pa-na-ma',
            'Mô-ri-ta-ni-a',
            'Ê-ti-ô-pi-a',
        ];

        $altered = [];
        foreach ($lines as $line) {
            $cleaned = OcrManager::cleanOcrNoise($line);
            if ($cleaned !== $line) {
                $altered[$line] = $cleaned;
            }
        }

        $this->assertSame([], $altered);
    }

    /** @return array<string, array{string}> */
    public static function prose(): array
    {
        return [
            'English' => ['A copy of this agreement is attached to the invoice. I hereby accept the terms of the contract, as amended by the parties on 3 March 2024 (see annex 2), and I agree to pay the full amount within 30 days of receipt. The UK Government shall not be liable for any loss (direct or indirect) arising out of the use of the services. Smith & Sons will deliver the goods to the Company at 12 High Street, or at any other address given by it in writing.'],
            'French' => ["Le présent contrat a pour objet de définir les conditions dans lesquelles le prestataire s'engage à fournir au client les services décrits à l'annexe 1. La facture est payable à trente jours fin de mois, par virement bancaire sur le compte indiqué au bas de la facture. Madame la Directrice a signé le document en présence de Monsieur le Maire et de son adjoint. Fait à Lyon, le 12 mars 2024, en deux exemplaires (dont un pour chacune des parties)."],
            'German' => ['Der Auftragnehmer haftet nicht für Schäden, die durch höhere Gewalt entstanden sind. Die Rechnung ist innerhalb von 30 Tagen ohne Abzug zu zahlen. Bei Zahlungsverzug werden Zinsen in Höhe von 5 % über dem Basiszinssatz berechnet. Die Schifffahrt auf dem Rhein ist davon nicht betroffen.'],
            'Spanish' => ['El comité decidió que la situación requería más atención. ¿Quién firmó el contrato? La factura n.º 12 se pagará a 30 días de la fecha de emisión, según lo acordado entre la empresa y el cliente el 3 de mayo.'],
            'Polish' => ['Niniejsza umowa określa warunki świadczenia usług na rzecz klienta oraz zasady płatności. Szczegółowe przepisy znajdują się w załączniku nr 1 do umowy, który stanowi jej część.'],
            'Russian' => ['Настоящий договор определяет условия оказания услуг клиенту. Счёт подлежит оплате в течение 30 дней с момента его получения. Стороны несут ответственность в соответствии с законом.'],
            'Greek' => ['Η παρούσα σύμβαση καθορίζει τους όρους παροχής υπηρεσιών στον πελάτη. Το τιμολόγιο εξοφλείται εντός 30 ημερών από την παραλαβή του.'],
            'Arabic' => ['يحدد هذا العقد شروط تقديم الخدمات إلى العميل وفقا للملحق رقم واحد. يجب دفع الفاتورة خلال ثلاثين يوما من تاريخ استلامها من قبل العميل.'],
            'Hebrew' => ['חוזה זה קובע את תנאי מתן השירותים ללקוח בהתאם לנספח. יש לשלם את החשבונית תוך שלושים יום ממועד קבלתה על ידי הלקוח.'],
            'Hindi' => ['यह अनुबंध ग्राहक को सेवाएं प्रदान करने की शर्तें निर्धारित करता है। चालान का भुगतान प्राप्ति के तीस दिनों के भीतर किया जाना चाहिए।'],
        ];
    }

    #[DataProvider('prose')]
    public function test_wrapped_prose_loses_no_word(string $text): void
    {
        foreach ([32, 48, 80] as $width) {
            $lines = [''];
            foreach (explode(' ', $text) as $word) {
                $last = array_key_last($lines);
                if ($lines[$last] === '') {
                    $lines[$last] = $word;
                } elseif (mb_strlen($lines[$last] . ' ' . $word) <= $width) {
                    $lines[$last] .= ' ' . $word;
                } else {
                    $lines[] = $word;
                }
            }
            $page = implode("\n", $lines);

            $this->assertSame($page, OcrManager::cleanOcrNoise($page), "{$width} columns");
        }
    }

    /** What tesseract reads in logos, stamps, borders and scribbles. */
    public function test_garbage_is_removed(): void
    {
        $garbage = [
            'NDDODODOMONON',
            'OOOIOOOCOI',
            '|| ]] [[ == ##',
            'x| )( ]] 4 -- ..',
            'aaa bbb ccc ddd',
            'q w e r t y u',
            '~~~ *** ^^^ @@@',
            '--------',
            "\f",
            '3',
            '7 sc',
            '(— >',
            '¢ a Co',
            '/ Sy re',
            '~ “.¢',
            'XN i',
            '“\ jt \, XN 1',
            '0 > \\',
            'n /',
            'wrtzk]',
            'x | y | z',
            '| 1 | ] [ 2',
            '~ 4',
            '< (',
        ];

        $kept = array_filter($garbage, fn (string $line): bool => OcrManager::cleanOcrNoise($line) !== '');

        $this->assertSame([], $kept);
    }

    /** @return array<string, array{string, string}> */
    public static function edges(): array
    {
        return [
            'leading pipe'               => ['| Conditions de paiement', 'Conditions de paiement'],
            'leading symbols'            => ['~. Conditions de paiement', 'Conditions de paiement'],
            'unclosed bracket prefix'    => ['(G Conditions de paiement', 'Conditions de paiement'],
            'trailing pipe'              => ['Conditions de paiement |', 'Conditions de paiement'],
            'trailing pipe, glued'       => ['Conditions de paiement|', 'Conditions de paiement'],
            'trailing symbols and point' => ['Conditions de paiement ~ .', 'Conditions de paiement'],
        ];
    }

    #[DataProvider('edges')]
    public function test_noise_symbols_are_stripped_at_the_edges(string $line, string $expected): void
    {
        $this->assertSame($expected, OcrManager::cleanOcrNoise($line));
    }

    public function test_blank_lines_are_collapsed(): void
    {
        $this->assertSame("First line\n\nSecond line", OcrManager::cleanOcrNoise("\n\nFirst line\n\n|| ]]\n\n\nSecond line\n"));
    }
}
