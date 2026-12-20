<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\MemberChange;
use App\Models\Family;
use App\Rules\MemberPhoto;
use App\Rules\UniqueFingerprintId;
use App\Support\MemberAppAccess;
use App\Support\Members\MemberAudit;
use App\Support\Members\MemberPhotos;
use App\Support\Members\MissingDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberController extends Controller
{
    public function index(Request $request)
    {
        $filtered = Member::query();

        if ($request->filled('search')) {
            $this->search($filtered, (string) $request->search);
        }

        // Filter by gender
        if ($request->filled('gender')) {
            $filtered->where('gender', $request->gender);
        }

        // Filter by member type
        if ($request->filled('member_type')) {
            $filtered->where('member_type', $request->member_type);
        }

        $missing = $request->string('missing')->toString();
        $missing = array_key_exists($missing, MissingDetails::CHECKS) ? $missing : null;

        // Looking for gaps starts with Active members; "all" asks for every status.
        $chosen = $request->string('status')->toString();
        $status = $chosen !== '' ? $chosen : ($missing ? 'Active' : '');
        $withStatus = fn ($query, string $value) => $value === '' || $value === 'all' ? $query : $query->where('membership_status', $value);

        $missingCounts = MissingDetails::counts($withStatus(clone $filtered, $chosen !== '' ? $chosen : 'Active'));

        $query = $withStatus($filtered->with('family')->latest(), $status);
        if ($missing) {
            MissingDetails::filter($query, $missing);
        }

        $members = $query->paginate(20)->withQueryString();

        $stats = [
            'total'    => Member::count(),
            'active'   => Member::where('membership_status', 'Active')->count(),
            'visitors' => Member::where('membership_status', 'Visitor')->count(),
            'inactive' => Member::where('membership_status', 'Inactive')->count(),
        ];

        return view('members.index', compact('members', 'stats', 'status', 'missing', 'missingCounts'));
    }

    /**
     * Name, member ID, envelope number, email or phone. A full name matches when every word
     * is in one of the name fields; a phone matches however it was spaced.
     */
    private function search(Builder $query, string $search): void
    {
        $words = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $digits = preg_match('/^\+?[\d\s\-]+$/', trim($search)) ? preg_replace('/[\s\-]/', '', $search) : '';

        $query->where(function (Builder $q) use ($search, $words, $digits) {
            foreach (['first_name', 'last_name', 'other_name', 'member_id', 'envelope_number', 'email', 'phone'] as $column) {
                $q->orWhere($column, 'like', "%{$search}%");
            }

            if (count($words) > 1) {
                $q->orWhere(function (Builder $name) use ($words) {
                    foreach ($words as $word) {
                        $name->where(function (Builder $any) use ($word) {
                            $any->where('first_name', 'like', "%{$word}%")
                                ->orWhere('last_name', 'like', "%{$word}%")
                                ->orWhere('other_name', 'like', "%{$word}%");
                        });
                    }
                });
            }

            if (strlen($digits) >= 3) {
                foreach (['phone', 'alt_phone'] as $column) {
                    $q->orWhereRaw("REPLACE(REPLACE({$column}, ' ', ''), '-', '') LIKE ?", ["%{$digits}%"]);
                }
            }
        });
    }

    public function create()
    {
        $families = Family::orderBy('family_name')->get();
        return view('members.create', compact('families'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name'              => 'required|string|max:255',
            'last_name'               => 'required|string|max:255',
            'envelope_number'         => 'nullable|string|max:50',
            'other_name'              => 'nullable|string|max:255',
            'email'                   => 'nullable|email|unique:members,email',
            'phone'                   => 'nullable|string|max:20',
            'alt_phone'               => 'nullable|string|max:20',
            'gender'                  => 'required|in:Male,Female',
            'date_of_birth'           => 'nullable|date',
            'occupation'              => 'nullable|string|max:255',
            'employer'                => 'nullable|string|max:255',
            'marital_status'          => 'nullable|in:Single,Married,Divorced,Widowed',
            'residential_address'     => 'nullable|string|max:255',
            'digital_address'         => 'nullable|string|max:255',
            'emergency_contact_name'  => 'nullable|string|max:255',
            'emergency_contact_phone' => 'nullable|string|max:20',
            'date_joined'             => 'nullable|date',
            'date_baptized'           => 'nullable|date',
            'membership_status'       => 'required|in:Active,Inactive,Visitor,Transferred,Deceased',
            'member_type'             => 'required|in:Full Member,Associate,Visitor',
            'family_id'               => 'nullable|exists:families,id',
            'family_role'             => 'nullable|string|max:50',
            'fingerprint_id'          => ['nullable', 'integer', 'min:1', 'max:2147483647', new UniqueFingerprintId()],
            'notes'                   => 'nullable|string',
            'photo'                   => MemberPhoto::rules(),
        ]);

        $validated['created_by'] = auth()->id();

        $member = $this->saveWithPhoto($request, $validated, null, fn (array $data) => DB::transaction(function () use ($data) {
            $member = Member::create($data);
            app(MemberAudit::class)->record($member, null, 'add');

            return $member;
        }));

        return redirect()->route('members.show', $member)
            ->with('success', "Member {$member->full_name} added successfully! ID: {$member->member_id}")
            ->with('warning', $this->sharedEnvelopeWarning($member));
    }

  public function show(Member $member)
    {
        $member->load([
            'family',
            'createdBy',
            'relationships.relatedMember',
        ]);

        // Other members for the "add relationship" dropdown
        $otherMembers = Member::where('id', '!=', $member->id)
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name']);

        // What the "App / Portal Login" card shows
        $appAccess = MemberAppAccess::for($member);

        // The "Attendance" card, for those who may see attendance
        $attendance = auth()->user()?->can('view attendance') ? app(\App\Services\Attendance\AttendanceReports::class)->recordFor($member) : null;

        return view('members.show', compact('member', 'otherMembers', 'appAccess', 'attendance'));
    }

    // ── CHANGE HISTORY (Super Admin) ─────────────────────────────
    public function changes(Member $member)
    {
        $changes = MemberChange::where('member_id', $member->id)->orderByDesc('id')->paginate(50);

        return view('members.changes', compact('member', 'changes'));
    }

    // ── EDIT FORM ────────────────────────────────────────────────
    public function edit(Member $member)
    {
        $families = \App\Models\Family::orderBy('family_name')->get();
        return view('members.edit', compact('member', 'families'));
    }

    // ── UPDATE ───────────────────────────────────────────────────
    public function update(Request $request, Member $member)
    {
        // Only validated fields are saved: every field on the edit form needs a rule here.
        // Length limits are deliberately loose, so older records can still be saved.
        $validated = $request->validate([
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
            'email'           => ['nullable', 'email', 'max:255', \Illuminate\Validation\Rule::unique('members', 'email')->ignore($member->id)],
            'residential_address' => 'nullable|string',
            'digital_address' => 'nullable|string|max:100',
            'occupation'      => 'nullable|string|max:255',
            'employer'        => 'nullable|string|max:255',
            'member_type'     => 'nullable|string',
            'family_id'       => 'nullable|exists:families,id',
            'family_role'     => 'nullable|string|max:50',
            // The edit form has always had this field, but it was never validated or saved.
            'fingerprint_id'  => ['nullable', 'integer', 'min:1', 'max:2147483647', new UniqueFingerprintId($member->id)],
            'photo'           => MemberPhoto::rules(),
            'sms_opt_out'     => 'sometimes|boolean',   // "Do not send SMS"
        ]);

        $before = MemberAudit::snapshot($member);

        $this->saveWithPhoto($request, $validated, $member->photo, fn (array $data) => DB::transaction(function () use ($member, $data, $before) {
            $member->update($data);
            app(MemberAudit::class)->record($member, $before, 'edit');

            return $member;
        }));

        return redirect()
            ->route('members.show', $member)
            ->with('success', "Member {$member->full_name} updated successfully.")
            ->with('warning', $this->sharedEnvelopeWarning($member));
    }

    // ── DELETE ───────────────────────────────────────────────────
    public function destroy(Member $member)
    {
        // Remove this member's family relationship links first
        \App\Models\MemberRelationship::where('member_id', $member->id)
            ->orWhere('related_member_id', $member->id)
            ->delete();

        $name = $member->full_name;
        $member->delete();

        return redirect()
            ->route('members.index')
            ->with('success', "Member {$name} deleted.");
    }

    /** Envelope numbers may be shared, but staff are told when one is. */
    private function sharedEnvelopeWarning(Member $member): ?string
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

    /**
     * Saves the member with any uploaded photo. The new files are written first and the old
     * ones removed only after the record points at the new ones; if saving fails, the new
     * files are removed again.
     */
    private function saveWithPhoto(Request $request, array $data, ?string $oldPhoto, \Closure $save): Member
    {
        unset($data['photo']);
        if (! $request->hasFile('photo')) {
            return $save($data);
        }

        $photos = app(MemberPhotos::class);
        $data['photo'] = $photos->store($request->file('photo')->getRealPath());

        try {
            $member = $save($data);
        } catch (\Throwable $e) {
            $photos->delete($data['photo']);
            throw $e;
        }
        $photos->delete($oldPhoto);

        return $member;
    }
}
