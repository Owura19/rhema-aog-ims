<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Services\Funeral\FuneralEnrolment;
use App\Services\Funeral\FuneralLiabilityBackfill;
use App\Services\Funeral\FuneralMembershipActions;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Enrol a church member who has no funeral record (Stage 3b). manage funeral only. A confirm screen (GET, writes nothing),
 * then the save (POST). After a save the enroller goes straight to the record screen for the new membership, unless an
 * earlier start month would add levies: then to the levy preview, which never adds anything until it is confirmed.
 * Works whether or not recording is switched on.
 */
class FuneralEnrolController extends Controller
{
    public function preview(Request $request, FuneralEnrolment $enrolment): View|RedirectResponse
    {
        $member = $this->member($this->text($request, 'person'));
        if ($member === null) {
            return redirect()->route('funeral.record')->with('error', 'That church member was not found.');
        }
        if (($existing = DB::table('funeral_memberships')->where('member_id', $member->id)->orderBy('funeral_member_no')->value('id')) !== null) {
            return redirect()->route('funeral.record', ['m' => $existing]);
        }
        if ($member->membership_status === 'Deceased') {
            return redirect()->route('funeral.record', ['person' => $member->id])->with('error', 'This member is marked Deceased and cannot be enrolled.');
        }

        $start = $this->text($request, 'start');

        return view('funeral.enrol', [
            'member' => ['id' => $member->id, 'name' => trim($member->first_name.' '.$member->last_name), 'status' => (string) $member->membership_status],
            'start' => $start !== '' ? $start : Carbon::today()->format('Y-m'),
            'min' => FuneralMembershipActions::EARLIEST_START, 'max' => FuneralMembershipActions::latestStart(),
            'nextNumber' => $enrolment->nextNumber(),
            'duplicates' => $enrolment->possibleDuplicates($member),
            'canOpenFuneralPage' => $request->user()->can('view funeral'),
        ]);
    }

    public function store(Request $request, FuneralEnrolment $enrolment, FuneralLiabilityBackfill $backfill): RedirectResponse
    {
        $person = $this->text($request, 'person');
        $start = $this->text($request, 'start');
        $back = fn (string $message) => redirect()->route('funeral.enrol.preview', ['person' => $person, 'start' => $start])->with('error', $message);

        $member = $this->member($person);
        if ($member === null) {
            return $back('That church member was not found.');
        }

        try {
            $membership = $enrolment->enrol($member->id, $start, $this->text($request, 'different') === '1', $request->user());
        } catch (InvalidArgumentException $e) {
            return $back($e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $back('Something went wrong. Nothing was saved. Try again.');
        }

        $message = 'Enrolled as funeral member no. '.$membership->funeral_member_no.'.';
        if ($start < Carbon::today()->format('Y-m') && $backfill->previewFor($membership->id)['to_add'] > 0) {
            return redirect()->route('funeral.levies.preview', $membership->id)->with('success', $message.' Some levies from earlier funerals need adding: check them below.');
        }

        return redirect()->route('funeral.record', ['m' => $membership->id])->with('success', $message);
    }

    /** A church member by id; deleted members are not found. */
    private function member(string $id): ?Member
    {
        return ctype_digit($id) && strlen($id) <= 10 ? Member::find((int) $id) : null;
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
