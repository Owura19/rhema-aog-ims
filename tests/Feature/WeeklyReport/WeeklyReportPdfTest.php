<?php

namespace Tests\Feature\WeeklyReport;

use App\Models\Account;
use App\Models\Member;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionLedger;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The Cover Note, and the PDF: Cover Note, Bank page, Analysis (two pages), Weekly Returns, Notes. Made-up week: 5 to 11 October 2026. */
class WeeklyReportPdfTest extends TestCase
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
        $this->account('1200', 'Bank Account', 'Asset', '1000');
        $this->account('1523', 'AKRB (51)', 'Asset', '1000');
        $this->account('4200', 'Tithe', 'Income');
        $this->account('4708', 'Book Sales', 'Income');
        $this->account('4799', 'Bible Studies — Extra', 'Income');
        $this->account('5307', 'Repairs', 'Expense');
    }

    private function account(string $code, string $name, string $type, ?string $parent = null, bool $group = false): void
    {
        $this->a[$code] = Account::create([
            'code' => $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $this->a[$parent]->id : null,
            'is_group' => $group, 'is_active' => true, 'sort_order' => (int) $code,
        ]);
    }

    private function tx(string $code, string $amount, array $more = [], string $cash = '1523'): Transaction
    {
        $category = $this->a[$code]->type === 'Expense' ? 'Expense' : 'Income';
        $tx = Transaction::create($more + [
            'type' => $category === 'Expense' ? 'Expense' : 'Other', 'category' => $category, 'account_id' => $this->a[$code]->id,
            'amount' => $amount, 'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);
        app(TransactionLedger::class)->repost($tx, $this->a[$cash]->id);

        return $tx;
    }

    private function week(): void
    {
        $giver = Member::create(['first_name' => 'Kwabena', 'last_name' => 'Tithegiver']);
        $this->tx('4200', '1000.00', ['member_id' => $giver->id]);
        $this->tx('4708', '45.50', ['description' => 'Books & pens — paid GH₵ 45.50', 'payer_name' => 'A visitor']);
        $this->tx('4799', '4.00');
        $this->tx('5307', '2300.75', ['description' => 'New roof', 'payer_name' => 'The roofer']);
    }

    private function user(string $role = 'Finance Officer'): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function download(array $query = self::WEEK, string $role = 'Finance Officer'): TestResponse
    {
        return $this->actingAs($this->user($role))->get(route('finance.weekly-report.pdf', $query));
    }

    private function screen(array $query = self::WEEK): DOMXPath
    {
        $html = $this->actingAs($this->user())->get(route('finance.weekly-report', $query))->assertOk()->getContent();
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function text(DOMXPath $page, string $query): string
    {
        $parts = [];
        foreach ($page->query($query . '/descendant-or-self::text()') as $node) {
            $parts[] = $node->textContent;
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    /**
     * The words of each page of a PDF, in page order: dompdf writes each page as one
     * compressed stream, with its text as UTF-16 strings.
     *
     * @return list<string>
     */
    private function pdfPages(TestResponse $response): array
    {
        preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $response->getContent(), $streams);

        $pages = [];
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content === false || ! preg_match('~\bBT\b.*\bET\b~s', $content)) {
                continue;
            }
            preg_match_all('~\[?\(((?:\\\\.|[^\\\\)])*)\)\]?\s*T[Jj]~s', $content, $strings);
            $words = array_map(
                fn (string $s) => mb_convert_encoding(preg_replace_callback('~\\\\(.)~s', fn ($m) => ['n' => "\n", 'r' => "\r", 't' => "\t"][$m[1]] ?? $m[1], $s), 'UTF-8', 'UTF-16BE'),
                $strings[1],
            );
            if ($words) {
                $pages[] = trim(preg_replace('/\s+/u', ' ', implode(' ', $words)));
            }
        }

        return $pages;
    }

    private function pageCount(TestResponse $response): int
    {
        return preg_match_all('~/Type\s*/Page\b(?!s)~', $response->getContent());
    }

    // ── The cover note on screen ──────────────────────────────

    public function test_the_cover_note_follows_the_workbook_and_comes_first(): void
    {
        $this->week();

        $page = $this->screen();

        $this->assertSame(
            'ASSEMBLIES OF GOD, GHANA RHEMA ASSEMBLY, ATONSU CENTRAL WEEKLY FINANCIAL REPORT For the week ending 11th October, 2026 '
            . 'FINANCIAL REPORT GHS TOTAL RECEIPT: 1,049.50 LESS: CASH PAYMENTS 2,300.75 CASH & CASH EQUIVALENT -1,251.25 '
            . 'ACCOUNTANT TREASURER FINANCE MANAGER AUDITOR',
            $this->text($page, '//*[@id="weekly-cover"]'),
        );
        $this->assertCount(1, $page->query('//*[@id="weekly-cover"]/following-sibling::*[@id="weekly-notes"]'));
        $this->assertCount(4, $page->query('//*[@id="weekly-cover"]//*[@data-signatures]//div[contains(@style, "dotted")]'));
        $this->assertCount(1, $page->query('//*[@id="weekly-cover"]//img[starts-with(@src, "data:image/png;base64,")]'));
    }

    public function test_the_cover_note_figures_equal_page_one(): void
    {
        $this->week();
        $page = $this->screen();

        $amount = fn (string $query) => $this->text($page, $query . '/td[last()]');
        $returns = fn (string $label) => $amount('//*[@id="weekly-returns"]//tr[td[1][normalize-space()="' . $label . '"]]');

        $this->assertSame($returns('TOTAL RECEIPTS'), $amount('//*[@data-cover="total_receipts"]'));
        $this->assertSame($returns('TOTAL PAYMENTS'), $amount('//*[@data-cover="total_payments"]'));
        $this->assertSame($returns('CASH & CASH EQUIVALENT'), $amount('//*[@data-cover="balance"]'));
    }

    public function test_the_download_button_carries_the_dates_and_title_on_screen(): void
    {
        $page = $this->screen(self::WEEK + ['title' => 'Harvest week & thanksgiving', 'auto_title' => 'x']);

        $link = $page->query('//a[contains(normalize-space(), "Download PDF")]');
        $this->assertCount(1, $link);
        $this->assertSame(route('finance.weekly-report.pdf', self::WEEK + ['title' => 'Harvest week & thanksgiving']), $link[0]->getAttribute('href'));
    }

    // ── The PDF ───────────────────────────────────────────────

    public static function allowedRoles(): array
    {
        return ['Super Admin' => ['Super Admin'], 'Finance Officer' => ['Finance Officer'], 'Pastor' => ['Pastor'], 'Office Staff' => ['Office Staff']];
    }

    #[DataProvider('allowedRoles')]
    public function test_permitted_roles_download_a_pdf_named_with_the_dates(string $role): void
    {
        $this->week();

        $response = $this->download(role: $role)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame('attachment; filename=Weekly-Report-2026-10-05-to-2026-10-11.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('%%EOF', $response->getContent());
        $this->assertMatchesRegularExpression('~/MediaBox\s*\[0(\.0+)? 0(\.0+)? 595\.2\d* 841\.8\d*\]~', $response->getContent()); // A4 portrait
    }

    public function test_every_other_role_is_forbidden_and_guests_log_in(): void
    {
        foreach (Role::whereNotIn('name', ['Super Admin', 'Finance Officer', 'Pastor', 'Office Staff'])->pluck('name') as $role) {
            $this->download(role: $role)->assertForbidden();
        }
        auth()->logout();
        $this->get(route('finance.weekly-report.pdf', self::WEEK))->assertRedirect(route('login'));
    }

    public function test_it_has_every_part_in_order_each_starting_afresh_and_numbered(): void
    {
        $this->week();

        $response = $this->download()->assertOk();
        $pages = $this->pdfPages($response);

        $this->assertSame(6, $this->pageCount($response));
        $this->assertCount(6, $pages);
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('Page ' . ($i + 1) . ' of 6', $page);
        }

        [$cover, $bank, $analysis, $analysisEnd, $returns, $notes] = $pages;
        $this->assertStringContainsString('BANK DEPOSITS & BALANCES', $bank);
        foreach ([$cover, $returns, $notes] as $page) {
            $this->assertStringContainsString('ASSEMBLIES OF GOD, GHANA RHEMA ASSEMBLY, ATONSU CENTRAL', $page);
        }
        foreach ([$cover, $analysis, $returns, $notes] as $page) {
            $this->assertStringContainsString('For the week ending 11th October, 2026', $page);
        }
        $this->assertStringContainsString('OCTOBER 2026 ANALYSIS', $analysis);
        $this->assertStringContainsString('NET INCOME -1,251.25', $analysisEnd);
        $this->assertStringContainsString('STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS', $returns);
        $this->assertStringContainsString('Tithes N1 1,000.00 Book Sales N2 45.50', $returns);
        $this->assertStringContainsString('TOTAL RECEIPTS 1,049.50', $returns);
        $this->assertStringContainsString('TOTAL PAYMENTS 2,300.75 CASH & CASH EQUIVALENT -1,251.25', $returns);
        $this->assertStringContainsString('NOTES TO WEEKLY RETURNS', $notes);
        $this->assertStringContainsString('New roof', $notes);
        $this->assertStringContainsString('WEEKLY FINANCIAL REPORT', $cover);
        $this->assertStringContainsString('TOTAL RECEIPT: 1,049.50 LESS: CASH PAYMENTS 2,300.75 CASH & CASH EQUIVALENT -1,251.25', $cover);
        $this->assertStringContainsString('ACCOUNTANT TREASURER FINANCE MANAGER AUDITOR', $cover);

        // Each page holds its own part only.
        $headings = ['WEEKLY FINANCIAL REPORT', 'STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS', 'NOTES TO WEEKLY RETURNS'];
        foreach ([$cover, $returns, $notes] as $i => $page) {
            $this->assertSame([$headings[$i]], array_values(array_filter($headings, fn (string $h) => str_contains($page, $h))), $headings[$i]);
        }
        foreach ($headings as $heading) {
            $this->assertStringNotContainsString($heading, $analysis . $analysisEnd);
        }
    }

    /** The sizes, in points, that the PDF's text is set in. */
    private function textSizes(TestResponse $response): array
    {
        preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $response->getContent(), $streams);
        $sizes = [];
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content !== false && preg_match_all('~/F\d+\s+([\d.]+)\s+Tf~', $content, $found)) {
                array_push($sizes, ...array_map('floatval', $found[1]));
            }
        }
        $sizes = array_values(array_unique($sizes));
        sort($sizes);

        return $sizes;
    }

    /** Money on every part of the report: many lines, a bank opening balance and a transfer. */
    private function fullWeek(): void
    {
        $this->account('1522', 'Fidelity', 'Asset', '1000');
        $this->account('1100', 'Cash on Hand', 'Asset', '1000');
        $this->week();
        foreach (range(4300, 4311) as $code) {
            $this->account((string) $code, "A long income account name number {$code}", 'Income');
            $this->tx((string) $code, '1234567.89', ['description' => 'Offering from a very long description that has to wrap onto another line', 'payer_name' => 'Somebody With A Long Name']);
        }
        app(\App\Services\OpeningBalances::class)->save([$this->a['1523']->id => 123456789, $this->a['1522']->id => 100], '2026-10-04');
        app(\App\Services\LedgerService::class)->postEntry([
            ['account_id' => $this->a['1522']->id, 'debit' => 50, 'credit' => 0],
            ['account_id' => $this->a['1523']->id, 'debit' => 0, 'credit' => 50],
        ], '2026-10-08', 'Transfer', 'bank_transfer');
    }

    public function test_the_cover_note_and_bank_page_are_one_page_each_and_every_page_is_numbered(): void
    {
        $this->fullWeek();

        $response = $this->download()->assertOk();
        $pages = $this->pdfPages($response);
        $count = $this->pageCount($response);

        $this->assertCount($count, $pages);
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('Page ' . ($i + 1) . " of {$count}", $page);
            $this->assertSame(1, preg_match_all('~Page \d+ of \d+~', $page));
        }
        // The cover note begins and ends on page 1, the bank page on page 2.
        $this->assertStringContainsString('WEEKLY FINANCIAL REPORT', $pages[0]);
        $this->assertStringContainsString('AUDITOR', $pages[0]);
        $this->assertStringContainsString('BANK DEPOSITS & BALANCES', $pages[1]);
        $this->assertStringContainsString('TOTAL DEPOSITS & BALANCES', $pages[1]);
        $this->assertStringContainsString('transferred from ATWIMA RURAL BANK A/C 51.', $pages[1]);
        $this->assertStringContainsString('AUTHENTICATE BY: AUDITOR', $pages[1]);
        $this->assertStringContainsString('OCTOBER 2026 ANALYSIS', $pages[2]);
    }

    public function test_no_text_is_smaller_than_12px_except_the_page_number(): void
    {
        $this->fullWeek();

        $sizes = $this->textSizes($this->download()->assertOk());

        // 12px is 9 points; the footer is 11px (8.25 points, written to one decimal). Headings are larger.
        $this->assertEqualsWithDelta(8.25, $sizes[0], 0.06);
        $this->assertSame(9.0, $sizes[1]);
        $this->assertGreaterThanOrEqual(12.75, end($sizes));
    }

    public function test_the_screen_keeps_its_own_sizes(): void
    {
        $html = $this->actingAs($this->user())->get(route('finance.weekly-report', self::WEEK))->assertOk()->getContent();

        $this->assertStringContainsString('font-size:15px; font-weight:bold;', $html);   // page headings
        $this->assertStringContainsString('font-size:16px; font-weight:bold; text-decoration:underline;', $html);   // cover
        $this->assertStringContainsString('page-break-inside:avoid; font-size:13px;', $html);   // analysis
    }

    public function test_the_cedi_sign_ampersand_and_dash_are_written_in_a_font_that_has_them(): void
    {
        $this->week();

        $response = $this->download()->assertOk();
        $all = implode(' ', $this->pdfPages($response));

        foreach (['GH₵ 45.50', 'Books & pens —', 'Bible Studies — Extra', 'CASH & CASH EQUIVALENT'] as $words) {
            $this->assertStringContainsString($words, $all);
        }
        $this->assertStringNotContainsString('&amp;', $all);
        preg_match_all('~/BaseFont\s*/([^\s/>\]]+)~', $response->getContent(), $fonts);
        $this->assertNotEmpty($fonts[1]);
        foreach ($fonts[1] as $font) {
            $this->assertStringContainsString('DejaVu', $font);
        }
        // ...and that font really has a cedi sign (U+20B5), in both weights used.
        foreach (['DejaVuSans.ufm', 'DejaVuSans-Bold.ufm'] as $metrics) {
            $this->assertStringContainsString("\nU 8373 ;", file_get_contents(base_path("vendor/dompdf/dompdf/lib/fonts/{$metrics}")));
        }
    }

    public function test_the_warnings_are_not_in_the_pdf(): void
    {
        $this->week();
        $this->tx('4708', '9.00', cash: '1200');   // money outside the church's accounts
        Transaction::create([
            'type' => 'Other', 'category' => 'Income', 'account_id' => $this->a['4708']->id, 'amount' => '777.00',
            'transaction_date' => '2026-10-07', 'payment_method' => 'Cash', 'status' => 'Confirmed',
        ]);                                        // no ledger entry
        $this->assertGreaterThan(0, $this->screen()->query('//*[@data-check]')->length);

        $all = implode(' ', $this->pdfPages($this->download()->assertOk()));

        foreach (['Please check', 'no ledger posting', 'outside the church', '777.00', 'Bank Account'] as $words) {
            $this->assertStringNotContainsString($words, $all);
        }
    }

    public function test_the_tithe_note_prints_the_split_without_naming_givers(): void
    {
        $this->week();

        $notes = $this->pdfPages($this->download())[5];

        $this->assertStringContainsString('N1 TITHES 80% 800.00 20% 200.00 TOTAL 1,000.00', preg_replace('/\x{00A0}\s*/u', '', $notes));
        $this->assertStringNotContainsString('Tithegiver', $notes);
        $this->assertStringContainsString('A visitor', $notes);
    }

    public function test_long_notes_run_onto_more_pages_at_the_end(): void
    {
        foreach (range(1, 70) as $i) {
            $this->tx('4708', '1.00', ['description' => "Book number {$i}"]);
        }

        $response = $this->download()->assertOk();
        $pages = $this->pdfPages($response);
        $count = $this->pageCount($response);

        $this->assertGreaterThan(6, $count);
        $this->assertCount($count, $pages);
        foreach ($pages as $i => $page) {
            $this->assertStringContainsString('Page ' . ($i + 1) . " of {$count}", $page);
        }
        $this->assertStringContainsString('WEEKLY FINANCIAL REPORT', $pages[0]);
        $this->assertStringContainsString('BANK DEPOSITS & BALANCES', $pages[1]);
        $this->assertStringContainsString('OCTOBER 2026 ANALYSIS', $pages[2]);
        $this->assertStringContainsString('STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS', $pages[4]);
        $this->assertStringNotContainsString('Book number', implode(' ', array_slice($pages, 0, 5)));
        // The notes start on page 6 and run to the last page.
        $this->assertStringContainsString('NOTES TO WEEKLY RETURNS', $pages[5]);
        $this->assertStringContainsString('Book number 1 ', $pages[5]);
        foreach (array_slice($pages, 5) as $page) {
            $this->assertStringContainsString('Book number', $page);
        }
        $this->assertStringContainsString('Book number 70', $pages[$count - 1]);
    }

    public function test_it_uses_the_typed_title_and_otherwise_the_suggested_one(): void
    {
        $typed = $this->pdfPages($this->download(self::WEEK + ['title' => 'Harvest week & thanksgiving']));
        $this->assertStringContainsString('Harvest week & thanksgiving', $typed[0]);
        $this->assertStringContainsString('Harvest week & thanksgiving', $typed[1]);
        $this->assertStringContainsString('Harvest week & thanksgiving', $typed[2]);
        $this->assertStringContainsString('Harvest week & thanksgiving', $typed[4]);

        Carbon::setTestNow('2026-10-14 09:00:00');
        $default = $this->download([])->assertOk();
        $this->assertStringContainsString('Weekly-Report-2026-10-05-to-2026-10-11.pdf', $default->headers->get('Content-Disposition'));
        $this->assertStringContainsString('For the week ending 11th October, 2026', $this->pdfPages($default)[0]);
    }

    public function test_an_empty_week_still_gives_every_page(): void
    {
        $response = $this->download()->assertOk()->assertHeader('Content-Type', 'application/pdf');
        [$cover, , , , $returns, $notes] = $this->pdfPages($response);

        $this->assertSame(6, $this->pageCount($response));
        $this->assertStringContainsString('TOTAL RECEIPTS 0.00', $returns);
        $this->assertStringContainsString('No entries in this period, so there are no notes.', $notes);
        $this->assertStringContainsString('TOTAL RECEIPT: 0.00', $cover);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function badDates(): array
    {
        return [
            'backwards'  => [['from' => '2026-10-11', 'to' => '2026-10-05'], 'to'],
            'only From'  => [['from' => '2026-10-05'], 'to'],
            'only To'    => [['to' => '2026-10-05'], 'from'],
            'not a date' => [['from' => 'yesterday', 'to' => '2026-10-05'], 'from'],
        ];
    }

    #[DataProvider('badDates')]
    public function test_bad_dates_are_refused_like_the_screen(array $query, string $field): void
    {
        $response = $this->download($query);

        $response->assertRedirect(route('finance.weekly-report'))->assertSessionHasErrors($field);
        $this->assertNull($response->headers->get('Content-Disposition'));
    }

    public function test_too_many_entries_are_refused_with_an_explanation(): void
    {
        config(['weekly_report.pdf_max_entries' => 2]);
        foreach (range(1, 5) as $i) {
            $this->tx('4200', '1.00');             // tithe entries are not listed, so not counted
        }
        $this->tx('4708', '1.00');
        $this->tx('4708', '2.00');
        $this->download()->assertOk();

        $this->tx('4708', '3.00');

        $this->download()->assertRedirect()->assertSessionHasErrors('pdf');
        $this->followingRedirects()->actingAs($this->user())->get(route('finance.weekly-report.pdf', self::WEEK))
            ->assertOk()->assertSee('These dates have 3 entries, too many for a PDF (at most 2).');
    }

    public function test_a_chart_without_the_cash_group_returns_to_the_screen(): void
    {
        Account::query()->delete();

        $this->download()->assertRedirect(route('finance.weekly-report', self::WEEK + ['title' => 'For the week ending 11th October, 2026']));
    }

    public function test_opening_and_downloading_change_no_data(): void
    {
        $this->week();
        $user = $this->user();
        $tables = ['transactions', 'journal_entries', 'journal_lines', 'accounts', 'payment_vouchers', 'members'];
        $before = array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|drop|create|truncate)\b/i', $query->sql) && ! str_contains($query->sql, '`sessions`')) {
                $writes[] = $query->sql;
            }
        });

        $this->actingAs($user)->get(route('finance.weekly-report', self::WEEK))->assertOk();
        $this->actingAs($user)->get(route('finance.weekly-report.pdf', self::WEEK))->assertOk();

        $this->assertSame([], $writes);
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toJson(), $tables));
    }
}
