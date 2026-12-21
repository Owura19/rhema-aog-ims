<?php

namespace App\Http\Controllers;

use App\Models\Family;
use App\Models\Member;
use App\Rules\MemberPhoto;
use App\Support\Families\FamilyRoles;
use App\Support\Families\NewFamily;
use App\Support\Members\MemberAudit;
use App\Support\Members\MemberListQuery;
use App\Support\Members\MemberPhotos;
use App\Support\Members\MemberRules;
use App\Support\Members\MissingDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Complete profile": fill in what is missing, one member after another.
 *
 * Only boxes the staff member changed are saved, and a blank box never clears a value.
 * The queue is the member list's "Missing" choice and filters, carried in the query string.
 */
class MemberCompleteController extends Controller
{
    /** The fields on this screen. */
    public const FIELDS = [
        'first_name', 'other_name', 'last_name', 'envelope_number', 'gender', 'date_of_birth', 'marital_status',
        'phone', 'alt_phone', 'email', 'residential_address', 'digital_address', 'occupation', 'employer',
        'emergency_contact_name', 'emergency_contact_phone', 'date_joined', 'date_baptized',
        'family_id', 'family_role', 'sms_opt_out',
    ];

    /** Session key: members already saved on this screen, so "next" doesn't offer them again. */
    public const DONE = 'members.completed';

    public function edit(Request $request, Member $member): View
    {
        $find = trim((string) $request->query('find'));
        $found = null;
        if ($find !== '') {
            $search = Member::query();
            MemberListQuery::search($search, $find);
            $found = $search->orderBy('first_name')->orderBy('last_name')->limit(15)->get();
        }

        return view('members.complete', [
            'member'   => $member,
            'values'   => $this->values($member),
            'version'  => $this->version($member),
            'queue'    => $this->queue($request),
            'families' => Family::orderBy('family_name')->get(),
            'find'     => $find,
            'found'    => $found,
        ]);
    }

    public function save(Request $request, Member $member): RedirectResponse
    {
        $queue = $this->queue($request);
        $here = route('members.complete', ['member' => $member] + $queue);
        $was = (array) $request->input('was', []);
        $text = fn ($value) => is_scalar($value) ? (string) $value : '';

        // What the staff member actually typed or picked: not blank, and not what the page showed.
        $typed = [];
        foreach (self::FIELDS as $field) {
            $value = $request->input($field);
            if (! $request->has($field) || blank($value) || (array_key_exists($field, $was) && $text($was[$field]) === $text($value))) {
                continue;
            }
            $typed[$field] = $value;
        }
        // The "New family" box is not a stored field: it makes a family and puts the member in it.
        if (filled($request->input('new_family_name'))) {
            $typed['new_family_name'] = $request->input('new_family_name');
            unset($typed['family_id']);
        }

        $validator = Validator::make($typed, Arr::only(MemberRules::forUpdate($member), array_keys($typed)));
        if ($validator->fails()) {
            // Only what was typed is kept, so untouched boxes show what is on record now.
            return redirect()->to($here)->withInput($typed)->withErrors($validator);
        }
        $data = $validator->validated();
        $newFamily = NewFamily::name($data['new_family_name'] ?? null);
        unset($data['new_family_name']);

        try {
        [$saved, $theirs] = DB::transaction(function () use ($request, $member, $data, $was, $text, $newFamily) {
            $current = Member::lockForUpdate()->findOrFail($member->id);

            if (! hash_equals($this->version($current), $text($request->input('version')))) {
                $theirs = [];
                foreach ($this->values($current) as $field => $value) {
                    if (array_key_exists($field, $was) && $text($was[$field]) !== $value) {
                        $theirs[] = $field;
                    }
                }

                return [null, $theirs];
            }

            if ($newFamily !== '') {
                $data['family_id'] = NewFamily::create($newFamily)->id;
            }
            FamilyRoles::ensureSingleHead($current, (int) ($data['family_id'] ?? $current->family_id) ?: null, $data['family_role'] ?? $current->family_role);
            $before = MemberAudit::snapshot($current);
            $current->update($data);
            app(MemberAudit::class)->record($current, $before, 'profile');

            return [$current, []];
        });
        } catch (ValidationException $e) {
            // E.g. a second Head: shown on this screen with what was typed still in the boxes.
            return redirect()->to($here)->withInput($typed)->withErrors($e->errors());
        }

        if (! $saved) {
            $names = implode(', ', array_map(fn ($field) => MemberAudit::FIELDS[$field], $theirs));

            return redirect()->to($here)->withInput($typed)->withErrors([
                'conflict' => 'Someone else changed this member while you had the page open'
                    . ($names === '' ? '' : " ({$names})")
                    . '. Nothing was saved. What you typed is still here: check it against the record and press Save again.',
            ]);
        }

        $request->session()->put(self::DONE, array_values(array_unique([...$request->session()->get(self::DONE, []), $saved->id])));
        $message = "{$saved->full_name} saved.";
        $warning = MemberRules::sharedEnvelopeWarning($saved);

        if ($request->input('then') !== 'next') {
            return redirect()->route('members.show', $saved)->with('success', $message)->with('warning', $warning);
        }

        $next = $this->next($request, $queue);
        if (! $next) {
            return redirect()->route('members.index', $queue)
                ->with('success', "{$message} That was the last one: the queue is empty.")
                ->with('warning', $warning);
        }

        return redirect()->route('members.complete', ['member' => $next] + $queue)
            ->with('success', $message)->with('warning', $warning);
    }

    /** Saves a photo at once, apart from the form, so a form error can never lose it. */
    public function storePhoto(Request $request, Member $member, MemberPhotos $photos): JsonResponse
    {
        // The add and edit pages' rules, except that here a file has to be sent.
        $request->validate(['photo' => ['required', ...array_slice(MemberPhoto::rules(), 1)]]);

        $path = $photos->store($request->file('photo')->getRealPath());
        try {
            $member = $this->setPhoto($member, $path, $photos);
        } catch (\Throwable $e) {
            $photos->delete($path);
            throw $e;
        }

        return response()->json(['thumb' => MemberPhotos::url($member, 'thumb'), 'message' => 'Photo saved.']);
    }

    public function removePhoto(Member $member, MemberPhotos $photos): JsonResponse
    {
        $this->setPhoto($member, null, $photos);

        return response()->json(['thumb' => null, 'message' => 'Photo removed.']);
    }

    /** Points the member at a new photo (or none), records it, then deletes the old files. */
    private function setPhoto(Member $member, ?string $path, MemberPhotos $photos): Member
    {
        [$member, $old] = DB::transaction(function () use ($member, $path) {
            $current = Member::lockForUpdate()->findOrFail($member->id);
            $before = MemberAudit::snapshot($current);
            $old = $current->photo;
            $current->update(['photo' => $path]);
            app(MemberAudit::class)->record($current, $before, 'profile');

            return [$current, $old];
        });
        $photos->delete($old);

        return $member;
    }

    /** The list filters carried in the address. Never read from the form, which has a "gender" of its own. */
    private function queue(Request $request): array
    {
        return array_filter(
            Arr::only($request->query(), MemberListQuery::PARAMS),
            fn ($value) => is_string($value) && $value !== '',
        );
    }

    /** The first member in the queue not yet done. Without a choice: Active members missing a photo. */
    private function next(Request $request, array $queue): ?int
    {
        $missing = array_key_exists($queue['missing'] ?? '', MissingDetails::CHECKS) ? $queue['missing'] : 'photo';

        $query = MemberListQuery::withStatus(MemberListQuery::filtered($queue), $queue['status'] ?? 'Active');
        MissingDetails::filter($query, $missing);

        return $query->whereKeyNot($request->session()->get(self::DONE, []))
            ->latest()->orderByDesc('id')->value('id');
    }

    /** @return array<string, string> what the form shows for each field ('' when not on record) */
    private function values(Member $member): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $member->getAttribute($field);
            $values[$field] = match (true) {
                $field === 'sms_opt_out'             => $value ? '1' : '0',
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                default                              => trim((string) $value),
            };
        }

        return $values;
    }

    /** Changes when any field on this screen does (the photo, saved separately, is not one). */
    private function version(Member $member): string
    {
        return hash('sha256', json_encode($this->values($member)));
    }
}
