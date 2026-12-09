<?php

namespace Tests\Feature\Payroll;

use App\Models\PayrollStaff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The payroll staff list: add, edit, inactive, end date; the confidential numbers are stored encrypted. */
class PayrollStaffPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->givePermissionTo('manage payroll');
    }

    private function payload(array $o = []): array
    {
        return $o + [
            'full_name' => 'Ama Mensah', 'job_title' => 'Secretary', 'category' => 'Office and admin staff', 'basic_salary' => '3000.00',
            'bank_name' => 'GCB Bank', 'bank_account_no' => '0012345678901', 'ssnit_no' => 'C123456789012', 'tin' => 'P0012345678',
            'start_date' => '2027-01-01', 'is_active' => '1',
        ];
    }

    private function person(array $o = []): PayrollStaff
    {
        return PayrollStaff::create($o + [
            'full_name' => 'Kofi Boateng', 'job_title' => 'Pastor', 'category' => 'Pastors', 'basic_salary' => 4500,
            'bank_name' => 'Fidelity', 'bank_account_no' => '5551112222', 'start_date' => '2026-01-01',
        ]);
    }

    public function test_adding_a_person_stores_the_numbers_encrypted(): void
    {
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload())->assertRedirect(route('payroll.staff.index'));

        $person = PayrollStaff::first();
        $this->assertSame('3000.00', $person->basic_salary);
        $this->assertSame('0012345678901', $person->bank_account_no);
        $this->assertStringNotContainsString('0012345678901', DB::table('payroll_staff')->value('bank_account_no'));
        $this->assertStringNotContainsString('P0012345678', DB::table('payroll_staff')->value('tin'));
    }

    public function test_the_list_masks_account_numbers_but_the_edit_form_shows_them(): void
    {
        $person = $this->person();

        $this->actingAs($this->user)->get(route('payroll.staff.index'))
            ->assertOk()->assertSee('Kofi Boateng')->assertSee('2222')->assertDontSee('5551112222')->assertSee('SSNIT no.');

        $this->actingAs($this->user)->get(route('payroll.staff.edit', $person))->assertOk()->assertSee('5551112222');
    }

    public function test_validation(): void
    {
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload(['category' => 'Janitor']))->assertSessionHasErrors('category');
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload(['basic_salary' => '10.005']))->assertSessionHasErrors('basic_salary');
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload(['basic_salary' => '-5']))->assertSessionHasErrors('basic_salary');
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload(['end_date' => '2026-12-01']))->assertSessionHasErrors('end_date');
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload(['bank_account_no' => '']))->assertSessionHasErrors('bank_account_no');
        $this->assertSame(0, PayrollStaff::count());
    }

    public function test_ssnit_and_tin_are_optional_and_stored_as_null_when_empty(): void
    {
        $this->actingAs($this->user)->post(route('payroll.staff.store'), $this->payload(['ssnit_no' => '', 'tin' => '', 'end_date' => '']))->assertSessionHasNoErrors();

        $person = PayrollStaff::first();
        $this->assertNull($person->ssnit_no);
        $this->assertNull($person->tin);
        $this->assertNull($person->end_date);
    }

    public function test_editing_updates_the_person_and_keeps_encryption(): void
    {
        $person = $this->person();

        $this->actingAs($this->user)->put(route('payroll.staff.update', $person), $this->payload(['full_name' => 'Kofi B.', 'bank_account_no' => '7776665555']))->assertRedirect();

        $this->assertSame('Kofi B.', $person->fresh()->full_name);
        $this->assertSame('7776665555', $person->fresh()->bank_account_no);
        $this->assertStringNotContainsString('7776665555', DB::table('payroll_staff')->where('id', $person->id)->value('bank_account_no'));
    }

    public function test_toggle_active_moves_a_person_between_the_lists(): void
    {
        $person = $this->person();

        $this->actingAs($this->user)->patch(route('payroll.staff.toggle-active', $person))->assertSessionHas('success');
        $this->assertFalse($person->fresh()->is_active);

        $this->actingAs($this->user)->get(route('payroll.staff.index'));   // shows (and so clears) the "is now inactive" message
        $this->actingAs($this->user)->get(route('payroll.staff.index'))->assertDontSee('Kofi Boateng');
        $this->actingAs($this->user)->get(route('payroll.staff.index', ['show' => 'inactive']))->assertSee('Kofi Boateng');
    }

    public function test_payable_in_a_month_follows_active_start_and_end_dates(): void
    {
        $this->person(['full_name' => 'Active']);
        $this->person(['full_name' => 'Inactive', 'is_active' => false]);
        $this->person(['full_name' => 'Starts later', 'start_date' => '2027-03-15']);
        $this->person(['full_name' => 'Leaves in Feb', 'end_date' => '2027-02-10']);
        $this->person(['full_name' => 'Left in Jan', 'end_date' => '2027-01-31']);

        $names = fn (string $period) => PayrollStaff::payableIn($period)->orderBy('full_name')->pluck('full_name')->all();

        $this->assertSame(['Active', 'Leaves in Feb', 'Left in Jan'], $names('2027-01'));
        $this->assertSame(['Active', 'Leaves in Feb'], $names('2027-02'));          // Left in Jan is out; Feb 10 end: paid in full in Feb
        $this->assertSame(['Active', 'Starts later'], $names('2027-03'));           // starts 15 March: a full month, no proration
    }
}
