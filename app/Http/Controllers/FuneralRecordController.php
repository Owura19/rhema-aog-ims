<?php

namespace App\Http\Controllers;

use App\Models\FuneralMembership;
use App\Services\Funeral\FuneralDuesAllocator;
use App\Services\Funeral\FuneralDuesRates;
use App\Services\Funeral\FuneralReceiptRecorder;
use App\Services\Funeral\FuneralRecordRefused;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The record screen: find a funeral member, see what they owe by month, and PREVIEW how a typed amount would be split
 * across months. With funeral.recording_enabled ON the preview carries a Save button (store()); OFF it saves nothing
 * and the POST refuses too. Gated on "record funeral payments" alone,
 * so it shows only what is needed to take a payment: funeral no., name (as the Funeral pages show it), standing, the
 * unpaid months and the form. No phone, no history, and no link to a Funeral page unless the user may open it.
 */
class FuneralRecordController extends Controller
{
    public function show(Request $request, FuneralStanding $standing, FuneralDuesRates $rates, FuneralDuesAllocator $allocator): View|RedirectResponse
    {
        $today = Carbon::today()->toDateString();
        $canManage = $request->user()->can('manage funeral');
        $cutover = $this->cutover();

        $q = mb_substr(trim($this->text($request, 'q')), 0, 100);
        $results = $q === '' ? [] : $this->search($q);

        $member = null;
        $notFound = false;
        $preview = null;
        $form = [
            'amount' => $this->text($request, 'amount'),
            'date' => $this->text($request, 'date') ?: $today,
            'method' => $this->text($request, 'method') ?: 'CASH',
            'notes' => mb_substr($this->text($request, 'notes'), 0, 500),
        ];

        $person = null;
        $personId = $this->text($request, 'person');
        $id = $this->text($request, 'm');
        if ($id === '' && $personId !== '') {
            // A church member picked from the search who has no funeral record (or one who does: go to that record).
            $church = ctype_digit($personId) && strlen($personId) <= 10
                ? DB::table('members')->whereNull('deleted_at')->where('id', (int) $personId)->first(['id', 'first_name', 'last_name', 'membership_status']) : null;
            if ($church === null) {
                $notFound = true;
            } elseif (($existing = DB::table('funeral_memberships')->where('member_id', $church->id)->orderBy('funeral_member_no')->value('id')) !== null) {
                return redirect()->route('funeral.record', ['m' => $existing]);
            } else {
                $person = ['id' => (int) $church->id, 'name' => trim($church->first_name.' '.$church->last_name), 'status' => (string) $church->membership_status,
                    'deceased' => $church->membership_status === 'Deceased', 'canEnrol' => $canManage];
            }
        }
        if ($id !== '') {
            $row = ctype_digit($id) && strlen($id) <= 10 ? $this->find((int) $id) : null;
            if ($row === null) {
                $notFound = true;
            } else {
                [$member, $preview] = $this->memberAndPreview($request, $row, $standing, $rates, $allocator, $form, $today, $cutover, $canManage);
            }
        }

        $earliest = $canManage ? $cutover : max($cutover, Carbon::today()->subDays(FuneralDuesAllocator::BACKDATE_DAYS)->toDateString());

        return view('funeral.record', [
            'q' => $q, 'results' => $results, 'member' => $member, 'person' => $person, 'notFound' => $notFound, 'preview' => $preview, 'form' => $form,
            'recordingEnabled' => (bool) config('funeral.recording_enabled'),
            'dateMin' => $earliest, 'dateMax' => $today, 'methods' => FuneralDuesAllocator::METHODS,
            // A link to the membership page only for someone who can open it AND use the fix forms there.
            'canFix' => $canManage && $request->user()->can('view funeral'),
        ]);
    }

    private function memberAndPreview(Request $request, object $row, FuneralStanding $standing, FuneralDuesRates $rates, FuneralDuesAllocator $allocator, array $form, string $today, string $cutover, bool $canManage): array
    {
        $model = (new FuneralMembership)->newFromBuilder((array) $row);
        $s = $standing->for($model);
        $withdrawn = $row->withdrawal_date !== null;

        $member = [
            'id' => (int) $row->id, 'no' => (int) $row->funeral_member_no, 'name' => $this->nameOf($row),
            'status' => $this->statusOf($row), 'verdict' => $s['verdict'],
            'blocked' => match ($s['verdict']) {'needs_review' => 'needs_review', 'start_needed' => 'start_needed', default => null},
            'withdrawal_month' => $withdrawn ? substr((string) $row->withdrawal_date, 0, 7) : null,
            'dues_start' => $s['dues_start'],
            'unpaid' => $s['dues']['unpaid'], 'arrears_amount' => $s['dues']['arrears_total']['amount'], 'arrears_months' => $s['dues']['months_unpaid'],
            'paid_through' => $s['dues']['paid_through'], 'levies_unpaid' => $s['levies']['unpaid_count'], 'levies_unpaid_amount' => $s['levies']['unpaid_amount'],
            'records_to' => $s['records_to'],
        ];
        if ($member['blocked'] !== null || $this->text($request, 'preview') === '') {
            return [$member, null];
        }

        $errors = [];
        if (($e = FuneralDuesAllocator::checkDate($form['date'], $today, $cutover, $canManage)) !== null) {
            $errors['date'] = $e;
        }
        if (($e = FuneralDuesAllocator::checkMethod($form['method'])) !== null) {
            $errors['method'] = $e;
        }
        if (mb_strlen($this->text($request, 'notes')) > 500) {
            $errors['notes'] = 'The notes are too long (500 characters at most).';
        }

        $split = $allocator->allocate([
            'start' => $s['dues_start'], 'withdrawal_month' => $member['withdrawal_month'],
            'paid' => $this->paidByPeriod((int) $row->id), 'rate' => fn (string $p) => $rates->centsFor($p),
        ], $form['amount'], $today);
        if ($split['error'] !== null) {
            $errors['amount'] = $split['error'];
        }

        $valid = $errors === [];
        // A one-use token (a double click makes one receipt) and a fingerprint of the split shown (a changed split is refused).
        $stamp = $valid ? ['token' => Str::random(40), 'fingerprint' => FuneralReceiptRecorder::fingerprint((int) $row->id, $split['lines'])] : [];

        return [$member, $split + ['errors' => $errors, 'valid' => $valid] + $stamp];
    }

    /** Save what was previewed. Every refusal goes back to the preview with what was typed and saves nothing. */
    public function store(Request $request, FuneralReceiptRecorder $recorder): RedirectResponse
    {
        $typed = fn (string $key): string => is_scalar($request->input($key)) ? (string) $request->input($key) : '';
        $back = ['m' => $typed('m'), 'amount' => $typed('amount'), 'date' => $typed('date'), 'method' => $typed('method'), 'notes' => mb_substr($typed('notes'), 0, 500), 'preview' => 1];
        $refuse = fn (string $message) => redirect()->route('funeral.record', $back)->with('error', $message);

        if (! config('funeral.recording_enabled')) {
            return $refuse('Recording is not switched on yet.');
        }
        $id = $typed('m');
        if ($id === '' || ! ctype_digit($id) || strlen($id) > 10) {
            return $refuse('Choose the member again.');
        }
        if (! FuneralReceiptRecorder::validToken($request->input('form_token')) || $typed('expected') === '') {
            return $refuse('This form is out of date. Preview the payment again, then save.');
        }

        try {
            $result = $recorder->save([
                'm' => (int) $id, 'amount' => $typed('amount'), 'date' => $typed('date'), 'method' => $typed('method'),
                'notes' => $typed('notes'), 'form_token' => $typed('form_token'), 'expected' => $typed('expected'),
            ], $request->user());
        } catch (FuneralRecordRefused $e) {
            return $refuse($e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $refuse('Something went wrong. Nothing was saved. Try again.');
        }

        $receipt = $result['receipt'];

        return redirect()->route('funeral.receipts.show', $receipt->id)->with('success', $result['replayed']
            ? 'Already recorded as '.$receipt->number.'. Nothing more was saved.'
            : 'Payment recorded. Receipt '.$receipt->number.'.');
    }

    /** Pesewas held per period by completed rows, imported and recorded alike (the same sums FuneralStanding uses). */
    private function paidByPeriod(int $membershipId): array
    {
        $out = [];
        foreach (DB::table('funeral_dues_payments')->where('funeral_membership_id', $membershipId)->where('status', 'COMPLETED')->groupBy('period')
            ->selectRaw('period, CAST(SUM(ROUND(amount * 100)) AS SIGNED) as cents')->get() as $r) {
            $out[$r->period] = (int) $r->cents;
        }

        return $out;
    }

    /**
     * Up to 10 in all. First funeral records, by funeral number or by the name the Funeral pages show (church name if linked,
     * funeral-record name if not). Then, by NAME only, church members who have no funeral record at all (not by phone, Rhema
     * member ID or envelope number, and none of those is selected). A member who has a record shows once, as the record.
     */
    private function search(string $q): array
    {
        $like = '%'.addcslashes($q, '%_\\').'%';

        $records = $this->base()
            ->where(function ($w) use ($q, $like) {
                if (ctype_digit($q) && strlen($q) <= 10) {
                    $w->orWhere('funeral_memberships.funeral_member_no', $q);
                }
                $w->orWhere(fn ($x) => $x->whereNotNull('funeral_memberships.member_id')->whereRaw("CONCAT(members.first_name, ' ', members.last_name) LIKE ?", [$like]))
                    ->orWhere(fn ($x) => $x->whereNull('funeral_memberships.member_id')->where('funeral_memberships.full_name', 'like', $like));
            })
            ->orderBy('funeral_memberships.funeral_member_no')->limit(10)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'no' => (int) $r->funeral_member_no, 'name' => $this->nameOf($r), 'status' => $this->statusOf($r)])->all();

        $room = 10 - count($records);
        if ($room <= 0 || ctype_digit($q)) {
            return $records;
        }

        $people = DB::table('members')->whereNull('members.deleted_at')
            ->whereNotExists(fn ($x) => $x->select(DB::raw(1))->from('funeral_memberships')->whereColumn('funeral_memberships.member_id', 'members.id'))
            ->where(fn ($w) => $w->whereRaw("CONCAT(members.first_name, ' ', members.last_name) LIKE ?", [$like])
                ->orWhereRaw("CONCAT_WS(' ', members.first_name, members.other_name, members.last_name) LIKE ?", [$like]))
            ->orderBy('members.first_name')->orderBy('members.last_name')->limit($room)
            ->get(['members.id', 'members.first_name', 'members.last_name', 'members.membership_status'])
            ->map(fn ($r) => ['person' => (int) $r->id, 'name' => trim($r->first_name.' '.$r->last_name), 'status' => (string) $r->membership_status])->all();

        return array_merge($records, $people);
    }

    private function find(int $id): ?object
    {
        return $this->base()->where('funeral_memberships.id', $id)->first();
    }

    /** Only the columns this screen needs. No phone, no Rhema member ID. */
    private function base()
    {
        return DB::table('funeral_memberships')->leftJoin('members', 'members.id', '=', 'funeral_memberships.member_id')
            ->select('funeral_memberships.id', 'funeral_memberships.funeral_member_no', 'funeral_memberships.member_id', 'funeral_memberships.full_name',
                'funeral_memberships.is_active', 'funeral_memberships.withdrawal_date', 'funeral_memberships.dues_start', 'funeral_memberships.created_at',
                'funeral_memberships.updated_at', 'members.first_name as m_first', 'members.last_name as m_last');
    }

    private function nameOf(object $row): string
    {
        $name = $row->member_id !== null ? trim(($row->m_first ?? '').' '.($row->m_last ?? '')) : trim((string) $row->full_name);

        return $name !== '' ? $name : '—';
    }

    private function statusOf(object $row): string
    {
        return $row->withdrawal_date !== null ? 'Withdrawn' : ($row->is_active ? 'Active' : 'Not active');
    }

    private function cutover(): string
    {
        try {
            return Carbon::parse((string) config('funeral.cutover_date'))->toDateString();
        } catch (\Throwable) {
            return '2027-01-01';
        }
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }
}
