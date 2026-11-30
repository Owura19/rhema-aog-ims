<?php

namespace App\Services\Sms;

use InvalidArgumentException;

/** Renders the wording in config/sms_templates.php and counts how many SMS a message costs. */
class SmsTemplates
{
    /** Placeholders that are money: numbers are written as 1,234.50. */
    private const AMOUNTS = ['amount', 'pledged', 'paid', 'balance', 'old_amount'];

    /** @return list<string> */
    public function types(): array
    {
        return array_keys(config('sms_templates'));
    }

    public function exists(string $type): bool
    {
        return array_key_exists($type, config('sms_templates'));
    }

    public function isMoney(string $type): bool
    {
        return (bool) config("sms_templates.{$type}.money", false);
    }

    /** @return list<string> the placeholder names a template needs */
    public function placeholders(string $type): array
    {
        preg_match_all('/\{([a-z_]+)\}/', (string) config("sms_templates.{$type}.text"), $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * The text exactly as it will be sent, in plain characters (see PlainSmsText).
     *
     * @param array<string, mixed> $data
     */
    public function render(string $type, array $data): string
    {
        if (! $this->exists($type)) {
            throw new InvalidArgumentException("Unknown SMS type [{$type}].");
        }

        $replacements = [];
        foreach ($this->placeholders($type) as $key) {
            $value = $data[$key] ?? null;
            if (in_array($key, self::AMOUNTS, true) && is_numeric($value)) {
                $value = number_format((float) $value, 2);
            }
            $value = $this->clean((string) $value);
            if ($value === '') {
                throw new InvalidArgumentException("The SMS type [{$type}] needs a value for {{$key}}.");
            }
            $replacements["{{$key}}"] = $value;
        }

        return $this->clean(strtr((string) config("sms_templates.{$type}.text"), $replacements));
    }

    /** Swaps the characters that would needlessly double or triple the price of a message. */
    public function clean(string $message): string
    {
        return PlainSmsText::from($message);
    }

    /** True when every character is in the basic SMS alphabet (including the two-character ones). */
    public function isGsm(string $message): bool
    {
        foreach (mb_str_split($message) as $char) {
            if (mb_strpos(PlainSmsText::BASIC, $char) === false && mb_strpos(PlainSmsText::EXTENDED, $char) === false) {
                return false;
            }
        }

        return true;
    }

    /** The message's length as the network counts it (see segments()). */
    public function length(string $message): int
    {
        if (! $this->isGsm($message)) {
            return intdiv(strlen(mb_convert_encoding($message, 'UTF-16LE', 'UTF-8')), 2);
        }

        $length = 0;
        foreach (mb_str_split($message) as $char) {
            $length += mb_strpos(PlainSmsText::EXTENDED, $char) === false ? 1 : 2;
        }

        return $length;
    }

    /** How many SMS the message costs: 160 (then 153 each) in the basic alphabet, otherwise 70 (then 67). */
    public function segments(string $message): int
    {
        [$single, $part] = $this->isGsm($message) ? [160, 153] : [70, 67];
        $length = $this->length($message);

        return $length <= $single ? 1 : (int) ceil($length / $part);
    }
}
