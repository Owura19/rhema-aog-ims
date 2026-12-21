<?php

namespace App\Support\Members;

use App\Models\Member;
use App\Rules\FamilyRole;
use App\Rules\MemberPhoto;
use App\Rules\NewFamilyName;
use App\Rules\UniqueFingerprintId;
use Illuminate\Validation\Rule;

/** The rules for changing an existing member, shared by the edit page and "Complete profile". */
final class MemberRules
{
    public static function forUpdate(Member $member): array
    {
        // Only validated fields are saved: every field on the edit form needs a rule here.
        // Length limits are deliberately loose, so older records can still be saved.
        return [
            'first_name'      => 'required|string|max:255',
            'last_name'       => 'required|string|max:255',
            'envelope_number' => 'nullable|string|max:50',
            'other_name'      => 'nullable|string|max:255',
            'emergency_contact_name'  => 'nullable|string|max:255',
            'emergency_contact_phone' => 'nullable|string|max:255',
            // Not nullable: the database requires a status.
            'membership_status'       => 'sometimes|required|string|max:255|in:Active,Inactive,Visitor,Transferred,Deceased',
            'date_joined'     => 'nullable|date',
            'date_baptized'   => 'nullable|date',
            'notes'           => 'nullable|string|max:16000',
            'gender'          => 'nullable|in:Male,Female',
            'date_of_birth'   => 'nullable|date',
            'marital_status'  => 'nullable|in:Single,Married,Divorced,Widowed',
            'phone'           => 'nullable|string|max:30',
            'alt_phone'       => 'nullable|string|max:30',
            // Unique in the database (deleted members included), apart from this member's own.
            'email'           => ['nullable', 'email', 'max:255', Rule::unique('members', 'email')->ignore($member->id)],
            'residential_address' => 'nullable|string',
            'digital_address' => 'nullable|string|max:100',
            'occupation'      => 'nullable|string|max:255',
            'employer'        => 'nullable|string|max:255',
            'member_type'     => 'nullable|string',
            'family_id'       => 'nullable|exists:families,id',
            'family_role'     => ['nullable', 'string', 'max:50', new FamilyRole($member->family_role)],
            'new_family_name' => ['nullable', 'string', new NewFamilyName()],   // creates a family and puts the member in it
            // The edit form has always had this field, but it was never validated or saved.
            'fingerprint_id'  => ['nullable', 'integer', 'min:1', 'max:2147483647', new UniqueFingerprintId($member->id)],
            'photo'           => MemberPhoto::rules(),
            'sms_opt_out'     => 'sometimes|boolean',   // "Do not send SMS"
        ];
    }

    /** Envelope numbers may be shared, but staff are told when one is. */
    public static function sharedEnvelopeWarning(Member $member): ?string
    {
        if ((string) $member->envelope_number === '') {
            return null;
        }

        $others = Member::where('envelope_number', $member->envelope_number)->whereKeyNot($member->id)->orderBy('id')->get();
        if ($others->isEmpty()) {
            return null;
        }

        return "Envelope number {$member->envelope_number} is also held by "
            . $others->map(fn (Member $other) => "{$other->full_name} ({$other->member_id})")->implode(', ') . '.';
    }
}
