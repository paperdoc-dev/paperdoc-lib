<?php

declare(strict_types=1);

namespace Paperdoc\Support\Pdf;

/**
 * What the character codes of a simple (single-byte) font stand for when
 * the font has no ToUnicode CMap: ISO 32000-1 §9.6.6 gives each code a
 * glyph name — through a named encoding, an array of /Differences, or the
 * encoding built into the font — and §9.10.2 gives each glyph name a
 * character through the Adobe Glyph List.
 *
 * The code tables are those of annex D; the glyph names are the part of
 * the Adobe Glyph List (BSD-3-Clause, Adobe) that single-byte fonts use —
 * Latin, Greek, Cyrillic, Hebrew, Arabic, punctuation, mathematics — plus
 * the names of the TeX symbol fonts the list does not have.
 *
 * @internal
 */
final class SimpleFontEncoding
{
    /**
     * Encoding name → first code of a run → the characters of the run.
     * Codes 0x20–0x7E that are absent stand for the ASCII character.
     */
    private const TABLES = [
        'StandardEncoding' => [
            0x27 => '’',
            0x60 => '‘',
            0xA1 => '¡¢£⁄¥ƒ§¤\'“«‹›ﬁﬂ',
            0xB1 => '–†‡·',
            0xB6 => '¶•‚„”»…‰',
            0xBF => '¿',
            0xC1 => '`´ˆ˜¯˘˙¨',
            0xCA => '˚¸',
            0xCD => '˝˛ˇ—',
            0xE1 => 'Æ',
            0xE3 => 'ª',
            0xE8 => 'ŁØŒº',
            0xF1 => 'æ',
            0xF5 => 'ı',
            0xF8 => 'łøœß',
        ],
        'MacRomanEncoding' => [
            0x80 => "ÄÅÇÉÑÖÜáàâäãåçéèêëíìîïñóòôöõúùûü†°¢£§•¶ß®©™´¨≠ÆØ∞±≤≥¥µ∂∑∏π∫ªºΩæø¿¡¬√ƒ≈∆«»…\u{A0}ÀÃÕŒœ–—“”‘’÷◊ÿŸ⁄¤‹›ﬁﬂ‡·‚„‰ÂÊÁËÈÍÎÏÌÓÔ",
            0xF1 => 'ÒÚÛÙıˆ˜¯˘˙˚¸˝˛ˇ',
        ],
        'WinAnsiEncoding' => [
            0x80 => '€',
            0x82 => '‚ƒ„…†‡ˆ‰Š‹Œ',
            0x8E => 'Ž',
            0x91 => '‘’“”•–—˜™š›œ',
            0x9E => "žŸ\u{A0}¡¢£¤¥¦§¨©ª«¬\u{AD}®¯°±²³´µ¶·¸¹º»¼½¾¿ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖ×ØÙÚÛÜÝÞßàáâãäåæçèéêëìíîïðñòóôõö÷øùúûüýþÿ",
        ],
        'Symbol' => [
            0x22 => '∀',
            0x24 => '∃',
            0x27 => '∋',
            0x2A => '∗',
            0x2D => '−',
            0x40 => '≅ΑΒΧ∆ΕΦΓΗΙϑΚΛΜΝΟΠΘΡΣΤΥςΩΞΨΖ',
            0x5C => '∴',
            0x5E => '⊥',
            0x60 => '‾αβχδεφγηιϕκλµνοπθρστυϖωξψζ',
            0x7E => '∼',
            0xA0 => '€ϒ′≤⁄∞ƒ♣♦♥♠↔←↑→↓°±″≥×∝∂•÷≠≡≈…⏐⎯↵ℵℑℜ℘⊗⊕∅∩∪⊃⊇⊄⊂⊆∈∉∠∇®©™∏√⋅¬∧∨⇔⇐⇑⇒⇓◊〈®©™∑⎛⎜⎝⎡⎢⎣⎧⎨⎩⎪',
            0xF1 => '〉∫⌠⎮⌡⎞⎟⎠⎤⎥⎦⎫⎬⎭',
        ],
        'ZapfDingbats' => [
            0x21 => '✁✂✃✄☎✆✇✈✉☛☞✌✍✎✏✐✑✒✓✔✕✖✗✘✙✚✛✜✝✞✟✠✡✢✣✤✥✦✧★✩✪✫✬✭✮✯✰✱✲✳✴✵✶✷✸✹✺✻✼✽✾✿❀❁❂❃❄❅❆❇❈❉❊❋●❍■❏❐❑❒▲▼◆❖◗❘❙❚❛❜❝❞',
            0x80 => '❨❩❪❫❬❭❮❯❰❱❲❳❴❵',
            0xA1 => '❡❢❣❤❥❦❧♣♦♥♠①②③④⑤⑥⑦⑧⑨⑩❶❷❸❹❺❻❼❽❾❿➀➁➂➃➄➅➆➇➈➉➊➋➌➍➎➏➐➑➒➓➔→↔↕➘➙➚➛➜➝➞➟➠➡➢➣➤➥➦➧➨➩➪➫➬➭➮➯',
            0xF1 => '➱➲➳➴➵➶➷➸➹➺➻➼➽➾',
        ],
    ];

    /**
     * Glyphs read as the letters they join: a search for "office" has to
     * find the word whether or not the font has an "ffi" glyph.
     */
    private const LIGATURES = [
        'ff' => 'ff', 'fi' => 'fi', 'fl' => 'fl', 'ffi' => 'ffi', 'ffl' => 'ffl', 'longst' => 'st',
        'Germandbls' => 'SS', 'compwordmark' => '', 'cwm' => '',
    ];

    /** Unicode presentation forms the code tables use for the same ligatures. */
    private const PRESENTATION_FORMS = ['ﬁ' => 'fi', 'ﬂ' => 'fl'];

    /**
     * @var array<string, array<int, string>> encoding name → code → UTF-8 text
     */
    private static array $tables = [];

    /**
     * @var array<string, int>|null glyph name → code point
     */
    private static ?array $glyphs = null;

    /**
     * Characters of a named encoding (/WinAnsiEncoding, /MacRomanEncoding,
     * /StandardEncoding) or of the encoding built into the standard Symbol
     * and ZapfDingbats fonts.
     *
     * @return array<int, string>|null code → UTF-8 text, null when the name is unknown
     */
    public static function table(string $name): ?array
    {
        if (isset(self::$tables[$name])) {
            return self::$tables[$name];
        }

        if (! isset(self::TABLES[$name])) {
            return null;
        }

        $table = [];

        for ($code = 0x20; $code <= 0x7E; $code++) {
            $table[$code] = chr($code);
        }

        foreach (self::TABLES[$name] as $first => $run) {
            foreach (mb_str_split($run, 1, 'UTF-8') as $i => $char) {
                $table[$first + $i] = self::PRESENTATION_FORMS[$char] ?? $char;
            }
        }

        return self::$tables[$name] = $table;
    }

    /**
     * Text a glyph name stands for, by the rules of the Adobe Glyph List
     * specification: `f_f_i` joins components, `a.sc` is a variant of `a`,
     * `uni20AC` and `u1F600` spell the code point.
     *
     * @return string|null null when the name says nothing about the character
     *                     (`g123`, `.notdef`)
     */
    public static function glyphText(string $name): ?string
    {
        $dot = strpos($name, '.');
        $base = $dot === false ? $name : substr($name, 0, $dot);

        if ($base === '') {
            return null;
        }

        $text = '';

        foreach (explode('_', $base) as $component) {
            $piece = self::componentText($component);

            if ($piece === null) {
                return null;
            }

            $text .= $piece;
        }

        return $text;
    }

    private static function componentText(string $name): ?string
    {
        if (isset(self::LIGATURES[$name])) {
            return self::LIGATURES[$name];
        }

        $glyphs = self::glyphs();

        if (isset($glyphs[$name])) {
            return self::char($glyphs[$name]);
        }

        if (preg_match('/^uni((?:[0-9A-F]{4})+)$/', $name, $m) === 1) {
            $text = '';

            foreach (str_split($m[1], 4) as $unit) {
                $text .= self::char((int) hexdec($unit)) ?? '';
            }

            return $text === '' ? null : $text;
        }

        if (preg_match('/^u([0-9A-F]{4,6})$/', $name, $m) === 1) {
            return self::char((int) hexdec($m[1]));
        }

        // Variants with a name of their own: old-style and raised figures,
        // small capitals, the sizes of a TeX delimiter.
        if (preg_match('/^(.+?)(?:oldstyle|small|superior|inferior|(?:text|display|[bB]igg?)(?:v\d)?)$/', $name, $m) === 1
            && isset($glyphs[$m[1]])) {
            return self::char($glyphs[$m[1]]);
        }

        return null;
    }

    private static function char(int $codePoint): ?string
    {
        $char = $codePoint > 0 && $codePoint <= 0x10FFFF ? mb_chr($codePoint, 'UTF-8') : false;

        return $char === false ? null : $char;
    }

    /**
     * @return array<string, int>
     */
    private static function glyphs(): array
    {
        if (self::$glyphs !== null) {
            return self::$glyphs;
        }

        $glyphs = [];

        foreach (preg_split('/\s+/', self::GLYPH_NAMES) ?: [] as $entry) {
            [$codePoint, $names] = explode(':', $entry, 2);

            foreach (explode(',', $names) as $name) {
                $glyphs[$name] = (int) hexdec($codePoint);
            }
        }

        return self::$glyphs = $glyphs;
    }

    /** Code point (hex) → the glyph names that stand for it. */
    private const GLYPH_NAMES = <<<'NAMES'
        20:space,spacehackarabic 21:exclam 22:quotedbl 23:numbersign 24:dollar 25:percent 26:ampersand 27:quotesingle
        28:parenleft 29:parenright 2A:asterisk 2B:plus 2C:comma 2D:hyphen 2E:period 2F:slash 30:zero 31:one 32:two
        33:three 34:four 35:five 36:six 37:seven 38:eight 39:nine 3A:colon 3B:semicolon 3C:less 3D:equal 3E:greater
        3F:question 40:at 41:A 42:B 43:C 44:D 45:E 46:F 47:G 48:H 49:I 4A:J 4B:K 4C:L 4D:M 4E:N 4F:O 50:P 51:Q 52:R
        53:S 54:T 55:U 56:V 57:W 58:X 59:Y 5A:Z 5B:bracketleft 5C:backslash 5D:bracketright 5E:asciicircum
        5F:underscore 60:grave 61:a 62:b 63:c 64:d 65:e 66:f 67:g 68:h 69:i 6A:j 6B:k 6C:l 6D:m 6E:n 6F:o 70:p 71:q
        72:r 73:s 74:t 75:u 76:v 77:w 78:x 79:y 7A:z 7B:braceleft 7C:bar,verticalbar 7D:braceright 7E:asciitilde
        7F:controlDEL A0:nbspace,nonbreakingspace A1:exclamdown A2:cent A3:sterling A4:currency A5:yen A6:brokenbar
        A7:section A8:dieresis A9:copyright,copyrightsans,copyrightserif,circlecopyrt AA:ordfeminine AB:guillemotleft
        AC:logicalnot AD:sfthyphen,softhyphen AE:registered,registersans,registerserif AF:macron,overscore B0:degree
        B1:plusminus B2:twosuperior B3:threesuperior B4:acute B5:mu,mu1 B6:paragraph B7:middot,periodcentered
        B8:cedilla B9:onesuperior BA:ordmasculine BB:guillemotright BC:onequarter BD:onehalf BE:threequarters
        BF:questiondown C0:Agrave C1:Aacute C2:Acircumflex C3:Atilde C4:Adieresis C5:Aring C6:AE C7:Ccedilla C8:Egrave
        C9:Eacute CA:Ecircumflex CB:Edieresis CC:Igrave CD:Iacute CE:Icircumflex CF:Idieresis D0:Eth D1:Ntilde
        D2:Ograve D3:Oacute D4:Ocircumflex D5:Otilde D6:Odieresis D7:multiply D8:Oslash D9:Ugrave DA:Uacute
        DB:Ucircumflex DC:Udieresis DD:Yacute DE:Thorn DF:germandbls E0:agrave E1:aacute E2:acircumflex E3:atilde
        E4:adieresis E5:aring E6:ae E7:ccedilla E8:egrave E9:eacute EA:ecircumflex EB:edieresis EC:igrave ED:iacute
        EE:icircumflex EF:idieresis F0:eth F1:ntilde F2:ograve F3:oacute F4:ocircumflex F5:otilde F6:odieresis
        F7:divide F8:oslash F9:ugrave FA:uacute FB:ucircumflex FC:udieresis FD:yacute FE:thorn FF:ydieresis
        100:Amacron 101:amacron 102:Abreve 103:abreve 104:Aogonek 105:aogonek 106:Cacute 107:cacute 108:Ccircumflex
        109:ccircumflex 10A:Cdot,Cdotaccent 10B:cdot,cdotaccent 10C:Ccaron 10D:ccaron 10E:Dcaron 10F:dcaron
        110:Dcroat,Dslash 111:dcroat,dmacron 112:Emacron 113:emacron 114:Ebreve 115:ebreve 116:Edot,Edotaccent
        117:edot,edotaccent 118:Eogonek 119:eogonek 11A:Ecaron 11B:ecaron 11C:Gcircumflex 11D:gcircumflex 11E:Gbreve
        11F:gbreve 120:Gdot,Gdotaccent 121:gdot,gdotaccent 122:Gcedilla,Gcommaaccent 123:gcedilla,gcommaaccent
        124:Hcircumflex 125:hcircumflex 126:Hbar 127:hbar 128:Itilde 129:itilde 12A:Imacron 12B:imacron 12C:Ibreve
        12D:ibreve 12E:Iogonek 12F:iogonek 130:Idot,Idotaccent 131:dotlessi 132:IJ 133:ij 134:Jcircumflex
        135:jcircumflex 136:Kcedilla,Kcommaaccent 137:kcedilla,kcommaaccent 138:kgreenlandic 139:Lacute 13A:lacute
        13B:Lcedilla,Lcommaaccent 13C:lcedilla,lcommaaccent 13D:Lcaron 13E:lcaron 13F:Ldot,Ldotaccent
        140:ldot,ldotaccent 141:Lslash 142:lslash 143:Nacute 144:nacute 145:Ncedilla,Ncommaaccent
        146:ncedilla,ncommaaccent 147:Ncaron 148:ncaron 149:napostrophe,quoterightn 14A:Eng 14B:eng 14C:Omacron
        14D:omacron 14E:Obreve 14F:obreve 150:Odblacute,Ohungarumlaut 151:odblacute,ohungarumlaut 152:OE 153:oe
        154:Racute 155:racute 156:Rcedilla,Rcommaaccent 157:rcedilla,rcommaaccent 158:Rcaron 159:rcaron 15A:Sacute
        15B:sacute 15C:Scircumflex 15D:scircumflex 15E:Scedilla 15F:scedilla 160:Scaron 161:scaron
        162:Tcedilla,Tcommaaccent 163:tcedilla,tcommaaccent 164:Tcaron 165:tcaron 166:Tbar 167:tbar 168:Utilde
        169:utilde 16A:Umacron 16B:umacron 16C:Ubreve 16D:ubreve 16E:Uring 16F:uring 170:Udblacute,Uhungarumlaut
        171:udblacute,uhungarumlaut 172:Uogonek 173:uogonek 174:Wcircumflex 175:wcircumflex 176:Ycircumflex
        177:ycircumflex 178:Ydieresis 179:Zacute 17A:zacute 17B:Zdot,Zdotaccent 17C:zdot,zdotaccent 17D:Zcaron
        17E:zcaron 17F:longs,slong 180:bstroke 181:Bhook 182:Btopbar 183:btopbar 184:Tonesix 185:tonesix 186:Oopen
        187:Chook 188:chook 189:Dafrican 18A:Dhook 18B:Dtopbar 18C:dtopbar 18D:deltaturned 18E:Ereversed 18F:Schwa
        190:Eopen 191:Fhook 192:florin 193:Ghook 194:Gammaafrican 195:hv 196:Iotaafrican 197:Istroke 198:Khook
        199:khook 19A:lbar 19B:lambdastroke 19C:Mturned 19D:Nhookleft 19E:nlegrightlong 19F:Ocenteredtilde 1A0:Ohorn
        1A1:ohorn 1A2:Oi 1A3:oi 1A4:Phook 1A5:phook 1A6:yr 1A7:Tonetwo 1A8:tonetwo 1A9:Esh 1AA:eshreversedloop
        1AB:tpalatalhook 1AC:Thook 1AD:thook 1AE:Tretroflexhook 1AF:Uhorn 1B0:uhorn 1B1:Upsilonafrican 1B2:Vhook
        1B3:Yhook 1B4:yhook 1B5:Zstroke 1B6:zstroke 1B7:Ezh 1B8:Ezhreversed 1B9:ezhreversed 1BA:ezhtail 1BB:twostroke
        1BC:Tonefive 1BD:tonefive 1BE:glottalinvertedstroke 1BF:wynn 1C0:clickdental 1C1:clicklateral
        1C2:clickalveolar 1C3:clickretroflex 1C4:DZcaron 1C5:Dzcaron 1C6:dzcaron 1C7:LJ 1C8:Lj 1C9:lj 1CA:NJ 1CB:Nj
        1CC:nj 1CD:Acaron 1CE:acaron 1CF:Icaron 1D0:icaron 1D1:Ocaron 1D2:ocaron 1D3:Ucaron 1D4:ucaron
        1D5:Udieresismacron 1D6:udieresismacron 1D7:Udieresisacute 1D8:udieresisacute 1D9:Udieresiscaron
        1DA:udieresiscaron 1DB:Udieresisgrave 1DC:udieresisgrave 1DD:eturned 1DE:Adieresismacron 1DF:adieresismacron
        1E0:Adotmacron 1E1:adotmacron 1E2:AEmacron 1E3:aemacron 1E4:Gstroke 1E5:gstroke 1E6:Gcaron 1E7:gcaron
        1E8:Kcaron 1E9:kcaron 1EA:Oogonek 1EB:oogonek 1EC:Oogonekmacron 1ED:oogonekmacron 1EE:Ezhcaron 1EF:ezhcaron
        1F0:jcaron 1F1:DZ 1F2:Dz 1F3:dz 1F4:Gacute 1F5:gacute 1FA:Aringacute 1FB:aringacute 1FC:AEacute 1FD:aeacute
        1FE:Oslashacute,Ostrokeacute 1FF:oslashacute,ostrokeacute 200:Adblgrave 201:adblgrave 202:Ainvertedbreve
        203:ainvertedbreve 204:Edblgrave 205:edblgrave 206:Einvertedbreve 207:einvertedbreve 208:Idblgrave
        209:idblgrave 20A:Iinvertedbreve 20B:iinvertedbreve 20C:Odblgrave 20D:odblgrave 20E:Oinvertedbreve
        20F:oinvertedbreve 210:Rdblgrave 211:rdblgrave 212:Rinvertedbreve 213:rinvertedbreve 214:Udblgrave
        215:udblgrave 216:Uinvertedbreve 217:uinvertedbreve 218:Scommaaccent 219:scommaaccent 237:dotlessj 250:aturned
        251:ascript 252:ascriptturned 253:bhook 254:oopen 255:ccurl 256:dtail 257:dhook 258:ereversed 259:schwa
        25A:schwahook 25B:eopen 25C:eopenreversed 25D:eopenreversedhook 25E:eopenreversedclosed 25F:jdotlessstroke
        260:ghook 261:gscript 263:gammalatinsmall 264:ramshorn 265:hturned 266:hhook 267:henghook 268:istroke
        269:iotalatin 26B:lmiddletilde 26C:lbelt 26D:lhookretroflex 26E:lezh 26F:mturned 270:mlonglegturned 271:mhook
        272:nhookleft 273:nhookretroflex 275:obarred 277:omegalatinclosed 278:philatin 279:rturned 27A:rlonglegturned
        27B:rhookturned 27C:rlongleg 27D:rhook 27E:rfishhook 27F:rfishhookreversed 281:Rsmallinverted 282:shook
        283:esh 284:dotlessjstrokehook 285:eshsquatreversed 286:eshcurl 287:tturned 288:tretroflexhook 289:ubar
        28A:upsilonlatin 28B:vhook 28C:vturned 28D:wturned 28E:yturned 290:zretroflexhook 291:zcurl 292:ezh
        293:ezhcurl 294:glottalstop 295:glottalstopreversed 296:glottalstopinverted 297:cstretched 298:bilabialclick
        29A:eopenclosed 29B:Gsmallhook 29D:jcrossedtail 29E:kturned 2A0:qhook 2A1:glottalstopstroke
        2A2:glottalstopstrokereversed 2A3:dzaltone 2A4:dezh 2A5:dzcurl 2A6:ts 2A7:tesh 2A8:tccurl 2B0:hsuperior
        2B1:hhooksuperior 2B2:jsuperior 2B4:rturnedsuperior 2B5:rhookturnedsuperior 2B6:Rsmallinvertedsuperior
        2B7:wsuperior 2B8:ysuperior 2B9:primemod 2BA:dblprimemod 2BB:commaturnedmod 2BC:afii57929,apostrophemod
        2BD:afii64937,commareversedmod 2BE:ringhalfright 2BF:ringhalfleft 2C0:glottalstopmod
        2C1:glottalstopreversedmod 2C2:arrowheadleftmod 2C3:arrowheadrightmod 2C4:arrowheadupmod 2C5:arrowheaddownmod
        2C6:circumflex 2C7:caron 2C8:verticallinemod 2C9:firsttonechinese 2CA:secondtonechinese 2CB:fourthtonechinese
        2CC:verticallinelowmod 2CD:macronlowmod 2CE:gravelowmod 2CF:acutelowmod 2D0:colontriangularmod
        2D1:colontriangularhalfmod 2D2:ringhalfrightcentered 2D3:ringhalfleftcentered 2D4:uptackmod 2D5:downtackmod
        2D6:plusmod 2D7:minusmod 2D8:breve 2D9:dotaccent 2DA:ring 2DB:ogonek 2DC:ilde,tilde 2DD:hungarumlaut
        2DE:rhotichookmod 2E0:gammasuperior 2E3:xsuperior 2E4:glottalstopreversedsuperior 2E5:tonebarextrahighmod
        2E6:tonebarhighmod 2E7:tonebarmidmod 2E8:tonebarlowmod 2E9:tonebarextralowmod 300:gravecmb,gravecomb
        301:acutecmb,acutecomb 302:circumflexcmb 303:tildecmb,tildecomb 304:macroncmb 305:overlinecmb 306:brevecmb
        307:dotaccentcmb 308:dieresiscmb 309:hookcmb,hookabovecomb 30A:ringcmb 30B:hungarumlautcmb 30C:caroncmb
        30D:verticallineabovecmb 30E:dblverticallineabovecmb 30F:dblgravecmb 310:candrabinducmb 311:breveinvertedcmb
        312:commaturnedabovecmb 313:commaabovecmb 314:commareversedabovecmb 315:commaaboverightcmb 316:gravebelowcmb
        317:acutebelowcmb 318:lefttackbelowcmb 319:righttackbelowcmb 31A:leftangleabovecmb 31B:horncmb
        31C:ringhalfleftbelowcmb 31D:uptackbelowcmb 31E:downtackbelowcmb 31F:plusbelowcmb 320:minusbelowcmb
        321:hookpalatalizedbelowcmb 322:hookretroflexbelowcmb 323:dotbelowcmb,dotbelowcomb 324:dieresisbelowcmb
        325:ringbelowcmb 326:commaaccent 327:cedillacmb 328:ogonekcmb 329:verticallinebelowcmb 32A:bridgebelowcmb
        32B:dblarchinvertedbelowcmb 32C:caronbelowcmb 32D:circumflexbelowcmb 32E:brevebelowcmb
        32F:breveinvertedbelowcmb 330:tildebelowcmb 331:macronbelowcmb 332:lowlinecmb 333:dbllowlinecmb
        334:tildeoverlaycmb 335:strokeshortoverlaycmb 336:strokelongoverlaycmb 337:solidusshortoverlaycmb
        338:negationslash,soliduslongoverlaycmb 339:ringhalfrightbelowcmb 33A:bridgeinvertedbelowcmb
        33B:squarebelowcmb 33C:seagullbelowcmb 33D:xabovecmb 33E:tildeverticalcmb 33F:dbloverlinecmb 340:gravetonecmb
        341:acutetonecmb 342:perispomenigreekcmb 343:koroniscmb 344:dialytikatonoscmb 345:ypogegrammenigreekcmb
        360:tildedoublecmb 361:breveinverteddoublecmb 374:numeralsigngreek 375:numeralsignlowergreek 37A:ypogegrammeni
        37E:questiongreek 384:tonos 385:dieresistonos,dialytikatonos 386:Alphatonos 387:anoteleia 388:Epsilontonos
        389:Etatonos 38A:Iotatonos 38C:Omicrontonos 38E:Upsilontonos 38F:Omegatonos 390:iotadieresistonos 391:Alpha
        392:Beta 393:Gamma 394:Deltagreek 395:Epsilon 396:Zeta 397:Eta 398:Theta 399:Iota 39A:Kappa 39B:Lambda 39C:Mu
        39D:Nu 39E:Xi 39F:Omicron 3A0:Pi 3A1:Rho 3A3:Sigma 3A4:Tau 3A5:Upsilon 3A6:Phi 3A7:Chi 3A8:Psi 3A9:Omegagreek
        3AA:Iotadieresis 3AB:Upsilondieresis 3AC:alphatonos 3AD:epsilontonos 3AE:etatonos 3AF:iotatonos
        3B0:upsilondieresistonos 3B1:alpha 3B2:beta 3B3:gamma 3B4:delta 3B5:epsilon 3B6:zeta 3B7:eta 3B8:theta
        3B9:iota 3BA:kappa 3BB:lambda 3BC:mugreek 3BD:nu 3BE:xi 3BF:omicron 3C0:pi 3C1:rho 3C2:sigma1,sigmafinal
        3C3:sigma 3C4:tau 3C5:upsilon 3C6:phi 3C7:chi 3C8:psi 3C9:omega 3CA:iotadieresis 3CB:upsilondieresis
        3CC:omicrontonos 3CD:upsilontonos 3CE:omegatonos 3D0:betasymbolgreek 3D1:theta1,thetasymbolgreek
        3D2:Upsilon1,Upsilonhooksymbol 3D3:Upsilonacutehooksymbolgreek 3D4:Upsilondieresishooksymbolgreek
        3D5:phi1,phisymbolgreek 3D6:pi1,omega1,pisymbolgreek 3DA:Stigmagreek 3DC:Digammagreek 3DE:Koppagreek
        3E0:Sampigreek 3E2:Sheicoptic 3E3:sheicoptic 3E4:Feicoptic 3E5:feicoptic 3E6:Kheicoptic 3E7:kheicoptic
        3E8:Horicoptic 3E9:horicoptic 3EA:Gangiacoptic 3EB:gangiacoptic 3EC:Shimacoptic 3ED:shimacoptic 3EE:Deicoptic
        3EF:deicoptic 3F0:kappasymbolgreek 3F1:rho1,rhosymbolgreek 3F2:sigmalunatesymbolgreek 3F3:yotgreek
        3F5:epsilon1 401:afii10023,Iocyrillic 402:afii10051,Djecyrillic 403:afii10052,Gjecyrillic
        404:Ecyrillic,afii10053 405:afii10054,Dzecyrillic 406:Icyrillic,afii10055 407:afii10056,Yicyrillic
        408:afii10057,Jecyrillic 409:afii10058,Ljecyrillic 40A:afii10059,Njecyrillic 40B:afii10060,Tshecyrillic
        40C:afii10061,Kjecyrillic 40E:afii10062,Ushortcyrillic 40F:afii10145,Dzhecyrillic 410:Acyrillic,afii10017
        411:afii10018,Becyrillic 412:afii10019,Vecyrillic 413:afii10020,Gecyrillic 414:afii10021,Decyrillic
        415:afii10022,Iecyrillic 416:afii10024,Zhecyrillic 417:afii10025,Zecyrillic 418:afii10026,Iicyrillic
        419:afii10027,Iishortcyrillic 41A:afii10028,Kacyrillic 41B:afii10029,Elcyrillic 41C:afii10030,Emcyrillic
        41D:afii10031,Encyrillic 41E:Ocyrillic,afii10032 41F:afii10033,Pecyrillic 420:afii10034,Ercyrillic
        421:afii10035,Escyrillic 422:afii10036,Tecyrillic 423:Ucyrillic,afii10037 424:afii10038,Efcyrillic
        425:afii10039,Khacyrillic 426:afii10040,Tsecyrillic 427:afii10041,Checyrillic 428:afii10042,Shacyrillic
        429:afii10043,Shchacyrillic 42A:afii10044,Hardsigncyrillic 42B:afii10045,Yericyrillic
        42C:afii10046,Softsigncyrillic 42D:afii10047,Ereversedcyrillic 42E:afii10048,IUcyrillic
        42F:afii10049,IAcyrillic 430:acyrillic,afii10065 431:afii10066,becyrillic 432:afii10067,vecyrillic
        433:afii10068,gecyrillic 434:afii10069,decyrillic 435:afii10070,iecyrillic 436:afii10072,zhecyrillic
        437:afii10073,zecyrillic 438:afii10074,iicyrillic 439:afii10075,iishortcyrillic 43A:afii10076,kacyrillic
        43B:afii10077,elcyrillic 43C:afii10078,emcyrillic 43D:afii10079,encyrillic 43E:afii10080,ocyrillic
        43F:afii10081,pecyrillic 440:afii10082,ercyrillic 441:afii10083,escyrillic 442:afii10084,tecyrillic
        443:afii10085,ucyrillic 444:afii10086,efcyrillic 445:afii10087,khacyrillic 446:afii10088,tsecyrillic
        447:afii10089,checyrillic 448:afii10090,shacyrillic 449:afii10091,shchacyrillic 44A:afii10092,hardsigncyrillic
        44B:afii10093,yericyrillic 44C:afii10094,softsigncyrillic 44D:afii10095,ereversedcyrillic
        44E:afii10096,iucyrillic 44F:afii10097,iacyrillic 451:afii10071,iocyrillic 452:afii10099,djecyrillic
        453:afii10100,gjecyrillic 454:afii10101,ecyrillic 455:afii10102,dzecyrillic 456:afii10103,icyrillic
        457:afii10104,yicyrillic 458:afii10105,jecyrillic 459:afii10106,ljecyrillic 45A:afii10107,njecyrillic
        45B:afii10108,tshecyrillic 45C:afii10109,kjecyrillic 45E:afii10110,ushortcyrillic 45F:afii10193,dzhecyrillic
        460:Omegacyrillic 461:omegacyrillic 462:afii10146,Yatcyrillic 463:afii10194,yatcyrillic 464:Eiotifiedcyrillic
        465:eiotifiedcyrillic 466:Yuslittlecyrillic 467:yuslittlecyrillic 468:Yuslittleiotifiedcyrillic
        469:yuslittleiotifiedcyrillic 46A:Yusbigcyrillic 46B:yusbigcyrillic 46C:Yusbigiotifiedcyrillic
        46D:yusbigiotifiedcyrillic 46E:Ksicyrillic 46F:ksicyrillic 470:Psicyrillic 471:psicyrillic
        472:afii10147,Fitacyrillic 473:afii10195,fitacyrillic 474:afii10148,Izhitsacyrillic
        475:afii10196,izhitsacyrillic 476:Izhitsadblgravecyrillic 477:izhitsadblgravecyrillic 478:Ukcyrillic
        479:ukcyrillic 47A:Omegaroundcyrillic 47B:omegaroundcyrillic 47C:Omegatitlocyrillic 47D:omegatitlocyrillic
        47E:Otcyrillic 47F:otcyrillic 480:Koppacyrillic 481:koppacyrillic 482:thousandcyrillic 483:titlocyrilliccmb
        484:palatalizationcyrilliccmb 485:dasiapneumatacyrilliccmb 486:psilipneumatacyrilliccmb
        490:afii10050,Gheupturncyrillic 491:afii10098,gheupturncyrillic 492:Ghestrokecyrillic 493:ghestrokecyrillic
        494:Ghemiddlehookcyrillic 495:ghemiddlehookcyrillic 496:Zhedescendercyrillic 497:zhedescendercyrillic
        498:Zedescendercyrillic 499:zedescendercyrillic 49A:Kadescendercyrillic 49B:kadescendercyrillic
        49C:Kaverticalstrokecyrillic 49D:kaverticalstrokecyrillic 49E:Kastrokecyrillic 49F:kastrokecyrillic
        4A0:Kabashkircyrillic 4A1:kabashkircyrillic 4A2:Endescendercyrillic 4A3:endescendercyrillic 4A4:Enghecyrillic
        4A5:enghecyrillic 4A6:Pemiddlehookcyrillic 4A7:pemiddlehookcyrillic 4A8:Haabkhasiancyrillic
        4A9:haabkhasiancyrillic 4AA:Esdescendercyrillic 4AB:esdescendercyrillic 4AC:Tedescendercyrillic
        4AD:tedescendercyrillic 4AE:Ustraightcyrillic 4AF:ustraightcyrillic 4B0:Ustraightstrokecyrillic
        4B1:ustraightstrokecyrillic 4B2:Hadescendercyrillic 4B3:hadescendercyrillic 4B4:Tetsecyrillic
        4B5:tetsecyrillic 4B6:Chedescendercyrillic 4B7:chedescendercyrillic 4B8:Cheverticalstrokecyrillic
        4B9:cheverticalstrokecyrillic 4BA:Shhacyrillic 4BB:shhacyrillic 4BC:Cheabkhasiancyrillic
        4BD:cheabkhasiancyrillic 4BE:Chedescenderabkhasiancyrillic 4BF:chedescenderabkhasiancyrillic
        4C0:palochkacyrillic 4C1:Zhebrevecyrillic 4C2:zhebrevecyrillic 4C3:Kahookcyrillic 4C4:kahookcyrillic
        4C7:Enhookcyrillic 4C8:enhookcyrillic 4CB:Chekhakassiancyrillic 4CC:chekhakassiancyrillic 4D0:Abrevecyrillic
        4D1:abrevecyrillic 4D2:Adieresiscyrillic 4D3:adieresiscyrillic 4D4:Aiecyrillic 4D5:aiecyrillic
        4D6:Iebrevecyrillic 4D7:iebrevecyrillic 4D8:Schwacyrillic 4D9:afii10846,schwacyrillic
        4DA:Schwadieresiscyrillic 4DB:schwadieresiscyrillic 4DC:Zhedieresiscyrillic 4DD:zhedieresiscyrillic
        4DE:Zedieresiscyrillic 4DF:zedieresiscyrillic 4E0:Dzeabkhasiancyrillic 4E1:dzeabkhasiancyrillic
        4E2:Imacroncyrillic 4E3:imacroncyrillic 4E4:Idieresiscyrillic 4E5:idieresiscyrillic 4E6:Odieresiscyrillic
        4E7:odieresiscyrillic 4E8:Obarredcyrillic 4E9:obarredcyrillic 4EA:Obarreddieresiscyrillic
        4EB:obarreddieresiscyrillic 4EE:Umacroncyrillic 4EF:umacroncyrillic 4F0:Udieresiscyrillic
        4F1:udieresiscyrillic 4F2:Uhungarumlautcyrillic 4F3:uhungarumlautcyrillic 4F4:Chedieresiscyrillic
        4F5:chedieresiscyrillic 4F8:Yerudieresiscyrillic 4F9:yerudieresiscyrillic 5B0:afii57799 5B1:afii57801
        5B2:afii57800 5B3:afii57802 5B4:afii57793 5B5:afii57794 5B6:afii57795 5B7:afii57798 5B8:afii57797
        5B9:afii57806 5BB:afii57796 5BC:afii57807 5BD:afii57839 5BE:afii57645 5BF:afii57841 5C0:afii57842
        5C1:afii57804 5C2:afii57803 5C3:afii57658 5D0:afii57664 5D1:afii57665 5D2:afii57666 5D3:afii57667
        5D4:afii57668 5D5:afii57669 5D6:afii57670 5D7:afii57671 5D8:afii57672 5D9:afii57673 5DA:afii57674
        5DB:afii57675 5DC:afii57676 5DD:afii57677 5DE:afii57678 5DF:afii57679 5E0:afii57680 5E1:afii57681
        5E2:afii57682 5E3:afii57683 5E4:afii57684 5E5:afii57685 5E6:afii57686 5E7:afii57687 5E8:afii57688
        5E9:afii57689 5EA:afii57690 5F0:afii57716 5F1:afii57717 5F2:afii57718 60C:afii57388 61B:afii57403
        61F:afii57407 621:afii57409 622:afii57410 623:afii57411 624:afii57412 625:afii57413 626:afii57414
        627:afii57415 628:afii57416 629:afii57417 62A:afii57418 62B:afii57419 62C:afii57420 62D:afii57421
        62E:afii57422 62F:afii57423 630:afii57424 631:afii57425 632:afii57426 633:afii57427 634:afii57428
        635:afii57429 636:afii57430 637:afii57431 638:afii57432 639:afii57433 63A:afii57434 640:afii57440
        641:afii57441 642:afii57442 643:afii57443 644:afii57444 645:afii57445 646:afii57446 647:afii57470
        648:afii57448 649:afii57449 64A:afii57450 64B:afii57451 64C:afii57452 64D:afii57453 64E:afii57454
        64F:afii57455 650:afii57456 651:afii57457 652:afii57458 660:afii57392 661:afii57393 662:afii57394
        663:afii57395 664:afii57396 665:afii57397 666:afii57398 667:afii57399 668:afii57400 669:afii57401
        66A:afii57381 66D:afii63167 679:afii57511 67E:afii57506 686:afii57507 688:afii57512 691:afii57513
        698:afii57508 6A4:afii57505 6AF:afii57509 6BA:afii57514 6D2:afii57519 6D5:afii57534 1E00:Aringbelow
        1E01:aringbelow 1E02:Bdotaccent 1E03:bdotaccent 1E04:Bdotbelow 1E05:bdotbelow 1E06:Blinebelow 1E07:blinebelow
        1E08:Ccedillaacute 1E09:ccedillaacute 1E0A:Ddotaccent 1E0B:ddotaccent 1E0C:Ddotbelow 1E0D:ddotbelow
        1E0E:Dlinebelow 1E0F:dlinebelow 1E10:Dcedilla 1E11:dcedilla 1E12:Dcircumflexbelow 1E13:dcircumflexbelow
        1E14:Emacrongrave 1E15:emacrongrave 1E16:Emacronacute 1E17:emacronacute 1E18:Ecircumflexbelow
        1E19:ecircumflexbelow 1E1A:Etildebelow 1E1B:etildebelow 1E1C:Ecedillabreve 1E1D:ecedillabreve 1E1E:Fdotaccent
        1E1F:fdotaccent 1E20:Gmacron 1E21:gmacron 1E22:Hdotaccent 1E23:hdotaccent 1E24:Hdotbelow 1E25:hdotbelow
        1E26:Hdieresis 1E27:hdieresis 1E28:Hcedilla 1E29:hcedilla 1E2A:Hbrevebelow 1E2B:hbrevebelow 1E2C:Itildebelow
        1E2D:itildebelow 1E2E:Idieresisacute 1E2F:idieresisacute 1E30:Kacute 1E31:kacute 1E32:Kdotbelow 1E33:kdotbelow
        1E34:Klinebelow 1E35:klinebelow 1E36:Ldotbelow 1E37:ldotbelow 1E38:Ldotbelowmacron 1E39:ldotbelowmacron
        1E3A:Llinebelow 1E3B:llinebelow 1E3C:Lcircumflexbelow 1E3D:lcircumflexbelow 1E3E:Macute 1E3F:macute
        1E40:Mdotaccent 1E41:mdotaccent 1E42:Mdotbelow 1E43:mdotbelow 1E44:Ndotaccent 1E45:ndotaccent 1E46:Ndotbelow
        1E47:ndotbelow 1E48:Nlinebelow 1E49:nlinebelow 1E4A:Ncircumflexbelow 1E4B:ncircumflexbelow 1E4C:Otildeacute
        1E4D:otildeacute 1E4E:Otildedieresis 1E4F:otildedieresis 1E50:Omacrongrave 1E51:omacrongrave 1E52:Omacronacute
        1E53:omacronacute 1E54:Pacute 1E55:pacute 1E56:Pdotaccent 1E57:pdotaccent 1E58:Rdotaccent 1E59:rdotaccent
        1E5A:Rdotbelow 1E5B:rdotbelow 1E5C:Rdotbelowmacron 1E5D:rdotbelowmacron 1E5E:Rlinebelow 1E5F:rlinebelow
        1E60:Sdotaccent 1E61:sdotaccent 1E62:Sdotbelow 1E63:sdotbelow 1E64:Sacutedotaccent 1E65:sacutedotaccent
        1E66:Scarondotaccent 1E67:scarondotaccent 1E68:Sdotbelowdotaccent 1E69:sdotbelowdotaccent 1E6A:Tdotaccent
        1E6B:tdotaccent 1E6C:Tdotbelow 1E6D:tdotbelow 1E6E:Tlinebelow 1E6F:tlinebelow 1E70:Tcircumflexbelow
        1E71:tcircumflexbelow 1E72:Udieresisbelow 1E73:udieresisbelow 1E74:Utildebelow 1E75:utildebelow
        1E76:Ucircumflexbelow 1E77:ucircumflexbelow 1E78:Utildeacute 1E79:utildeacute 1E7A:Umacrondieresis
        1E7B:umacrondieresis 1E7C:Vtilde 1E7D:vtilde 1E7E:Vdotbelow 1E7F:vdotbelow 1E80:Wgrave 1E81:wgrave 1E82:Wacute
        1E83:wacute 1E84:Wdieresis 1E85:wdieresis 1E86:Wdotaccent 1E87:wdotaccent 1E88:Wdotbelow 1E89:wdotbelow
        1E8A:Xdotaccent 1E8B:xdotaccent 1E8C:Xdieresis 1E8D:xdieresis 1E8E:Ydotaccent 1E8F:ydotaccent 1E90:Zcircumflex
        1E91:zcircumflex 1E92:Zdotbelow 1E93:zdotbelow 1E94:Zlinebelow 1E95:zlinebelow 1E96:hlinebelow 1E97:tdieresis
        1E98:wring 1E99:yring 1E9A:arighthalfring 1E9B:slongdotaccent 1EA0:Adotbelow 1EA1:adotbelow 1EA2:Ahookabove
        1EA3:ahookabove 1EA4:Acircumflexacute 1EA5:acircumflexacute 1EA6:Acircumflexgrave 1EA7:acircumflexgrave
        1EA8:Acircumflexhookabove 1EA9:acircumflexhookabove 1EAA:Acircumflextilde 1EAB:acircumflextilde
        1EAC:Acircumflexdotbelow 1EAD:acircumflexdotbelow 1EAE:Abreveacute 1EAF:abreveacute 1EB0:Abrevegrave
        1EB1:abrevegrave 1EB2:Abrevehookabove 1EB3:abrevehookabove 1EB4:Abrevetilde 1EB5:abrevetilde
        1EB6:Abrevedotbelow 1EB7:abrevedotbelow 1EB8:Edotbelow 1EB9:edotbelow 1EBA:Ehookabove 1EBB:ehookabove
        1EBC:Etilde 1EBD:etilde 1EBE:Ecircumflexacute 1EBF:ecircumflexacute 1EC0:Ecircumflexgrave
        1EC1:ecircumflexgrave 1EC2:Ecircumflexhookabove 1EC3:ecircumflexhookabove 1EC4:Ecircumflextilde
        1EC5:ecircumflextilde 1EC6:Ecircumflexdotbelow 1EC7:ecircumflexdotbelow 1EC8:Ihookabove 1EC9:ihookabove
        1ECA:Idotbelow 1ECB:idotbelow 1ECC:Odotbelow 1ECD:odotbelow 1ECE:Ohookabove 1ECF:ohookabove
        1ED0:Ocircumflexacute 1ED1:ocircumflexacute 1ED2:Ocircumflexgrave 1ED3:ocircumflexgrave
        1ED4:Ocircumflexhookabove 1ED5:ocircumflexhookabove 1ED6:Ocircumflextilde 1ED7:ocircumflextilde
        1ED8:Ocircumflexdotbelow 1ED9:ocircumflexdotbelow 1EDA:Ohornacute 1EDB:ohornacute 1EDC:Ohorngrave
        1EDD:ohorngrave 1EDE:Ohornhookabove 1EDF:ohornhookabove 1EE0:Ohorntilde 1EE1:ohorntilde 1EE2:Ohorndotbelow
        1EE3:ohorndotbelow 1EE4:Udotbelow 1EE5:udotbelow 1EE6:Uhookabove 1EE7:uhookabove 1EE8:Uhornacute
        1EE9:uhornacute 1EEA:Uhorngrave 1EEB:uhorngrave 1EEC:Uhornhookabove 1EED:uhornhookabove 1EEE:Uhorntilde
        1EEF:uhorntilde 1EF0:Uhorndotbelow 1EF1:uhorndotbelow 1EF2:Ygrave 1EF3:ygrave 1EF4:Ydotbelow 1EF5:ydotbelow
        1EF6:Yhookabove 1EF7:yhookabove 1EF8:Ytilde 1EF9:ytilde 2002:enspace 2003:emspace 2007:figurespace
        2008:punctuationspace 2009:thinspace 200A:hairspace 200B:zerowidthspace 200C:afii61664,zerowidthnonjoiner
        200D:afii301 200E:afii299 200F:afii300 2010:hyphentwo 2011:nonbreakinghyphen 2012:figuredash 2013:endash
        2014:emdash 2015:afii00208,horizontalbar 2016:dblverticalbar 2017:dbllowline,underscoredbl 2018:quoteleft
        2019:quoteright 201A:quotesinglbase 201B:quotereversed,quoteleftreversed 201C:quotedblleft 201D:quotedblright
        201E:quotedblbase 2020:dagger 2021:daggerdbl 2022:bullet 2024:onedotenleader 2025:twodotleader,twodotenleader
        2026:ellipsis 202C:afii61573 202D:afii61574 202E:afii61575 2030:perthousand 2032:prime,minute 2033:second
        2035:primereversed 2039:guilsinglleft 203A:guilsinglright 203B:referencemark 203C:exclamdbl
        203E:overline,radicalex 2040:tie 2042:asterism 2044:fraction 2070:zerosuperior 2074:foursuperior
        2075:fivesuperior 2076:sixsuperior 2077:sevensuperior 2078:eightsuperior 2079:ninesuperior 207A:plussuperior
        207C:equalsuperior 207D:parenleftsuperior 207E:parenrightsuperior 207F:nsuperior 2080:zeroinferior
        2081:oneinferior 2082:twoinferior 2083:threeinferior 2084:fourinferior 2085:fiveinferior 2086:sixinferior
        2087:seveninferior 2088:eightinferior 2089:nineinferior 208D:parenleftinferior 208E:parenrightinferior
        20A1:colonsign,colonmonetary 20A2:cruzeiro 20A3:franc 20A4:lira,afii08941 20A7:peseta 20A9:won
        20AA:sheqel,afii57636,sheqelhebrew,newsheqelsign 20AB:dong 20AC:Euro,euro 20D7:vector 2103:centigrade
        2105:careof,afii61248 2109:fahrenheit 2111:Ifraktur,Ifractur 2113:ell,lscript,lsquare,afii61289
        2116:numero,afii61352 2118:weierstrass 211C:Rfraktur,Rfractur 211E:prescription 2121:telephone
        2122:trademark,trademarksans,trademarkserif 2126:Ohm,Omega 212B:angstrom 212E:estimated 2135:aleph
        2153:onethird 2154:twothirds 215B:oneeighth 215C:threeeighths 215D:fiveeighths 215E:seveneighths 2160:Oneroman
        2161:Tworoman 2162:Threeroman 2163:Fourroman 2164:Fiveroman 2165:Sixroman 2166:Sevenroman 2167:Eightroman
        2168:Nineroman 2169:Tenroman 216A:Elevenroman 216B:Twelveroman 2170:oneroman 2171:tworoman 2172:threeroman
        2173:fourroman 2174:fiveroman 2175:sixroman 2176:sevenroman 2177:eightroman 2178:nineroman 2179:tenroman
        217A:elevenroman 217B:twelveroman 2190:arrowleft 2191:arrowup 2192:arrowright 2193:arrowdown 2194:arrowboth
        2195:arrowupdn,arrowbothv 2196:arrowupleft,arrownorthwest 2197:arrowupright,arrownortheast
        2198:arrowdownright,arrowsoutheast 2199:arrowdownleft,arrowsouthwest 21A6:mapsto
        21A8:arrowupdnbse,arrowupdownbase 21A9:arrowhookright 21AA:arrowhookleft 21B5:carriagereturn
        21BC:harpoonleftbarbup,harpoonleftup 21BD:harpoonleftdown 21C0:harpoonrightbarbup,harpoonrightup
        21C1:harpoonrightdown 21C4:arrowrightoverleft 21C5:arrowupleftofdown 21C6:arrowleftoverright
        21CD:arrowleftdblstroke 21CF:arrowrightdblstroke 21D0:arrowdblleft,arrowleftdbl 21D1:arrowdblup
        21D2:arrowdblright,dblarrowright 21D3:arrowdbldown 21D4:arrowdblboth,dblarrowleft 21D5:arrowdblbothv
        21DE:pageup 21DF:pagedown 21E0:arrowdashleft 21E1:arrowdashup 21E2:arrowdashright 21E3:arrowdashdown
        21E4:arrowtableft 21E5:arrowtabright 21E6:arrowleftwhite 21E7:arrowupwhite 21E8:arrowrightwhite
        21E9:arrowdownwhite 21EA:capslock 2200:forall,universal 2202:partialdiff 2203:existential,thereexists
        2205:emptyset 2206:Delta,increment 2207:nabla,gradient 2208:element 2209:notelement,notelementof
        220B:owner,suchthat 220C:notcontains 220F:product 2210:coproduct 2211:summation 2212:minus 2213:minusplus
        2215:divisionslash 2217:asteriskmath,asteriskcentered 2219:bulletoperator 221A:radical 221D:proportional
        221E:infinity 221F:orthogonal,rightangle 2220:angle 2223:divides 2225:bardbl,parallel 2226:notparallel
        2227:logicaland 2228:logicalor 2229:intersection 222A:union 222B:integral 222C:dblintegral
        222E:contourintegral 2234:therefore 2235:because 2236:ratio 2237:proportion 223C:similar,tildeoperator
        223D:reversedtilde 2240:wreathproduct 2243:similarequal,asymptoticallyequal 2245:congruent,approximatelyequal
        2248:approxequal 224C:allequal 224D:equivasymptotic 2250:approaches 2251:geometricallyequal
        2252:approxequalorimage 2253:imageorapproximatelyequal 2260:notequal 2261:equivalence 2262:notidentical
        2264:lessequal 2265:greaterequal 2266:lessoverequal 2267:greateroverequal 226A:lessmuch,muchless
        226B:greatermuch,muchgreater 226E:notless 226F:notgreater 2270:notlessnorequal 2271:notgreaternorequal
        2272:lessorequivalent 2273:greaterorequivalent 2276:lessorgreater 2277:greaterorless 2279:notgreaternorless
        227A:precedes 227B:succeeds,follows 2280:notprecedes 2281:notsucceeds 2282:subset,propersubset
        2283:superset,propersuperset 2284:notsubset 2285:notsuperset 2286:reflexsubset,subsetorequal
        2287:reflexsuperset,supersetorequal 228A:subsetnotequal 228B:supersetnotequal 228E:unionmulti
        2291:subsetsqequal 2292:supersetsqequal 2293:intersectionsq 2294:unionsq 2295:circleplus,pluscircle
        2296:minuscircle,circleminus 2297:timescircle,circlemultiply 2298:circledivide 2299:circleot,circledot
        22A2:turnstileleft 22A3:tackleft,turnstileright 22A4:tackdown,latticetop 22A5:perpendicular 22BF:righttriangle
        22C4:diamondmath 22C5:dotmath 22C6:star 22CE:curlyor 22CF:curlyand 22DA:lessequalorgreater
        22DB:greaterequalorless 22EE:ellipsisvertical 2302:house 2303:control 2305:projective 2308:ceilingleft
        2309:ceilingright 230A:floorleft 230B:floorright 2310:revlogicalnot,logicalnotreversed 2312:arc 2318:propellor
        2320:integraltp,integraltop 2321:integralbt,integralbottom 2322:slurabove 2323:slurbelow 2325:option
        2326:deleteright 2327:clear 2329:angleleft 232A:angleright 232B:deleteleft 239B:parenlefttp 239C:parenleftex
        239D:parenleftbt 239E:parenrighttp 239F:parenrightex 23A0:parenrightbt 23A1:bracketlefttp 23A2:bracketleftex
        23A3:bracketleftbt 23A4:bracketrighttp 23A5:bracketrightex 23A6:bracketrightbt 23A7:bracelefttp
        23A8:braceleftmid 23A9:braceleftbt 23AA:braceex 23AB:bracerighttp 23AC:bracerightmid 23AD:bracerightbt
        23AE:integralex 23AF:arrowhorizex 23D0:arrowvertex 2423:blank,visiblespace 2500:SF100000 2502:SF110000
        250C:SF010000 2510:SF030000 2514:SF020000 2518:SF040000 251C:SF080000 2524:SF090000 252C:SF060000
        2534:SF070000 253C:SF050000 2550:SF430000 2551:SF240000 2552:SF510000 2553:SF520000 2554:SF390000
        2555:SF220000 2556:SF210000 2557:SF250000 2558:SF500000 2559:SF490000 255A:SF380000 255B:SF280000
        255C:SF270000 255D:SF260000 255E:SF360000 255F:SF370000 2560:SF420000 2561:SF190000 2562:SF200000
        2563:SF230000 2564:SF470000 2565:SF480000 2566:SF410000 2567:SF450000 2568:SF460000 2569:SF400000
        256A:SF540000 256B:SF530000 256C:SF440000 2580:upblock 2584:dnblock 2588:block 258C:lfblock 2590:rtblock
        2591:ltshade,shadelight 2592:shade,shademedium 2593:dkshade,shadedark 25A0:filledbox,blacksquare,squaresolid
        25A1:H22073,square,whitesquare 25A3:squarewhitewithsmallblack 25A4:squarehorizontalfill
        25A5:squareverticalfill 25A6:squareorthogonalcrosshatchfill 25A7:squareupperlefttolowerrightfill
        25A8:squareupperrighttolowerleftfill 25A9:squarediagonalcrosshatchfill 25AA:H18543,blacksmallsquare
        25AB:H18551,whitesmallsquare 25AC:filledrect,blackrectangle 25B2:triagup,blackuppointingtriangle
        25B3:whiteuppointingtriangle 25B4:blackuppointingsmalltriangle 25B5:whiteuppointingsmalltriangle
        25B6:blackrightpointingtriangle 25B7:triangleright,whiterightpointingtriangle
        25B9:whiterightpointingsmalltriangle 25BA:triagrt,blackrightpointingpointer
        25BC:triagdn,blackdownpointingtriangle 25BD:triangleinv,whitedownpointingtriangle
        25BF:whitedownpointingsmalltriangle 25C0:blackleftpointingtriangle 25C1:triangleleft,whiteleftpointingtriangle
        25C3:whiteleftpointingsmalltriangle 25C4:triaglf,blackleftpointingpointer 25C6:blackdiamond 25C7:whitediamond
        25C8:whitediamondcontainingblacksmalldiamond 25C9:fisheye 25CA:lozenge 25CB:circle,whitecircle
        25CC:dottedcircle 25CE:bullseye 25CF:H18533,blackcircle 25D0:circlewithlefthalfblack
        25D1:circlewithrighthalfblack 25D8:invbullet,bulletinverse 25D9:invcircle,whitecircleinverse
        25E2:blacklowerrighttriangle 25E3:blacklowerlefttriangle 25E4:blackupperlefttriangle
        25E5:blackupperrighttriangle 25E6:openbullet,whitebullet 25EF:largecircle 2605:blackstar 2606:whitestar
        260E:telephoneblack 260F:whitetelephone 261C:pointingindexleftwhite 261D:pointingindexupwhite
        261E:pointingindexrightwhite 261F:pointingindexdownwhite 262F:yinyang 263A:smileface,whitesmilingface
        263B:invsmileface,blacksmilingface 263C:sun,compass 2640:venus,female 2641:earth 2642:male,mars
        2660:spade,spadesuitblack 2661:heartsuitwhite 2662:diamondsuitwhite 2663:club,clubsuitblack
        2664:spadesuitwhite 2665:heart,heartsuitblack 2666:diamond 2667:clubsuitwhite 2668:hotsprings 2669:quarternote
        266A:musicalnote 266B:musicalnotedbl,eighthnotebeamed 266C:beamedsixteenthnotes 266D:flat,musicflatsign
        266E:natural 266F:sharp,musicsharpsign 2713:check,checkmark 278A:onecircleinversesansserif
        278B:twocircleinversesansserif 278C:threecircleinversesansserif 278D:fourcircleinversesansserif
        278E:fivecircleinversesansserif 278F:sixcircleinversesansserif 2790:sevencircleinversesansserif
        2791:eightcircleinversesansserif 2792:ninecircleinversesansserif 279E:arrowrightheavy 27E8:angbracketleft
        27E9:angbracketright 2AAF:precedesequal 2AB0:followsequal
        NAMES;
}
