<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\MemberRelationship;
use App\Support\Families\FamilyAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

class MemberRelationshipController extends Controller
{
    /**
     * Add a relationship (and its reverse) for a member.
     */
    public function store(Request $request, Member $member)
    {
        $validated = $request->validate([
            'related_member_id' => 'required|exists:members,id|different:member_id',
            'type'              => 'required|in:spouse,parent,child,sibling,guardian,other',
            'label'             => 'nullable|string|max:100',
        ]);

        if ((int) $validated['related_member_id'] === $member->id) {
            return back()->with('error', 'A member cannot be related to themselves.');
        }

        $related = Member::withTrashed()->findOrFail((int) $validated['related_member_id']);
        $isNew = ! MemberRelationship::where(['member_id' => $member->id, 'related_member_id' => $related->id, 'type' => $validated['type']])->exists();

        DB::transaction(function () use ($member, $related, $validated, $isNew) {
            MemberRelationship::link(
                $member->id,
                $related->id,
                $validated['type'],
                $validated['label'] ?? null
            );
            if ($isNew) {
                FamilyAudit::relationshipAdded($member, $related, $validated['type']);
            }
        });

        return back()->with('success', 'Relationship added.');
    }

    /**
     * Remove a relationship (and its reverse).
     */
    public function destroy(Member $member, Member $related)
    {
        DB::transaction(function () use ($member, $related) {
            $existing = MemberRelationship::where('member_id', $member->id)->where('related_member_id', $related->id)->get();
            MemberRelationship::unlink($member->id, $related->id);
            foreach ($existing as $link) {
                FamilyAudit::relationshipRemoved($member, $related, $link->type);
            }
        });

        return back()->with('success', 'Relationship removed.');
    }
}