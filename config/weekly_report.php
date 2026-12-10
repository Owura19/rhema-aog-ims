<?php

/*
 * The weekly financial report: which accounts make up each line, in the order of the
 * church's workbook.
 *
 * A line lists account `codes`. Accounts whose codes differ between databases are listed
 * by exact account `names` instead (an Income account on a receipt line, an Expense
 * account on a payment line). Money on an account that is in no line is still reported,
 * as a line under the account's own name.
 */
return [

    /* Cash and bank accounts are the asset accounts under this group. */
    'cash_group_code' => '1000',

    /* Money set against these equity accounts is an opening balance, not a receipt or payment. */
    'opening_equity_codes' => ['3200'],

    /* The church's 11 accounts, in the order of the "Bank deposits and balances" page. */
    'church_accounts' => ['1523', '1524', '1522', '1536', '1528', '1532', '1530', '1531', '1527', '1526', '1534'],

    /* Other cash accounts that money is expected to pass through, so no warning: Cash on Hand. */
    'unchecked_cash_accounts' => ['1100'],

    /* The church's headings, printed at the top of every page, above that page's own heading. */
    'church_headings' => ['ASSEMBLIES OF GOD, GHANA', 'RHEMA ASSEMBLY, ATONSU CENTRAL'],

    /* Each page's own heading; the title line follows it. */
    'page_headings' => [
        'returns' => 'STATEMENT OF WEEKLY RECEIPTS AND PAYMENTS',
        'bank'    => 'BANK DEPOSITS & BALANCES',
        'notes'   => 'NOTES TO WEEKLY RETURNS',
        'cover'   => 'WEEKLY FINANCIAL REPORT',
    ],

    /*
     * Page 3, in the workbook's wording ("RCEIPT" there is corrected). Loan repayments have their
     * own line, apart from the cash payments; under the cash line is what is still owed on
     * `loan_account_code`.
     */
    'cover' => [
        'section'        => 'FINANCIAL REPORT',
        'total_receipts' => 'TOTAL RECEIPT:',
        'total_payments' => 'LESS: CASH PAYMENTS',
        'loan_repayments' => 'LESS: LOAN REPAYMENTS',
        'balance'        => 'CASH & CASH EQUIVALENT',
        'loan_balance'   => 'TEMPLE CONSTRUCTION LOAN BALANCE',
        'loan_account_code' => '2100',                                  // Loans Payable
        'signatures'     => ['ACCOUNTANT', 'TREASURER', 'FINANCE MANAGER'], // side by side
        'auditor'        => 'AUDITOR',                                      // below them
    ],

    /*
     * The analysis page: money placed by what it is, in the sections of the workbook's analysis
     * sheet.
     *
     * Receipts go to the line that lists their income account, wherever the money was received.
     * Tithe is split between two sections instead (80% / 20%, as on page 1).
     *
     * Payments go to the section of the cash or bank account they were paid from, when that is
     * one of `accounts` below; otherwise to the section that lists their expense account.
     *
     * Money matched by no line or list is shown under "Other accounts". `names` are for accounts
     * whose codes differ between databases. A line with `always` is printed even when empty; one
     * with `by_day` is printed once for each day that has money.
     */
    'analysis' => [
        'church'  => 'RHEMA ASSEMBLY OF GOD - ATONSU CENTRAL',
        'address' => 'P.O.BOX AH8072 AHINSAN KUMASI',

        'tithe' => ['remaining' => 'akrb_51', 'tithe_on_tithe' => 'tithe_on_tithe'],

        'sections' => [
            [
                'key' => 'akrb_51', 'heading' => 'ATWIMA RURAL BANK A/C 51', 'accounts' => ['1523'],
                'paid_label' => 'General payments from AKRB A/C #51',
                'lines' => [
                    ['label' => '1ST SERVICE', 'codes' => ['4101']],
                    ['label' => '2ND SERVICE', 'codes' => ['4102']],
                    ['label' => 'JOINT SERVICE', 'codes' => ['4103']],
                    ['label' => 'TUESDAY', 'codes' => ['4104']],
                    ['label' => 'FRIDAY', 'codes' => ['4105']],
                    ['label' => 'SEED SOWING', 'names' => ['Seed Sowing']],
                    ['label' => 'FUNDRAISING', 'codes' => ['4702']],
                    ['label' => 'WATCHNIGHT', 'codes' => ['4704']],
                    ['label' => 'EXCHANGE OF PULPIT', 'codes' => ['4411']],
                    ['label' => 'DONATION RECEIVED', 'codes' => ['4412']],
                ],
                // General expenses: administration, other expenses and assets bought.
                'expense_codes' => ['5102', '5201', '5202', '5203', '5204', '5205', '5301', '5302', '5303', '5304', '5305', '5306',
                    '5307', '5309', '5310', '5311', '5312', '5313', '1410', '1420', '1430', '1440'],
                'expense_names' => ['Bank Charges', 'Atonsu District / Ash East / AG Ghana', 'Meetings', 'Official Entertainment'],
            ],
            [
                'key' => 'akrb_52', 'heading' => 'ATWIMA KWANWOMA RURAL BANK ACCOUNT # 52', 'accounts' => ['1524'],
                'paid_label' => 'Revival expenses from AKRB A/C #52',
                'lines' => [['label' => 'REVIVAL', 'codes' => ['4706'], 'by_day' => true]],
                'expense_codes' => ['5308'],
            ],
            [
                'key' => 'fidelity', 'heading' => 'FIDELITY BANK ACCOUNT', 'accounts' => ['1522'],
                'paid_label' => 'Payments from Fidelity Bank',
                'lines' => [],
            ],
            [
                'key' => 'harvest', 'heading' => 'CREDIT UNION HARVEST ACCOUNT', 'accounts' => ['1536'],
                'paid_label' => 'Harvest & Day Born A/C',
                'lines' => [
                    ['label' => 'HARVEST PROCEEDS', 'codes' => ['4300'], 'always' => true],
                    ['label' => 'PROJECT OFFERING', 'codes' => ['4500'], 'always' => true],
                ],
            ],
            [
                'key' => 'scholarship', 'heading' => 'CREDIT UNION SCHOLARSHIP ACCOUNT', 'accounts' => ['1528'],
                'paid_label' => 'Scholarship fund A/C',
                'lines' => [['label' => 'SCHOLARSHIP FUND', 'codes' => ['4707'], 'always' => true]],
                'expense_codes' => ['5106'],
            ],
            [
                // 1535 is a second account with the same bank number as 1530.
                'key' => 'funeral', 'heading' => 'CREDIT UNION FUNERAL A/C', 'accounts' => ['1530', '1535'],
                'paid_label' => 'Funeral A/C',
                'lines' => [['label' => 'FUNERAL DUES', 'codes' => ['4405'], 'always' => true]],
            ],
            [
                'key' => 'sunday_school', 'heading' => 'CREDIT UNION SUNDAY SCHOOL A/C', 'accounts' => ['1531'],
                'paid_label' => 'Sunday School A/C',
                'lines' => [
                    ['label' => 'SUNDAY SCHOOL OFFERING', 'codes' => ['4404'], 'always' => true],
                    ['label' => 'SUNDAY SCHOOL - BOOK SALES', 'codes' => ['4708'], 'always' => true],
                ],
            ],
            [
                'key' => 'wednesday', 'heading' => 'WEDNESDAY PRAYER A/C', 'accounts' => ['1532'],
                'paid_label' => 'Wednesday Prayer A/C',
                'lines' => [['label' => 'PRAYER MEETING OFFERING', 'codes' => ['4408'], 'always' => true]],
            ],
            [
                'key' => 'tithe_on_tithe', 'heading' => 'CREDIT UNION TITHE ON TITHE A/C', 'accounts' => ['1527'],
                'paid_label' => 'Tithe on Tithe A/C',
                'lines' => [],   // the 20% of the tithe
            ],
            [
                'key' => 'statutory', 'heading' => 'CREDIT UNION STATUTORY PAYMENT A/C', 'accounts' => ['1526'],
                'paid_label' => 'Statutory A/C',
                'lines' => [],
            ],
            [
                'key' => 'auxiliary', 'heading' => 'CREDIT UNION MERGED A/C (AUXILIARY GROUPS)', 'accounts' => ['1534'],
                'paid_label' => 'Auxiliary Groups',
                'lines' => [
                    ['label' => 'WELFARE', 'codes' => ['4407'], 'always' => true],
                    ['label' => 'CHILDREN CHURCH OFFERING', 'codes' => ['4403'], 'always' => true],
                    ['label' => 'CHILD DEDICATION', 'codes' => ['4703'], 'always' => true],
                    ['label' => 'HOUSE OF PRAISE A/G', 'codes' => ['4409'], 'always' => true],
                    ['label' => 'MARANATHA A/G', 'codes' => ['4410'], 'always' => true],
                    ['label' => 'YOUTH MINISTRY', 'codes' => ['4414'], 'always' => true],
                    ['label' => 'WOMEN MINISTRY', 'codes' => ['4402'], 'always' => true],
                    ['label' => 'MEN MINISTRY', 'codes' => ['4401'], 'always' => true],
                    ['label' => "CHRIST AMBASSADORS (CA's)", 'codes' => ['4406'], 'always' => true],
                    ['label' => 'UNKNOWN MOBILE MONEY LOCATION', 'codes' => ['4413'], 'always' => true],
                    ['label' => 'MISSIONS DAY CELEBRATION', 'codes' => ['4709'], 'always' => true],
                    ['label' => 'INTEREST RECEIVED', 'codes' => ['4711'], 'always' => true],
                    ['label' => 'JOY FELLOWSHIP', 'codes' => ['4710'], 'always' => true],
                ],
                // Department and event expenses.
                'expense_codes' => ['5101', '5103', '5104', '5105', '5314', '5315'],
                'expense_names' => ["Christ Ambassadors (CA's)", 'Youth Ministry', 'Joy Fellowship'],
            ],
        ],
    ],

    /*
     * Page "Bank Deposits & Balances": the church's accounts under the workbook's names (in
     * the order of church_accounts), and its signature lines.
     */
    'bank_page' => [
        'names' => [
            '1523' => 'ATWIMA RURAL BANK A/C 51',
            '1524' => 'ATWIMA RURAL BANK A/C 52',
            '1522' => 'FIDELITY BANK',
            '1536' => 'C/U - HARVEST & PROJECT A/C',
            '1528' => 'C/U - SCHOLARSHIP SCHEME',
            '1532' => 'C/U - WEDNESDAY PRAYER',
            '1530' => 'C/U - FUNERAL WELFARE',
            '1531' => 'C/U - SUNDAY SCHOOL DEPARTMENT',
            '1527' => 'C/U - 20% TITHE ON TITHE',
            '1526' => 'C/U - STATUTORY A/C',
            '1534' => 'C/U - AUXILIARY DEPARTMENTS',
        ],
        'signatures' => ['PREPARED BY: ACCOUNTANT', 'CHECKED BY: TREASURER', 'VERIFIED BY: FINANCE MANAGER', 'AUTHENTICATE BY: AUDITOR'],
    ],

    /*
     * A PDF that would list more entries than this is refused: it takes too long and too much
     * memory to make (800 take about 10 seconds and 270 MB). A week lists around a hundred.
     */
    'pdf_max_entries' => 800,

    'receipts' => [
        ['key' => 'tithes', 'label' => 'Tithes', 'codes' => ['4200']],
        ['key' => 'main_offertory', 'label' => 'Main Offertory', 'codes' => ['4101', '4102', '4103']], // English, Twi, Joint
        ['key' => 'seed_sowing', 'label' => 'Seed Sowing', 'names' => ['Seed Sowing']],
        ['key' => 'harvest_project', 'label' => 'Harvest & Project', 'codes' => ['4300', '4500']],
        ['key' => 'revival', 'label' => 'Revival/Retreat & Seminars', 'codes' => ['4706']],
        ['key' => 'welfare', 'label' => 'Welfare', 'codes' => ['4407']],
        ['key' => 'sunday_school', 'label' => 'Sunday School', 'codes' => ['4404']],
        ['key' => 'scholarship_fund', 'label' => 'Scholarship fund', 'codes' => ['4707']],
        ['key' => 'children', 'label' => 'Children Ministry', 'codes' => ['4403']],
        ['key' => 'wednesday_prayers', 'label' => 'Wednesday Prayers', 'codes' => ['4408']],
        ['key' => 'funeral', 'label' => 'Funeral', 'codes' => ['4405']],
        ['key' => 'house_of_praise', 'label' => 'House of Praise A/G', 'codes' => ['4409']],
        ['key' => 'maranatha', 'label' => 'Maranatha A/G', 'codes' => ['4410']],
        ['key' => 'pulpit_exchange', 'label' => 'Exchange of Pulpit', 'codes' => ['4411']],
        ['key' => 'donation_received', 'label' => 'Donation Received', 'codes' => ['4412']],
        ['key' => 'unknown_momo', 'label' => 'Unknown Mobile Money', 'codes' => ['4413']],
        ['key' => 'youth_ministry', 'label' => 'Youth Ministry', 'codes' => ['4414']],
        ['key' => 'men', 'label' => 'Men Ministry', 'codes' => ['4401']],
        ['key' => 'women', 'label' => 'Women Ministry', 'codes' => ['4402']],
        ['key' => 'christ_ambassadors', 'label' => "CA's", 'codes' => ['4406']],
        ['key' => 'friday_service', 'label' => 'Friday Service', 'codes' => ['4105']],
        ['key' => 'tuesday_service', 'label' => 'Tuesday Service', 'codes' => ['4104']],
        ['key' => 'book_sales', 'label' => 'Book Sales', 'codes' => ['4708']],
        ['key' => 'fundraising', 'label' => 'Fundraising', 'codes' => ['4702']],
        ['key' => 'joy_fellowship', 'label' => 'Joy Fellowship', 'codes' => ['4710']],
        ['key' => 'watchnight', 'label' => 'Watchnight', 'codes' => ['4704']],
        ['key' => 'interest', 'label' => 'Interest', 'codes' => ['4711']],
    ],

    /*
     * The Excel finance export (FinanceExport): its income and expenditure rows, each made of
     * the accounts it lists. A code that heads a group (4100, 4400, 4700, 5100...) takes in the
     * accounts under it, and money posted to the group itself. `line` borrows the accounts of
     * the weekly receipts line of that key, so the two reports agree on them (the weekly
     * "Harvest & Project" line holds two of the export's rows, so those two list their codes).
     * A row takes an account once, the first row in this order that lists it; money on any
     * other account, or on none, is shown on the export's "Unclassified" row.
     */
    'excel' => [
        'income' => [
            ['ref' => 'A1', 'label' => 'General Offering',      'codes' => ['4100']],
            ['ref' => 'A2', 'label' => 'Tithe',                 'line' => 'tithes'],
            ['ref' => 'A3', 'label' => 'Harvest Proceeds',      'codes' => ['4300']],
            ['ref' => 'A4', 'label' => 'Departmental Proceeds', 'codes' => ['4400']],
            ['ref' => 'A5', 'label' => 'Project Offering',      'codes' => ['4500']],
            // Seed Sowing is part of Others (found by name wherever it sits, as before)
            ['ref' => 'A6', 'label' => 'Others',                'codes' => ['4700'], 'line' => 'seed_sowing'],
        ],
        'expense' => [
            // The workbook's Administration also holds ten accounts that sit under 5300 in the chart (listed here,
            // so they are taken before B3 does), and Bank Charges, which the workbook has no line for.
            ['ref' => 'B1', 'label' => 'Administration', 'codes' => ['5200', '5301', '5303', '5304', '5305', '5306', '5307', '5309', '5310', '5311', '5312', '5316']],
            ['ref' => 'B2', 'label' => 'Departmentals',  'codes' => ['5100']],
            ['ref' => 'B3', 'label' => 'Others',         'codes' => ['5300']],   // what is left: 5302, 5308, 5313
            // Reporting lines only: each month's income line again, never read from payments.
            ['ref' => 'B4', 'label' => 'Harvest Proceeds', 'mirror' => 'A3'],
            ['ref' => 'B5', 'label' => 'Project Offering', 'mirror' => 'A5'],
        ],

        /*
         * Jan to Jun 2026 come from the history import (finance_history_lines), not the ledger, which starts
         * on 2026-08-02. Those months show only what was imported; July has no records anywhere and is
         * shown as "No records", never as zeros. Set to null to turn the history off.
         */
        'history' => ['year' => 2026, 'months' => [1, 2, 3, 4, 5, 6], 'no_records' => [7]],

        /* The workbook's note names for accounts whose own names differ, so history sub-lines and live accounts share a line. */
        'note_names' => [
            '4104' => 'Bible Studies - Tuesday', '4105' => 'Miracle Service - Friday',
            '4412' => 'Donation', '5303' => 'Donation', '5208' => 'Entertainment (Official)',
            '4405' => 'Funeral Dept', '5101' => 'Funeral Dept',
            '4402' => 'Women Ministry', '5105' => 'Women Ministry',
            '5203' => 'Salaries', '5204' => 'SSNIT/2nd Tier/PAYE', '5202' => 'Pension',
            '4706' => 'Revival/Retreat/Seminar',      // the income name
            '5308' => 'Retreat/Revival/Seminar',      // the expense name (the chart's and the workbook's own wording)
            '4705' => 'Satellite Churches', '5313' => 'Satellite Churches',
        ],

        /* Optional allow-list of sub-line names per row ref for the import; a ref with none accepts any name. */
        'sub_lines' => [],
    ],

    'payments' => [
        ['key' => 'revival', 'label' => 'Revival', 'codes' => ['5308']],
        ['key' => 'repairs', 'label' => 'Repairs & Maintenance', 'codes' => ['5307']],
        ['key' => 'donation', 'label' => 'Donation & Assistance', 'codes' => ['5303']],
        ['key' => 'refreshment', 'label' => 'Refreshment', 'codes' => ['5306']],
        ['key' => 'church_bus', 'label' => 'Church Bus', 'codes' => ['5102']],
        ['key' => 'general', 'label' => 'General Expenses', 'codes' => ['5201'],
            'names' => ['Atonsu District / Ash East / AG Ghana', 'Meetings', 'Official Entertainment']],
        ['key' => 'school_fees', 'label' => 'School Fees', 'codes' => ['5311']],
        ['key' => 'travel', 'label' => 'Travel & Transport', 'codes' => ['5205']],
        ['key' => 'medical', 'label' => 'Medical', 'codes' => ['5305']],
        ['key' => 'scholarship_scheme', 'label' => 'Scholarship Scheme', 'codes' => ['5106']],
        ['key' => 'statutory', 'label' => 'Statutory/SSNIT/PAYE', 'codes' => ['5204']],
        ['key' => 'salaries', 'label' => 'Salaries & Allowance', 'codes' => ['5203']],
        ['key' => 'cleaning', 'label' => 'Cleaning & Sanitation', 'codes' => ['5301']],
        ['key' => 'utility', 'label' => 'Utility', 'codes' => ['5310']],
        ['key' => 'internet', 'label' => 'Internet/Telephone', 'codes' => ['5304']],
        ['key' => 'stationery', 'label' => 'Stationery & Printing', 'codes' => ['5309']],
        ['key' => 'security', 'label' => 'Security', 'codes' => ['5312']],
        ['key' => 'council', 'label' => 'Dist/Reg/Gen. Council', 'codes' => ['5302']],
        ['key' => 'bank_charges', 'label' => 'Bank Charges', 'names' => ['Bank Charges']],
        // Department expenses, each on its own line
        ['key' => 'christ_ambassadors_expense', 'label' => "Christ Ambassadors (CA's)", 'names' => ["Christ Ambassadors (CA's)"]],
        ['key' => 'youth_ministry_expense', 'label' => 'Youth Ministry', 'names' => ['Youth Ministry']],
        ['key' => 'joy_fellowship_expense', 'label' => 'Joy Fellowship', 'names' => ['Joy Fellowship']],
    ],
];
