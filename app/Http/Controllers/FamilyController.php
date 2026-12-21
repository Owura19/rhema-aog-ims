<?php

namespace App\Http\Controllers;

use App\Models\Family;
use App\Models\FamilyChange;
use App\Support\Families\FamilyAudit;
use App\Support\Families\FamilyNames;
use App\Support\Families\Household;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Families (households). View: 'view families' | create and rename: 'edit members' | delete: 'delete members'.
 * A family can only be deleted when no member is in it.
 */
class FamilyController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $families = Family::query()
            ->withCount('members')
            ->with('head')
            ->when($search !== '', fn ($query) => $query->where('family_name', 'like', "%{$search}%"))
            ->orderBy('family_name')
            ->paginate(50)
            ->withQueryString();

        return view('families.index', compact('families', 'search'));
    }

    public function store(Request $request): RedirectResponse
    {
        $name = $this->validName($request);

        if (($other = FamilyNames::lookAlike($name)) && ! $request->boolean('confirm_duplicate')) {
            return back()->withInput()->withErrors(['family_name' => FamilyNames::warning($name, $other)])->with('duplicate', true);
        }

        $family = DB::transaction(function () use ($name) {
            $family = Family::create(['family_name' => $name, 'created_by' => auth()->id()]);
            FamilyAudit::created($family);

            return $family;
        });

        return redirect()->route('families.show', $family)->with('success', "Family “{$family->family_name}” created.");
    }

    public function show(Family $family): View
    {
        $members = $family->members()->orderBy('first_name')->orderBy('last_name')->get();

        return view('families.show', compact('family', 'members'));
    }

    /** Who created, renamed or deleted which family (Super Admin only). */
    public function changes(): View
    {
        $changes = FamilyChange::orderByDesc('id')->paginate(50);

        return view('families.changes', compact('changes'));
    }

    /** Head, spouse, children and others. Adults show a photo (for those who may view members); under-18s are names only. */
    public function household(Family $family): View
    {
        $groups = Household::groups($family);

        return view('families.household', compact('family', 'groups'));
    }

    public function update(Request $request, Family $family): RedirectResponse
    {
        $name = $this->validName($request);

        if ($name === $family->family_name) {
            return redirect()->route('families.show', $family);
        }

        if (($other = FamilyNames::lookAlike($name, $family->id)) && ! $request->boolean('confirm_duplicate')) {
            return back()->withInput()->withErrors(['family_name' => FamilyNames::warning($name, $other)])->with('duplicate', true);
        }

        DB::transaction(function () use ($family, $name) {
            $old = $family->family_name;
            $family->update(['family_name' => $name]);
            FamilyAudit::renamed($family, $old);
        });

        return redirect()->route('families.show', $family)->with('success', 'Family renamed.');
    }

    public function destroy(Family $family): RedirectResponse
    {
        $count = $family->members()->count();
        if ($count > 0) {
            return back()->with('error', "“{$family->family_name}” still has {$count} " . ($count === 1 ? 'member' : 'members')
                . '. Move them to another family (or take them out of this one) first.');
        }

        DB::transaction(function () use ($family) {
            $family->delete();
            FamilyAudit::deleted($family);
        });

        return redirect()->route('families.index')->with('success', "Family “{$family->family_name}” deleted.");
    }

    private function validName(Request $request): string
    {
        $request->merge(['family_name' => FamilyNames::clean((string) $request->input('family_name'))]);

        return $request->validate(['family_name' => 'required|string|max:255'])['family_name'];
    }
}
