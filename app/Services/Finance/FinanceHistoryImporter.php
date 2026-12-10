<?php

namespace App\Services\Finance;

use App\Models\FinanceHistoryImport;
use App\Models\FinanceHistoryLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loads historical figures (the Jan to Jun 2026 workbook) from a CSV into finance_history_lines.
 *
 * Columns: year,month,section,line,sub_line,amount. A row with no sub_line is the line's figure for
 * the month; rows with a sub_line break it down and must add up exactly to it. This writes ONLY the two
 * history tables: no transactions, journal entries, loan repayments or balances, ever.
 *
 * parse() checks a file and reports every problem with its line number, without writing anything.
 * import() writes only a file with no problems whose totals equal the totals the user typed.
 */
class FinanceHistoryImporter
{
    public const HEADER = ['year', 'month', 'section', 'line', 'sub_line', 'amount'];

    /**
     * @return array{errors: list<string>, rows: list<array>, months: list<int>, income: int, expense: int, balance: int, lines: int}
     */
    public function parse(string $csv): array
    {
        $errors = [];
        $rows = [];
        $config = config('weekly_report.excel.history');
        $refs = $this->refs();

        if (! is_array($config)) {
            return $this->result(['The history import is switched off (config weekly_report.excel.history).'], []);
        }

        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = preg_split('/\r\n|\n|\r/', trim($csv));
        $header = array_map(fn ($c) => strtolower(trim((string) $c)), str_getcsv((string) array_shift($lines), ',', '"', ''));
        if ($header !== self::HEADER) {
            return $this->result(['The first line must be exactly: ' . implode(',', self::HEADER) . '.'], []);
        }

        $seen = [];
        foreach ($lines as $i => $text) {
            $n = $i + 2;   // the file's line number
            if (trim($text) === '') {
                continue;
            }
            $cells = array_map('trim', str_getcsv($text, ',', '"', ''));
            if (count($cells) !== 6) {
                $errors[] = "Line {$n}: expected 6 columns, found " . count($cells) . '.';
                continue;
            }
            [$year, $month, $section, $line, $sub, $amount] = $cells;
            $problem = null;

            if (! ctype_digit($year) || (int) $year !== (int) $config['year']) {
                $problem = "year must be {$config['year']}";
            } elseif (! ctype_digit($month) || ! in_array((int) $month, $config['months'], true)) {
                $problem = 'month must be ' . $this->monthRange($config['months']) . ' (July and later are not history)';
            } elseif (! in_array($section = strtolower($section), ['income', 'expense'], true)) {
                $problem = 'section must be income or expense';
            } elseif (! ($ref = $this->refFor($refs[$section], $line))) {
                $problem = "line \"{$line}\" is not one of the {$section} lines (" . implode(', ', array_map(fn ($d) => $d['ref'] . ' ' . $d['label'], $refs[$section])) . ')';
            } elseif (mb_strlen($sub) > 150) {
                $problem = 'sub_line is longer than 150 characters';
            } elseif ($sub !== '' && ($allowed = config("weekly_report.excel.sub_lines.{$ref}")) && ! in_array($sub, $allowed, true)) {
                $problem = "sub_line \"{$sub}\" is not one of: " . implode(', ', $allowed);
            } elseif (($pesewas = $this->pesewas($amount)) === null) {
                $problem = "amount \"{$amount}\" is not a number with at most 2 decimals";
            } elseif ($pesewas < 0) {
                $problem = 'amount must not be negative';
            }
            if ($problem) {
                $errors[] = "Line {$n}: {$problem}.";
                continue;
            }

            $key = "{$month}|{$ref}|" . mb_strtolower($sub);
            if (isset($seen[$key])) {
                $errors[] = "Line {$n}: repeats line {$seen[$key]} (same month, line and sub-line).";
                continue;
            }
            $seen[$key] = $n;
            $rows[] = ['year' => (int) $year, 'month' => (int) $month, 'section' => $section, 'ref' => $ref,
                'line' => $this->labelFor($refs[$section], $ref), 'sub_line' => $sub, 'amount' => $pesewas];
        }

        return $this->result(array_merge($errors, $errors ? [] : $this->consistency($rows)), $rows);
    }

    /**
     * Writes a checked file. Throws a ValidationException (nothing written) when the file has problems,
     * the typed totals do not match it, or it covers months that are already imported and $replace is off.
     *
     * @param  array{income: int, expense: int, balance: int}  $expected  pesewas
     */
    public function import(string $csv, array $expected, bool $replace, ?User $by, string $label, ?string $fileName = null): FinanceHistoryImport
    {
        $parsed = $this->parse($csv);
        $this->refuse($parsed['errors']);
        $this->refuse($parsed['rows'] ? [] : ['The file has no figures.']);
        $this->refuse($this->reconcile($parsed, $expected));

        return DB::transaction(function () use ($parsed, $csv, $replace, $by, $label, $fileName) {
            $clash = FinanceHistoryImport::active()
                ->whereHas('lines', fn ($q) => $q->where('year', $parsed['rows'][0]['year'])->whereIn('month', $parsed['months']))
                ->lockForUpdate()->get();

            if ($clash->isNotEmpty() && ! $replace) {
                $this->refuse(['These months are already imported (' . $clash->pluck('label')->implode(', ') . '). Nothing was changed: replace them on purpose, or leave them.']);
            }
            foreach ($clash as $old) {
                $old->update(['status' => FinanceHistoryImport::SUPERSEDED, 'superseded_at' => now()]);
            }

            $import = FinanceHistoryImport::create([
                'label' => $label, 'source' => $label, 'file_name' => $fileName, 'file_sha256' => hash('sha256', $csv),
                'row_count' => count($parsed['rows']), 'income_pesewas' => $parsed['income'], 'expense_pesewas' => $parsed['expense'],
                'status' => FinanceHistoryImport::ACTIVE, 'imported_by' => $by?->id, 'imported_at' => now(),
            ]);

            foreach ($parsed['rows'] as $row) {
                FinanceHistoryLine::create([
                    'import_id' => $import->id, 'year' => $row['year'], 'month' => $row['month'], 'section' => $row['section'],
                    'ref' => $row['ref'], 'line' => $row['line'], 'sub_line' => $row['sub_line'], 'amount_pesewas' => $row['amount'],
                    'source' => $label,
                ]);
            }

            return $import;
        });
    }

    /** The typed totals against the file's: income, expenditure (with the Harvest and Project mirror lines), and balance. */
    public function reconcile(array $parsed, array $expected): array
    {
        $errors = [];
        foreach (['income' => 'Income', 'expense' => 'Expenditure', 'balance' => 'Balance'] as $key => $name) {
            if (($expected[$key] ?? null) !== $parsed[$key]) {
                $errors[] = "{$name} does not match: the file adds up to " . $this->cedis($parsed[$key]) . ', you typed ' . (isset($expected[$key]) ? $this->cedis($expected[$key]) : 'nothing') . '.';
            }
        }

        return $errors;
    }

    /** "1,239,041.60" or "1239041.6" to pesewas; null when it is not a plain amount. Negative amounts return a negative number. */
    public function pesewas(string $amount): ?int
    {
        $amount = str_replace(',', '', trim($amount));
        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $amount, $m)) {
            return null;
        }
        $value = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');

        return $m[1] === '-' ? -$value : $value;
    }

    public function cedis(int $pesewas): string
    {
        return number_format($pesewas / 100, 2);
    }

    // ── internals ─────────────────────────────────────────────

    /** The rules that need the whole file: sub-lines add up exactly to their line, and the mirror lines equal the income lines. */
    private function consistency(array $rows): array
    {
        $errors = [];
        $line = [];   // "month|ref" => pesewas of the line itself
        $subs = [];   // "month|ref" => sum of its sub-lines
        foreach ($rows as $row) {
            $key = "{$row['month']}|{$row['ref']}";
            if ($row['sub_line'] === '') {
                $line[$key] = $row['amount'];
            } else {
                $subs[$key] = ($subs[$key] ?? 0) + $row['amount'];
            }
        }

        foreach ($subs as $key => $sum) {
            [$month, $ref] = explode('|', $key);
            if (! isset($line[$key])) {
                $errors[] = "Month {$month}, {$ref}: has sub-lines but no row for the line itself (leave sub_line empty for it).";
            } elseif ($sum !== $line[$key]) {
                $errors[] = "Month {$month}, {$ref}: the sub-lines add up to " . $this->cedis($sum) . ', which is ' . ($sum > $line[$key] ? 'more' : 'less') . ' than the line (' . $this->cedis($line[$key]) . '). '
                    . 'When a line has sub-lines for a month they must add up exactly to it: fix the amounts, add the missing sub-line, or give no sub-lines for that line and month.';
            }
        }

        foreach (config('weekly_report.excel.expense') as $definition) {
            if (empty($definition['mirror'])) {
                continue;
            }
            foreach (array_unique(array_column($rows, 'month')) as $month) {
                $own = $line["{$month}|{$definition['ref']}"] ?? 0;
                $source = $line["{$month}|{$definition['mirror']}"] ?? 0;
                if ($own !== $source) {
                    $errors[] = "Month {$month}: {$definition['ref']} {$definition['label']} (" . $this->cedis($own) . ") must equal {$definition['mirror']} (" . $this->cedis($source) . ').';
                }
            }
        }

        return $errors;
    }

    private function result(array $errors, array $rows): array
    {
        $line = fn (array $row) => $row['sub_line'] === '';
        $mirrors = array_column(array_filter(config('weekly_report.excel.expense'), fn ($d) => ! empty($d['mirror'])), 'mirror', 'ref');

        $income = 0;
        $expense = 0;
        foreach ($rows as $row) {
            if (! $line($row)) {
                continue;
            }
            if ($row['section'] === 'income') {
                $income += $row['amount'];
                // The expenditure side repeats the mirrored income lines, so count them once from the income line.
                if (in_array($row['ref'], $mirrors, true)) {
                    $expense += $row['amount'];
                }
            } elseif (! isset($mirrors[$row['ref']])) {
                $expense += $row['amount'];
            }
        }

        return ['errors' => $errors, 'rows' => $rows, 'months' => array_values(array_unique(array_column($rows, 'month'))),
            'income' => $income, 'expense' => $expense, 'balance' => $income - $expense, 'lines' => count($rows)];
    }

    /** @return array{income: list<array>, expense: list<array>} */
    private function refs(): array
    {
        return ['income' => config('weekly_report.excel.income'), 'expense' => config('weekly_report.excel.expense')];
    }

    private function refFor(array $definitions, string $line): ?string
    {
        foreach ($definitions as $d) {
            if (strcasecmp($d['ref'], $line) === 0 || strcasecmp($d['label'], $line) === 0) {
                return $d['ref'];
            }
        }

        return null;
    }

    private function labelFor(array $definitions, string $ref): string
    {
        return collect($definitions)->firstWhere('ref', $ref)['label'];
    }

    private function monthRange(array $months): string
    {
        return min($months) . ' to ' . max($months);
    }

    private function refuse(array $errors): void
    {
        if ($errors) {
            throw ValidationException::withMessages(['file' => $errors]);
        }
    }
}
