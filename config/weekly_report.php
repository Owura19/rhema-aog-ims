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
        'notes'   => 'NOTES TO WEEKLY RETURNS',
        'cover'   => 'WEEKLY FINANCIAL REPORT',
    ],

    /* Page 3, in the workbook's wording ("RCEIPT" there is corrected). */
    'cover' => [
        'section'        => 'FINANCIAL REPORT',
        'total_receipts' => 'TOTAL RECEIPT:',
        'total_payments' => 'LESS: CASH PAYMENTS',
        'balance'        => 'CASH & CASH EQUIVALENT',
        'signatures'     => ['ACCOUNTANT', 'TREASURER', 'FINANCE MANAGER'], // side by side
        'auditor'        => 'AUDITOR',                                      // below them
    ],

    /*
     * A PDF that would list more entries than this is refused: it takes too long and too much
     * memory to make (800 take about 20 seconds). A week lists around a hundred.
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

    'payments' => [
        ['key' => 'revival', 'label' => 'Revival', 'codes' => ['5308']],
        ['key' => 'repairs', 'label' => 'Repairs & Maintenance', 'codes' => ['5307']],
        ['key' => 'donation', 'label' => 'Donation & Assistance', 'codes' => ['5303']],
        ['key' => 'refreshment', 'label' => 'Refreshment', 'codes' => ['5306']],
        ['key' => 'church_bus', 'label' => 'Church Bus', 'codes' => ['5102']],
        ['key' => 'general', 'label' => 'General Expenses', 'codes' => ['5201']],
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
    ],
];
