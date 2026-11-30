<?php

namespace Tests\Feature\Sms;

use App\Contracts\SmsSender;
use App\Models\Member;
use App\Services\Sms\PlainSmsText;
use App\Services\Sms\SmsService;
use App\Services\Sms\SmsTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every sent text is written in plain characters; stored records keep their spelling. */
class PlainSmsTextTest extends TestCase
{
    use RefreshDatabase;

    public static function rewrites(): array
    {
        return [
            'Twi small'           => ['Kwabɛna Ɔsɔfo', 'Kwabena Osofo'],
            'Twi capitals'        => ['ƐFUA ƆBENG', 'EFUA OBENG'],
            'Twi with tone mark'  => ["\u{025B}\u{0301}y\u{0254}\u{0303}", 'eyo'],
            'Ewe and Ga letters'  => ['Ɖzifa Ƒiaƒe ŋuti ʋu ɣleti', 'Dzifa Fiafe nuti vu gleti'],
            'curly quotes'        => ['‘one’ “two” «three» ‹four› `five´', "'one' \"two\" \"three\" 'four' 'five'"],
            'dashes and dots'     => ['a – b — c ‑ d − e… • f', 'a - b - c - d - e... - f'],
            'odd spaces'          => ["a\u{00A0}b\u{2009}c\td\u{200B}e", 'a b c de'],
            'accents'             => ['Zoë Renée François Ángel', 'Zoe Renée Francois Angel'],
            'decomposed accent'   => ["Rene\u{0301}", 'Rene'],
            'two-char symbols'    => ['[a] {b} c|d e\\f g~h 5€', '(a) (b) c/d e/f g-h 5EUR'],
            'cedi sign'           => ['GH₵5, ₵ 10 and GH¢20', 'GHS 5, GHS 10 and GHS 20'],
            'emoji'               => ['Praise 🙏🏾 God 🎉', 'Praise God'],
            'line breaks'         => ["one\r\ntwo", "one\ntwo"],
            'already plain'       => ["Ama's tithe: GHS 1,250.00 (Ref TXN-00001)!", "Ama's tithe: GHS 1,250.00 (Ref TXN-00001)!"],
        ];
    }

    #[DataProvider('rewrites')]
    public function test_it_rewrites_in_plain_characters(string $typed, string $sent): void
    {
        $this->assertSame($sent, PlainSmsText::from($typed));
    }

    public function test_nothing_outside_the_basic_alphabet_ever_comes_out(): void
    {
        $everything = '';
        foreach ([[0x20, 0x24F], [0x250, 0x3FF], [0x2000, 0x22FF], [0x1F300, 0x1F5FF]] as [$from, $to]) {
            for ($code = $from; $code <= $to; $code++) {
                $everything .= mb_chr($code);
            }
        }

        foreach (mb_str_split(PlainSmsText::from($everything . "\f\xC3\x28")) as $char) {
            $this->assertNotFalse(mb_strpos(PlainSmsText::BASIC, $char), 'U+' . dechex(mb_ord($char)));
        }
    }

    public function test_names_campaigns_and_announcements_are_sent_plain(): void
    {
        $t = $this->app->make(SmsTemplates::class);

        $this->assertSame(
            'Rhema AoG: Osofo\'s visit - Sunday. "Come one, come all"...',
            $t->render('announcement', ['title' => 'Ɔsɔfo’s visit – Sunday', 'message' => '“Come one, come all”…']),
        );
        $harvest = $t->render('harvest', [
            'name' => 'Ɛfua', 'campaign' => 'Twerɛsɛm Harvest', 'date' => '29 Nov 2026',
            'amount' => 5, 'paid' => 5, 'pledged' => 10, 'balance' => 5,
        ]);
        $this->assertStringContainsString('Thank you Efua: GHS 5.00 for Tweresem Harvest,', $harvest);
        $this->assertSame(1, $t->segments($harvest));
    }

    public function test_only_the_sent_text_changes_never_the_members_name(): void
    {
        $member = Member::create(['first_name' => 'Ɛfua', 'last_name' => 'Ɔbeng', 'phone' => '0241234567']);

        $log = $this->app->make(SmsService::class)->queue('birthday', $member, [], 'birthday:1');

        $sent = $this->app->make(SmsSender::class)->lastMessageTo('+233241234567');
        $this->assertStringStartsWith('Happy birthday Efua!', $sent);
        $this->assertSame($sent, $log->message);
        $this->assertSame(1, $log->segments);
        $member->refresh();
        $this->assertSame(['Ɛfua', 'Ɔbeng'], [$member->first_name, $member->last_name]);
    }

    public function test_a_name_with_no_writable_letters_does_not_stop_the_text(): void
    {
        $member = Member::create(['first_name' => '🙂', 'last_name' => 'Mensah', 'phone' => '0241234567']);

        $log = $this->app->make(SmsService::class)->queue('birthday', $member, [], 'birthday:1');

        $this->assertStringStartsWith('Happy birthday Member!', $log->message);
    }
}
