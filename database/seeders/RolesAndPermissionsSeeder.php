<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * The roles and permissions production has (12 roles, 49 permissions).
 * Kept in line with production: RolesAndPermissionsSeederTest checks a fresh
 * seed gives exactly these sets. New permissions reach production through a
 * migration; add them here too so fresh installs match.
 *
 * Only adds (firstOrCreate / givePermissionTo); it never removes anything from
 * an existing database.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // ── PERMISSIONS ──────────────────────────────────────────

        $permissions = [
            // Members
            'view members',
            'create members',
            'edit members',
            'delete members',
            'view families',               // the Families list and household pages (production: migration 2026_12_21_100000)
            'view funeral',                // funeral board records on the profile and the Funeral page (migration 2026_12_22_100000)
            'manage funeral',              // link and unlink funeral memberships (migration 2026_12_22_100000)
            'record funeral payments',     // take funeral dues and levies, print receipts (migration 2026_12_30_100000)

            // Visitors
            'view visitors',
            'create visitors',
            'edit visitors',
            'delete visitors',

            // Attendance
            'view attendance',
            'manage attendance',
            'view attendance follow-up',   // the absentee list, with phone numbers
            'create church services',      // create and edit services (delete stays role-gated)
            'manage biometric devices',    // device pages; the connection key and device delete stay Super Admin

            // Finance history
            'import finance history',      // load the Jan-Jun 2026 workbook figures (Super Admin only)

            // Finance
            'view finance',
            'create finance',
            'edit finance',
            'delete finance',
            'edit vouchers',

            // Pledges
            'view pledges',
            'manage pledges',
            'edit pledges',

            // Cell Groups
            'view cell groups',
            'manage cell groups',

            // Events
            'view events',
            'create events',
            'edit events',
            'delete events',

            // Devotions (production: migration 2026_11_10_100300_add_devotion_permissions)
            'view devotions',
            'manage devotions',
            'approve devotions',
            'review translations',

            // Sermons (production: migration 2026_11_14_100200_add_sermon_permissions; manage includes publishing)
            'view sermons',
            'manage sermons',

            // Community feed (production: migration 2026_11_15_100100_add_community_moderation_permission)
            'moderate community',

            // Announcements (production: migration 2026_11_16_100100_add_announcement_permission)
            'manage announcements',

            // Day-born offering (production: migration 2026_11_17_100100_add_day_born_offering_permissions)
            'record day-born offering',
            'publish day-born offering',
            'view day-born offering',

            // Weekly financial report (production: migration 2026_11_30_100100_add_weekly_report_permission)
            'view weekly report',

            // Payroll (production: migration 2026_12_10_100000_add_payroll_permissions). Super Admin only:
            // anyone else is given them by name with `php artisan payroll:grant {email}`.
            'manage payroll',
            'manage non-staff emoluments',

            // Reports
            'view reports',

            // Users & Roles
            'manage users',
            'manage roles',

            // Settings
            'manage settings',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        // ── ROLES ─────────────────────────────────────────────────

        // Super Admin — has all permissions (granted explicitly: there is no Gate::before bypass)
        $superAdmin = Role::firstOrCreate(['name' => 'Super Admin']);
        $superAdmin->givePermissionTo(Permission::all());

        // Pastor / Overseer — sees everything, manages nothing sensitive
        $pastor = Role::firstOrCreate(['name' => 'Pastor']);
        $pastor->givePermissionTo([
            'view members',
            'view funeral',
            'view families',
            'view visitors',
            'view attendance',
            'view attendance follow-up',
            'create church services',
            'view finance',
            'view cell groups',
            'view events',
            'view reports',
            'create events',
            'edit events',
            'view devotions',
            'manage devotions',
            'approve devotions',
            'review translations',
            'view sermons',
            'manage sermons',
            'moderate community',
            'manage announcements',
            'view day-born offering',
            'view weekly report',
        ]);

        // Head of Department (HOD)
        $hod = Role::firstOrCreate(['name' => 'HOD']);
        $hod->givePermissionTo([
            'view members',
            'view visitors',
            'create visitors',
            'edit visitors',
            'view attendance',
            'view attendance follow-up',
            'manage attendance',
            'create church services',
            'view cell groups',
            'manage cell groups',
            'view events',
            'view reports',
        ]);

        // Cell Leader
        $cellLeader = Role::firstOrCreate(['name' => 'Cell Leader']);
        $cellLeader->givePermissionTo([
            'view members',
            'view visitors',
            'create visitors',
            'edit visitors',
            'view attendance',
            'view attendance follow-up',
            'manage attendance',
            'view cell groups',
            'view events',
        ]);

        // Data Entry
        $dataEntry = Role::firstOrCreate(['name' => 'Data Entry']);
        $dataEntry->givePermissionTo([
            'view members',
            'create members',
            'edit members',
            'view families',
            'view visitors',
            'create visitors',
            'edit visitors',
            'view attendance',
            'manage attendance',
            'view events',
        ]);

        // Usher
        $usher = Role::firstOrCreate(['name' => 'Usher']);
        $usher->givePermissionTo([
            'view members',
            'view visitors',
            'create visitors',
            'edit visitors',
            'view attendance',
            'manage attendance',
            'record day-born offering',
            'view day-born offering',
        ]);

        // Member — logins linked to a member record (portal / mobile app); no staff permissions
        Role::firstOrCreate(['name' => 'Member']);

        // Finance Officer
        $financeOfficer = Role::firstOrCreate(['name' => 'Finance Officer']);
        $financeOfficer->givePermissionTo([
            'view finance',
            'create finance',
            'edit finance',
            'record day-born offering',
            'publish day-born offering',
            'view day-born offering',
            'view weekly report',
            'record funeral payments',
        ]);

        // Office Staff
        $officeStaff = Role::firstOrCreate(['name' => 'Office Staff']);
        $officeStaff->givePermissionTo([
            'view members',
            'create members',
            'edit members',
            'view families',
            'view attendance',
            'view cell groups',
            'view finance',
            'create finance',
            'view devotions',
            'manage devotions',
            'view sermons',
            'manage sermons',
            'manage announcements',
            'record day-born offering',
            'view day-born offering',
            'view weekly report',   // production: migration 2026_12_06_100000_grant_weekly_report_to_office_staff
            'create church services',     // production: migration 2026_12_10_110000_add_device_and_service_permissions_for_office_staff
            'manage biometric devices',
        ]);

        // Pledge Officer
        $pledgeOfficer = Role::firstOrCreate(['name' => 'Pledge Officer']);
        $pledgeOfficer->givePermissionTo([
            'view members',
            'view pledges',
            'manage pledges',
        ]);

        // Devotion Translator — reviews and approves devotion translations
        $translator = Role::firstOrCreate(['name' => 'Devotion Translator']);
        $translator->givePermissionTo([
            'view devotions',
            'review translations',
        ]);

        // Funeral Officer - the funeral board's records (standalone; nothing posts to the ledger)
        $funeralOfficer = Role::firstOrCreate(['name' => 'Funeral Officer']);
        $funeralOfficer->givePermissionTo(['view funeral', 'manage funeral', 'record funeral payments']);
    }
}
