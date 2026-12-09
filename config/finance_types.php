<?php

/*
 * The Finance transaction types and the accounts each one may be posted to.
 *
 * Accounts are listed by code, so a list can be changed here alone. A type with no list
 * (the old First Fruit and Pledge, which are no longer offered for new records) may post to any income or expense account.
 *
 * Asset and Liability entries are not governed by these lists: they post to an account of
 * that kind.
 */
return [

    /* Offered for new transactions, in this order. The database enum must hold each one. */
    'types' => [
        'Tithe', 'Offering', 'Project Offering', 'Harvest', 'Seed', 'Donation', 'Expense', 'Other',
        'Revival/Retreat/Seminar', 'Departments', 'Unknown MOMO', 'Fund Raising', 'All Night',
    ],

    'accounts' => [
        'Tithe'                   => ['4200'],
        'Offering'                => ['4101', '4102', '4103', '4104', '4105'],
        'Project Offering'        => ['4500'],
        'Harvest'                 => ['4300'],
        'Seed'                    => ['4712'],
        'Donation'                => ['4412'],
        'Revival/Retreat/Seminar' => ['4706'],
        'Departments'             => ['4401', '4402', '4403', '4404', '4405', '4406', '4407', '4408', '4409', '4410', '4411', '4414', '4710'],
        'Unknown MOMO'            => ['4413'],
        'Fund Raising'            => ['4702'],
        'All Night'               => ['4704'],
        'Other'                   => ['4700', '4701', '4703', '4705', '4707', '4708', '4709', '4711'],
    ],

    /* These types take every active, postable expense account. */
    'any_expense_account' => ['Expense'],
];
