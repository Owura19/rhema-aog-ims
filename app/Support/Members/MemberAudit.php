<?php

namespace App\Support\Members;

use App\Models\Family;
use App\Models\Member;
use App\Models\MemberChange;

/**
 * The record of who changed which member field. Screens that save a member take a snapshot()
 * first and call record() afterwards. A photo is noted as changed, with no file data.
 */
final class MemberAudit
{
    public const PHOTO_CHANGED = 'photo changed';

    public const PHOTO_REMOVED = 'photo removed';

    /** Field => label. Anything not listed here is not recorded. */
    public const FIELDS = [
        'first_name'              => 'First name',
        'last_name'               => 'Last name',
        'other_name'              => 'Other names',
        'gender'                  => 'Gender',
        'date_of_birth'           => 'Date of birth',
        'marital_status'          => 'Marital status',
        'occupation'              => 'Occupation',
        'employer'                => 'Employer',
        'photo'                   => 'Photo',
        'phone'                   => 'Phone',
        'alt_phone'               => 'Alt. phone',
        'email'                   => 'Email',
        'residential_address'     => 'Residential address',
        'digital_address'         => 'Digital address',
        'emergency_contact_name'  => 'Emergency contact name',
        'emergency_contact_phone' => 'Emergency contact phone',
        'membership_status'       => 'Membership status',
        'member_type'             => 'Member type',
        'date_joined'             => 'Date joined',
        'date_baptized'           => 'Date baptised',
        'family_id'               => 'Family',
        'family_role'             => 'Role in family',
        'fingerprint_id'          => 'Fingerprint ID',
        'envelope_number'         => 'Envelope number',
        'sms_opt_out'             => 'Do not send SMS',
        'notes'                   => 'Notes',
    ];

    /** Fields recorded by other screens (not part of snapshot()), with their labels. */
    public const EXTRA = ['relationship' => 'Family relationship', 'funeral_membership' => 'Funeral membership'];

    public static function label(string $field): string
    {
        return self::FIELDS[$field] ?? self::EXTRA[$field] ?? $field;
    }

    /** @return array<string, ?string> the audited fields as they are now; blank and "not set" are both null */
    public static function snapshot(Member $member): array
    {
        $values = [];

        foreach (array_keys(self::FIELDS) as $field) {
            $value = $member->getAttribute($field);
            $value = match (true) {
                $field === 'sms_opt_out'              => $value ? 'Yes' : null,
                $value instanceof \DateTimeInterface  => $value->format('Y-m-d'),
                $value === null || $value === ''      => null,
                default                               => (string) $value,
            };
            $values[$field] = $value;
        }

        return $values;
    }

    /**
     * @param  array<string, ?string>|null  $before  snapshot() from before the save; null for a new member
     * @param  string  $source  add | edit | profile
     */
    public function record(Member $member, ?array $before, string $source): void
    {
        $user = auth()->user();

        foreach (self::snapshot($member) as $field => $new) {
            $old = $before[$field] ?? null;
            if ($old === $new) {
                continue;
            }

            if ($field === 'photo') {
                [$old, $new] = [null, $new === null ? self::PHOTO_REMOVED : self::PHOTO_CHANGED];
            } elseif ($field === 'sms_opt_out') {
                [$old, $new] = [$old ?? 'No', $new ?? 'No'];
            } elseif ($field === 'family_id') {
                [$old, $new] = [$this->family($old), $this->family($new)];
            }

            MemberChange::create([
                'member_id' => $member->id,
                'user_id'   => $user?->id,
                'user_name' => $user?->name,
                'source'    => $source,
                'field'     => $field,
                'old_value' => $old,
                'new_value' => $new,
            ]);
        }
    }

    private function family(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return Family::whereKey($id)->value('family_name') ?? "Family #{$id}";
    }
}
