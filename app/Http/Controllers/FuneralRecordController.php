<?php

namespace App\Http\Controllers;

use App\Models\FuneralMembership;
use App\Services\Funeral\FuneralDuesAllocator;
use App\Services\Funeral\FuneralDuesRates;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The record screen (Stage 4a): find a funeral member, see what they owe by month, and PREVIEW how a typed amount
 * would be split across months. Nothing is saved, and there is no save route. Gated on "record funeral payments" alone,
 * so it shows only what is needed to take a payment: funeral no., name (as the Funeral pages show it), standing, the
 * unpaid months and the form. No phone, no history, and no link to a Funeral page unless the user may open it.
 */
class FuneralRecordController extends Controller
{
    public function show(Request $request, FuneralStanding $standing, FuneralDuesRates $rates, FuneralDuesAllocator $allocator): View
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

        $id = $this->text($request, 'm');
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
            'q' => $q, 'results' => $results, 'member' => $member, 'notFound' => $notFound, 'preview' => $preview, 'form' => $form,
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

        return [$member, $split + ['errors' => $errors, 'valid' => $errors === []]];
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

    /** Up to 10 by funeral number or by the name the Funeral pages show (church name if linked, funeral-record name if not). */
    private function search(string $q): array
    {
        $like = '%'.addcslashes($q, '%_\\').'%';

        return $this->base()
            ->where(function ($w) use ($q, $like) {
                if (ctype_digit($q) && strlen($q) <= 10) {
                    $w->orWhere('funeral_memberships.funeral_member_no', $q);
                }
                $w->orWhere(fn ($x) => $x->whereNotNull('funeral_memberships.member_id')->whereRaw("CONCAT(members.first_name, ' ', members.last_name) LIKE ?", [$like]))
                    ->orWhere(fn ($x) => $x->whereNull('funeral_memberships.member_id')->where('funeral_memberships.full_name', 'like', $like));
            })
            ->orderBy('funeral_memberships.funeral_member_no')->limit(10)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'no' => (int) $r->funeral_member_no, 'name' => $this->nameOf($r), 'status' => $this->statusOf($r)])->all();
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
