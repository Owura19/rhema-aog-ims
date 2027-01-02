<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Models\FuneralReceipt;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** Drives the record screen the way a clerk does: preview first, then save what was previewed. Needs FuneralFixtures. */
trait RecordsReceipts
{
    private function clerk(string $role = 'Finance Officer'): User
    {
        return User::factory()->create(['name' => 'Zz Clerk '.$role])->assignRole($role);
    }

    private function previewPage(FuneralMembership $m, string $amount, User $user, array $o = []): TestResponse
    {
        return $this->actingAs($user)->get(route('funeral.record', ['m' => $m->id, 'amount' => $amount, 'date' => $o['date'] ?? '2027-01-15',
            'method' => $o['method'] ?? 'CASH', 'notes' => $o['notes'] ?? '', 'preview' => 1]));
    }

    /** The fields the Save form would post, taken from the preview, with any overrides applied. */
    private function formFor(FuneralMembership $m, string $amount, User $user, array $o = []): array
    {
        $p = $this->previewPage($m, $amount, $user, $o)->viewData('preview');

        return array_replace([
            'm' => $m->id, 'amount' => $amount, 'date' => '2027-01-15', 'method' => 'CASH', 'notes' => '',
            'form_token' => $p['token'] ?? null, 'expected' => $p['fingerprint'] ?? null,
        ], $o);
    }

    private function submit(array $form, User $user): TestResponse
    {
        return $this->actingAs($user)->post(route('funeral.record.store'), $form);
    }

    /** Preview then save, as one clerk. */
    private function saveReceipt(FuneralMembership $m, string $amount, ?User $user = null, array $o = []): TestResponse
    {
        $user ??= $this->clerk();

        return $this->submit($this->formFor($m, $amount, $user, $o), $user);
    }

    private function lastReceipt(): FuneralReceipt
    {
        return FuneralReceipt::orderByDesc('id')->firstOrFail();
    }
}
