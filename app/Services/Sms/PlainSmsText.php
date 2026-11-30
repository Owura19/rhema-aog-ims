<?php

namespace App\Services\Sms;

use Illuminate\Support\Str;

/**
 * Rewrites a text in plain characters, so it stays in the basic SMS alphabet (160 characters in one
 * SMS). One character outside it would cut that to 70.
 *
 * This changes only the text being sent. Names and other records are never altered.
 */
class PlainSmsText
{
    /** The basic SMS alphabet (GSM 03.38), one character per place. */
    public const BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Also allowed by the network, but each costs two characters. We replace them. */
    public const EXTENDED = "^{}\\[~]|€\f";

    private const REPLACEMENTS = [
        // Twi, Ga and Ewe letters
        'ɛ' => 'e', 'Ɛ' => 'E', 'ɔ' => 'o', 'Ɔ' => 'O', 'ŋ' => 'n', 'Ŋ' => 'N', 'ɖ' => 'd', 'Ɖ' => 'D',
        'ƒ' => 'f', 'Ƒ' => 'F', 'ɣ' => 'g', 'Ɣ' => 'G', 'ʋ' => 'v', 'Ʋ' => 'V',
        // Quotes
        '‘' => "'", '’' => "'", '‚' => "'", '‛' => "'", '′' => "'", '‹' => "'", '›' => "'", '`' => "'", '´' => "'", 'ʼ' => "'",
        '“' => '"', '”' => '"', '„' => '"', '‟' => '"', '″' => '"', '«' => '"', '»' => '"',
        // Dashes, dots and signs
        '‐' => '-', '‑' => '-', '‒' => '-', '–' => '-', '—' => '-', '―' => '-', '−' => '-',
        '…' => '...', '•' => '-', '·' => '-', '×' => 'x', '÷' => '/',
        // Two-character symbols
        '[' => '(', ']' => ')', '{' => '(', '}' => ')', '|' => '/', '\\' => '/', '~' => '-', '^' => '', '€' => 'EUR',
    ];

    public static function from(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');   // drop broken bytes
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // The cedi sign, however it was typed, becomes "GHS ".
        $text = preg_replace('/(?:GH)?[₵¢][ \t]*/u', 'GHS ', $text);

        // Separate accent marks and invisible characters go; every kind of space becomes a space.
        $text = preg_replace('/[\p{M}\x{200B}-\x{200F}\x{2060}\x{FEFF}]+/u', '', $text);
        $text = preg_replace('/[\p{Zs}\t\f]/u', ' ', $text);

        $text = strtr($text, self::REPLACEMENTS);

        $plain = '';
        foreach (mb_str_split($text) as $char) {
            // Anything still unusual: its closest plain letters (á → a), or nothing (emoji).
            $plain .= self::isBasic($char)
                ? $char
                : implode('', array_filter(str_split(strtr(Str::ascii($char), self::REPLACEMENTS)), self::isBasic(...)));
        }

        return trim(preg_replace('/ {2,}/', ' ', $plain));
    }

    private static function isBasic(string $char): bool
    {
        return mb_strpos(self::BASIC, $char) !== false;
    }
}
