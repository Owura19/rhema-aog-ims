<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\MemberChange;
use App\Models\Family;
use App\Rules\FamilyRole;
use App\Rules\MemberPhoto;
use App\Rules\NewFamilyName;
use App\Rules\UniqueFingerprintId;
use App\Support\MemberAppAccess;
use App\Support\Families\FamilyRoles;
use App\Support\Families\NewFamily;
use App\Support\Members\MemberAudit;
use App\Support\Members\MemberListQuery;
use App\Support\Members\MemberRules;
use App\Support\Members\MemberPhotos;
use App\Support\Members\MissingDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberController extends Controller
{
    public function index(Request $request)
    {
        $filtered = MemberListQuery::filtered(array_map(fn ($value) => (string) $value, $request->only(['search', 'gender', 'member_type'])));

        $missing = $request->string('missing')->toString();
        $missing = array_key_exists($missing, MissingDetails::CHECKS) ? $missing : null;

        // Looking for gaps starts with Active members; "all" asks for every status.
        $chosen = $request->string('status')->toString();
        $status = $chosen !== '' ? $chosen : ($missing ? 'Active' : '');

        $missingCounts = MissingDetails::counts(MemberListQuery::withStatus(clone $filtered, $chosen !== '' ? $chosen : 'Active'));

        $query = MemberListQuery::withStatus($filtered->with('family')->latest(), $status);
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
            'family_role'             => ['nullable', 'string', 'max:50', new FamilyRole()],
            'fingerprint_id'          => ['nullable', 'integer', 'min:1', 'max:2147483647', new UniqueFingerprintId()],
            'notes'                   => 'nullable|string',
            'photo'                   => MemberPhoto::rules(),
            'new_family_name'         => ['nullable', 'string', new NewFamilyName()],
        ]);

        $validated['created_by'] = auth()->id();
        $newFamily = NewFamily::name($validated['new_family_name'] ?? null);
        unset($validated['new_family_name']);

        $member = $this->saveWithPhoto($request, $validated, null, fn (array $data) => DB::transaction(function () use ($data, $newFamily) {
            if ($newFamily !== '') {
                $data['family_id'] = NewFamily::create($newFamily)->id;
            }
            FamilyRoles::ensureSingleHead(null, $data['family_id'] ?? null, $data['family_role'] ?? null);
            $member = Member::create($data);
            app(MemberAudit::class)->record($member, null, 'add');

            return $member;
        }));

        return redirect()->route('members.show', $member)
            ->with('success', "Member {$member->full_name} added successfully! ID: {$member->member_id}")
            ->with('warning', MemberRules::sharedEnvelopeWarning($member));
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

        // The "Funeral Board" card (standalone funeral records linked to this member), for 'view funeral' holders
        $funeral = null;
        if (auth()->user()?->can('view funeral')) {
            $facts = app(\App\Services\Funeral\FuneralFacts::class);
            $funeral = [
                'records_to' => $facts->recordsTo(),
                'memberships' => \App\Models\FuneralMembership::where('member_id', $member->id)->orderBy('funeral_member_no')->get()
                    ->map(fn ($m) => ['membership' => $m, 'facts' => $facts->for($m)]),
            ];
        }

        return view('members.show', compact('member', 'otherMembers', 'appAccess', 'attendance', 'funeral'));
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
        $validated = $request->validate(MemberRules::forUpdate($member));

        $before = MemberAudit::snapshot($member);
        $newFamily = NewFamily::name($validated['new_family_name'] ?? null);
        unset($validated['new_family_name']);

        $this->saveWithPhoto($request, $validated, $member->photo, fn (array $data) => DB::transaction(function () use ($member, $data, $before, $newFamily) {
            if ($newFamily !== '') {
                $data['family_id'] = NewFamily::create($newFamily)->id;
            }
            FamilyRoles::ensureSingleHead($member, array_key_exists('family_id', $data) ? ($data['family_id'] ? (int) $data['family_id'] : null) : $member->family_id, array_key_exists('family_role', $data) ? $data['family_role'] : $member->family_role);
            $member->update($data);
            app(MemberAudit::class)->record($member, $before, 'edit');

            return $member;
        }));

        return redirect()
            ->route('members.show', $member)
            ->with('success', "Member {$member->full_name} updated successfully.")
            ->with('warning', MemberRules::sharedEnvelopeWarning($member));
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
