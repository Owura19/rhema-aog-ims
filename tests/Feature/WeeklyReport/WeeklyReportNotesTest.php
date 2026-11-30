<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Member;
use App\Models\PaymentVoucher;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionLedger;
use App\Services\WeeklyReport\WeeklyReport;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Page 2, "Notes to Weekly Returns". Made-up week: Monday 5 to Sunday 11 October 2026. */
class WeeklyReportNotesTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = ['from' => '2026-10-05', 'to' => '2026-10-11'];

    /** @var array<string, Account> by code */
    private array $a = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->account('1000', 'CURRENT ASSETS', 'Asset', null, true);
        $this->account('1523', 'AKRB (51)', 'Asset', '1000');
        foreach (['4101' => 'English Service', '4102' => 'Twi Service', '4200' => 'Tithe', '4300' => 'Harvest Proceeds', '4500' => 'Project Offering',
            '4700' => 'Other Income', '4703' => 'Child Dedication', '4706' => 'Revival', '4888' => 'Seed Sowing', '4407' => 'Welfare Dept.'] as $code => $name) {
            $this->account((string) $code, $name, 'Income');
        }
        foreach (['5104' => 'Welfare', '5201' => 'General Expense', '5307' => 'Repairs', '5308' => 'Revival Expense'] as $code => $name) {
            $this->account((string) $code, $name, 'Expense');
        }
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function tx(string $code, string $amount, string $date = '2026-10-07', array $more = []): Transaction
    {
        $category = $this->a[$code]->type === 'Expense' ? 'Expense' : 'Income';
        $tx = Transaction::create($more + [
            'type' => $category === 'Expense' ? 'Expense' : 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => $date, 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a['1523']->id);

        return $tx;
    }

    /** A week with entries on most kinds of line, entered out of order. */
    private function fullWeek(): void
    {
        $this->tx('5201', '11.11');
        $this->tx('5104', '12.00');   // not on the line list
        $this->tx('5307', '75.50');
        $this->tx('5308', '20.00');
        $this->tx('4703', '33.00');   // not on the line list
        $this->tx('4407', '5.05');
        $this->tx('4706', '70.00', '2026-10-05');
        $this->tx('4706', '30.00', '2026-10-09');
        $this->tx('4500', '40.00');
        $this->tx('4300', '60.10');
        $this->tx('4888', '15.00');
        $this->tx('4102', '20.20');
        $this->tx('4101', '10.10');
        $this->tx('4101', '0.05', '2026-10-11');
        $this->tx('4200', '1000.01', '2026-10-06');
        $this->tx('4200', '0.02', '2026-10-08');
        $this->tx('4700', '8.00');    // not on the line list
        $this->tx('4200', '555.00', '2026-10-12');   // next week
    }

    private function page(array $query = self::WEEK): DOMXPath
    {
        $html = $this->actingAs(User::factory()->create()->assignRole('Finance Officer'))
            ->get(route('finance.weekly-report', $query))->assertOk()->getContent();

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /** The node's words with one space between them, including between neighbouring cells. */
    private function text(\DOMNode $node): string
    {
        $parts = [];
        foreach ((new DOMXPath($node->ownerDocument))->query('descendant-or-self::text()', $node) as $text) {
            $parts[] = $text->textContent;
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    private function pesewas(string $shown): int
    {
        return (int) round((float) str_replace(',', '', $shown) * 100);
    }

    /** @return list<array{string, string, string}> [note, label, amount] as printed on page 1 */
    private function pageOneLines(DOMXPath $page): array
    {
        $lines = [];
        foreach ($page->query('//*[@id="weekly-returns"]//tbody/tr[td[2]/a]') as $row) {
            $cells = $page->query('td', $row);
            $lines[] = [$this->text($cells[1]), $this->text($cells[0]), $this->text($cells[2])];
        }

        return $lines;
    }

    private function note(DOMXPath $page, string $note): DOMElement
    {
        $found = $page->query('//*[@id="weekly-notes"]//section[@data-note="' . $note . '"]');
        $this->assertCount(1, $found, $note);

        return $found[0];
    }

    /** @return list<list<string>> the entry rows of a note */
    private function entries(DOMXPath $page, DOMElement $note): array
    {
        return array_map(
            fn (\DOMNode $row) => array_map(fn ($cell) => $this->text($cell), iterator_to_array($page->query('td', $row))),
            iterator_to_array($page->query('.//tr[@data-entry]', $note)),
        );
    }

    /** The amount on the note's TOTAL row. */
    private function noteTotal(DOMXPath $page, DOMElement $note): string
    {
        $row = $page->query('.//tr[td[1][normalize-space()="TOTAL"]]', $note);
        $this->assertCount(1, $row);

        return $this->text($page->query('td[last()]', $row[0])[0]);
    }

    public function test_notes_are_numbered_in_the_printed_order_of_page_one(): void
    {
        $this->fullWeek();

        $page = $this->page();

        $this->assertSame([
            ['N1', 'Tithes'], ['N2', 'Main Offertory'], ['N3', 'Seed Sowing'], ['N4', 'Harvest & Project'], ['N5', 'Revival/Retreat & Seminars'],
            ['N6', 'Welfare'], ['N7', 'Other Income'], ['N8', 'Child Dedication'],
            ['N9', 'Revival'], ['N10', 'Repairs & Maintenance'], ['N11', 'General Expenses'], ['N12', 'Welfare'],
        ], array_map(fn ($line) => [$line[0], $line[1]], $this->pageOneLines($page)));

        $this->assertSame(
            array_column($this->pageOneLines($page), 0),
            array_map(fn (DOMElement $s) => $s->getAttribute('data-note'), iterator_to_array($page->query('//*[@id="weekly-notes"]//section'))),
        );
        foreach ($this->pageOneLines($page) as [$number, $label]) {
            $this->assertCount(1, $page->query('//*[@id="weekly-returns"]//a[@href="#note-' . $number . '"]'));
            $this->assertStringContainsString("{$number} \u{00A0}{$label}", $this->note($page, $number)->textContent);
        }
    }

    public function test_every_line_has_a_note_whose_entries_and_total_equal_the_line(): void
    {
        $this->fullWeek();

        $page = $this->page();
        $lines = $this->pageOneLines($page);

        $this->assertCount(12, $lines);
        foreach ($lines as [$number, $label, $amount]) {
            $note = $this->note($page, $number);
            $rows = $this->entries($page, $note);

            $this->assertNotEmpty($rows, $label);
            $this->assertSame($amount, $this->noteTotal($page, $note), "{$number} {$label} total");
            $this->assertSame($this->pesewas($amount), array_sum(array_map(fn ($r) => $this->pesewas($r[4]), $rows)), "{$number} {$label} entries");
        }
    }

    public function test_numbering_closes_up_when_a_line_has_no_entries(): void
    {
        $this->tx('4200', '10.00');
        $this->tx('4300', '20.00');   // no offertory and no seed sowing this week
        $this->tx('5307', '5.00');

        $page = $this->page();

        $this->assertSame(
            [['N1', 'Tithes'], ['N2', 'Harvest & Project'], ['N3', 'Repairs & Maintenance']],
            array_map(fn ($line) => [$line[0], $line[1]], $this->pageOneLines($page)),
        );
        $this->assertCount(3, $page->query('//*[@id="weekly-notes"]//section'));
        $this->assertStringNotContainsString('Seed Sowing', $this->text($page->query('//*[@id="weekly-notes"]')[0]));
    }

    public function test_entries_show_date_description_voucher_number_giver_and_amount(): void
    {
        $member = Member::create(['first_name' => 'Ama', 'last_name' => 'Owusu']);
        $this->tx('4888', '15.00', '2026-10-06', ['member_id' => $member->id, 'description' => 'Thanksgiving <seed>']);
        $paid = $this->tx('5307', '75.50', '2026-10-09', ['payer_name' => 'The carpenter', 'description' => 'Benches']);
        PaymentVoucher::create([
            'voucher_no' => 'PV-0007', 'voucher_date' => '2026-10-09', 'payee' => 'The carpenter', 'description' => 'Benches', 'category' => 'Expense',
            'account_id' => $this->a['5307']->id, 'cash_account_id' => $this->a['1523']->id, 'amount' => '75.50',
            'payment_method' => 'Cash', 'status' => 'Paid', 'transaction_id' => $paid->id,
        ]);

        $page = $this->page();

        $this->assertSame([['Tue 06 Oct 2026', 'Thanksgiving <seed>', '—', 'Ama Owusu', '15.00']], $this->entries($page, $this->note($page, 'N1')));
        $this->assertSame([['Fri 09 Oct 2026', 'Benches', 'PV-0007', 'The carpenter', '75.50']], $this->entries($page, $this->note($page, 'N2')));
        $this->assertStringContainsString('Giver', $this->text($this->note($page, 'N1')));
        $this->assertStringContainsString('Paid to', $this->text($this->note($page, 'N2')));
    }

    public function test_the_tithe_note_shows_the_split_and_total_with_the_entries_closed(): void
    {
        $this->tx('4200', '1000.01', '2026-10-06');
        $this->tx('4200', '0.02', '2026-10-08');

        $page = $this->page();
        $note = $this->note($page, 'N1');

        $this->assertStringContainsString('80% 800.02 20% 200.01 TOTAL 1,000.03', $this->text($note));
        $details = $page->query('.//details', $note);
        $this->assertCount(1, $details);
        $this->assertFalse($details[0]->hasAttribute('open'));
        $this->assertStringContainsString('Show the entries (2)', $this->text($details[0]));
        $this->assertCount(2, $page->query('.//tr[@data-entry]', $details[0]));
    }

    public function test_a_line_made_of_several_accounts_shows_what_each_came_to(): void
    {
        $this->fullWeek();

        $page = $this->page();

        $this->assertStringContainsString('English Service 10.15 Twi Service 20.20 Date', $this->text($this->note($page, 'N2')));
        $this->assertStringContainsString('Harvest Proceeds 60.10 Project Offering 40.00 Date', $this->text($this->note($page, 'N4')));
        $this->assertStringNotContainsString('Seed Sowing 15.00 Date', $this->text($this->note($page, 'N3')));

        $report = app(WeeklyReport::class)->build(self::WEEK['from'], self::WEEK['to']);
        $this->assertSame(['4101', '4102'], array_column($report['receipts'][1]['breakdown'], 'account_code'));
        $this->assertSame([], $report['receipts'][2]['breakdown']);
    }

    public function test_an_account_that_is_not_on_the_line_list_gets_a_note(): void
    {
        $this->tx('4703', '33.00', more: ['description' => 'Dedication']);
        $this->tx('5104', '12.00', more: ['description' => 'Hamper']);

        $page = $this->page();

        $this->assertSame([['N1', 'Child Dedication', '33.00'], ['N2', 'Welfare', '12.00']], $this->pageOneLines($page));
        $this->assertSame('Dedication', $this->entries($page, $this->note($page, 'N1'))[0][1]);
        $this->assertSame('Hamper', $this->entries($page, $this->note($page, 'N2'))[0][1]);
        $this->assertSame('12.00', $this->noteTotal($page, $this->note($page, 'N2')));
    }

    public function test_a_week_with_no_entries_shows_both_pages_without_notes(): void
    {
        $page = $this->page();

        $this->assertSame([], $this->pageOneLines($page));
        $this->assertCount(0, $page->query('//*[@id="weekly-notes"]//section'));
        $notes = $this->text($page->query('//*[@id="weekly-notes"]')[0]);
        $this->assertStringContainsString('NOTES TO WEEKLY RETURNS For the week ending 11th October, 2026', $notes);
        $this->assertStringContainsString('No entries in this period, so there are no notes.', $notes);
        $this->assertStringContainsString('TOTAL RECEIPTS 0.00', $this->text($page->query('//*[@id="weekly-returns"]')[0]));
    }

    public function test_a_week_with_only_payments_numbers_from_one(): void
    {
        $this->tx('5307', '5.00');

        $page = $this->page();

        $this->assertSame([['N1', 'Repairs & Maintenance', '5.00']], $this->pageOneLines($page));
        $this->assertStringNotContainsString('No entries in this period, so there are no notes.', $this->text($page->query('//*[@id="weekly-notes"]')[0]));
    }
}
