<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\SmsTemplates;
use InvalidArgumentException;
use Tests\TestCase;

class SmsTemplatesTest extends TestCase
{
    /** Typical values, long enough to be realistic. */
    private const SAMPLES = [
        'name' => 'Kwabena', 'amount' => 1250, 'date' => '29 Nov 2026', 'reference' => 'TXN-000123',
        'campaign' => 'Harvest 2026', 'pledged' => 2000, 'paid' => 1250, 'balance' => 750,
        'purpose' => 'Project Offering', 'service' => 'Sunday Service', 'title' => 'Church meeting',
        'message' => 'All members meet after service this Sunday.', 'old_amount' => 500,
        'change' => 'was changed to GHS 50.00',
        'total' => '1,450', 'lines' => 'Tithe 1,250, Harvest 200', 'receipt' => 'RCT-00123',
    ];

    private function templates(): SmsTemplates
    {
        return $this->app->make(SmsTemplates::class);
    }

    public function test_every_type_is_registered(): void
    {
        $this->assertSame(
            ['tithe', 'offering', 'harvest', 'pledge_payment', 'receipt', 'attendance', 'birthday', 'absentee', 'announcement', 'correction', 'test'],
            $this->templates()->types(),
        );
        $this->assertSame(
            ['tithe', 'offering', 'harvest', 'pledge_payment', 'receipt', 'correction'],
            array_values(array_filter($this->templates()->types(), fn ($t) => $this->templates()->isMoney($t))),
        );
    }

    public function test_every_template_renders_into_one_plain_sms_without_the_cedi_sign(): void
    {
        foreach ($this->templates()->types() as $type) {
            $text = $this->templates()->render($type, self::SAMPLES);

            $this->assertDoesNotMatchRegularExpression('/[{}₵¢]/u', $text, $type);
            $this->assertTrue($this->templates()->isGsm($text), "{$type} uses a character outside the basic SMS alphabet");
            $this->assertSame(1, $this->templates()->segments($text), "{$type} needs more than one SMS: {$text}");
            if ($this->templates()->isMoney($type)) {
                $this->assertStringContainsString('GHS ', $text, $type);
            }
        }
    }

    public function test_every_template_fits_one_sms_in_the_worst_case(): void
    {
        $long = str_repeat('W', 33);
        $worst = [
            'name' => str_repeat('N', 25), 'campaign' => $long, 'purpose' => $long, 'service' => $long,
            'amount' => 250000, 'pledged' => 250000, 'paid' => 250000, 'balance' => 250000, 'old_amount' => 250000,
            'date' => '30 Sep 2026', 'reference' => 'TXN-999999',
            'total' => '1,000,000', 'receipt' => 'RCT-99999',
            'lines' => 'Tithe 250,000, Offering 250,000, Project Offering 250,000, Harvest 250,000',
        ];

        // Announcements and tests are free text.
        foreach (array_diff($this->templates()->types(), ['announcement', 'test']) as $type) {
            foreach (['was changed to GHS 250,000.00', 'was cancelled'] as $change) {
                $text = $this->templates()->render($type, $worst + ['change' => $change]);

                $this->assertLessThanOrEqual(160, $this->templates()->length($text), "{$type}: {$text}");
                $this->assertSame(1, $this->templates()->segments($text), $type);
            }
        }
    }

    public function test_amounts_are_written_with_two_decimals_and_a_cedi_sign_in_the_data_becomes_ghs(): void
    {
        $text = $this->templates()->render('correction', ['change' => 'was changed to GH₵ 1,050.00'] + self::SAMPLES);

        $this->assertStringContainsString('of GHS 500.00 on', $text);
        $this->assertStringContainsString('changed to GHS 1,050.00.', $text);
        $this->assertSame('GHS 5', $this->templates()->clean('GH₵5'));
        $this->assertSame('a - "b"...', $this->templates()->clean('a — “b”…'));
    }

    public function test_an_unknown_type_or_missing_value_is_an_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->templates()->render('birthday', ['name' => '  ']);
    }

    public function test_segments_are_counted_the_way_networks_count_them(): void
    {
        $t = $this->templates();

        $this->assertSame(1, $t->segments(str_repeat('a', 160)));
        $this->assertSame(2, $t->segments(str_repeat('a', 161)));
        $this->assertSame(2, $t->segments(str_repeat('a', 306)));
        $this->assertSame(3, $t->segments(str_repeat('a', 307)));
        $this->assertSame(162, $t->length(str_repeat('a', 160) . '['));   // costs two
        // One Twi letter or a cedi sign turns the whole message into 70-character parts.
        $this->assertFalse($t->isGsm('Kwabɛna'));
        $this->assertSame(1, $t->segments(str_repeat('ɔ', 70)));
        $this->assertSame(2, $t->segments(str_repeat('ɔ', 71)));
        $this->assertSame(2, $t->segments(str_repeat('a', 100) . '₵'));
    }
}
