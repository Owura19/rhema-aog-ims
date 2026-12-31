<?php

namespace App\Http\Controllers;

use App\Models\FuneralChange;
use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Services\Funeral\FuneralArrearsList;
use App\Services\Funeral\FuneralFacts;
use App\Services\Funeral\FuneralLiabilityBackfill;
use App\Services\Funeral\FuneralLinker;
use App\Services\Funeral\FuneralMembershipActions;
use App\Services\Funeral\FuneralStanding;
use App\Services\Funeral\FuneralStandingColumn;
use App\Services\Harvest\NameMatcher;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The Funeral page: the funeral board's imported records. Viewing needs 'view funeral', linking and unlinking
 * 'manage funeral'. Standalone: nothing here reads or writes the ledger. Responses are no-store (routes/funeral.php).
 */
class FuneralController extends Controller
{
    public function index(Request $request, FuneralStandingColumn $column): View
    {
        $search = trim((string) $request->query('q', ''));
        $query = FuneralMembership::query()
            ->whereNotNull('funeral_memberships.member_id')
            ->leftJoin('members', 'members.id', '=', 'funeral_memberships.member_id')
            ->select('funeral_memberships.*', 'members.first_name as m_first', 'members.last_name as m_last', 'members.member_id as m_code')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('funeral_memberships.funeral_member_no', $search)
                ->orWhere('members.first_name', 'like', "%{$search}%")
                ->orWhere('members.last_name', 'like', "%{$search}%")
                ->orWhere('members.member_id', 'like', "%{$search}%")))
            ->orderBy('funeral_memberships.funeral_member_no');

        [$rows, $standings, $meta, $filter] = $this->withStanding($request, $column, $query, 'funeral.index');

        return view('funeral.index', ['rows' => $rows, 'search' => $search, 'standings' => $standings, 'standingMeta' => $meta, 'standingFilter' => $filter] + $this->counts());
    }

    public function holding(Request $request, FuneralStandingColumn $column): View
    {
        $search = trim((string) $request->query('q', ''));
        $query = FuneralMembership::whereNull('member_id')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('funeral_member_no', $search)->orWhere('full_name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
            ->withCount(['duesPayments', 'levyPayments'])
            ->orderBy('funeral_member_no');

        [$rows, $standings, $meta, $filter] = $this->withStanding($request, $column, $query, 'funeral.holding');

        return view('funeral.holding', ['rows' => $rows, 'search' => $search, 'standings' => $standings, 'standingMeta' => $meta, 'standingFilter' => $filter] + $this->counts());
    }

    /**
     * Page the list and work out the standing of the rows shown. No filter: page in SQL, then standing for those rows only.
     * A filter: standing for every matching-search row, then filter and page in PHP. With nothing imported there is no
     * standing, so the filter is ignored and nobody is hidden.
     *
     * @return array{0: \Illuminate\Contracts\Pagination\LengthAwarePaginator, 1: array, 2: array, 3: string}
     */
    private function withStanding(Request $request, FuneralStandingColumn $column, $query, string $routeName): array
    {
        $meta = $column->meta();
        $filter = $meta['has_records'] ? $column->filter($request) : '';

        if ($filter !== '') {
            [$rows, $standings] = $column->filteredPage($query->get(), $filter, $request, route($routeName));
        } else {
            $rows = $query->paginate(FuneralStandingColumn::PER_PAGE)->withQueryString();
            $standings = $meta['has_records'] ? $column->forRows($rows->items()) : [];
        }

        return [$rows, $standings, $meta, $filter];
    }

    public function events(): View
    {
        $events = FuneralEvent::withCount('levyPayments')
            ->withSum('levyPayments', 'amount')
            ->orderByDesc('date_recorded')->orderByDesc('id')
            ->get();

        return view('funeral.events', ['events' => $events] + $this->counts());
    }

    /** Who is behind, from FuneralStanding. Read-only; 50 to a page; the figures are "per records to <date>". */
    public function arrears(Request $request, FuneralArrearsList $list): View
    {
        $data = $list->build($request->query());
        $perPage = 50;
        $page = max(1, (int) $request->query('page', 1));
        $rows = new LengthAwarePaginator(
            array_slice($data['rows'], ($page - 1) * $perPage, $perPage), count($data['rows']), $perPage, $page,
            ['path' => route('funeral.arrears'), 'query' => $request->except('page')],
        );

        return view('funeral.arrears', ['rows' => $rows, 'summary' => $data['summary'], 'attention' => $data['attention'], 'filters' => $data['filters'], 'meta' => $data['meta']] + $this->counts());
    }

    public function show(Request $request, FuneralMembership $membership): View
    {
        $facts = app(FuneralFacts::class);
        $search = trim((string) $request->query('find', ''));

        $results = collect();
        $suggestions = collect();
        if ($membership->member_id === null && auth()->user()->can('manage funeral')) {
            $suggestions = $this->suggestions($membership);
            if ($search !== '') {
                $results = Member::query()
                    ->where(fn ($w) => $w->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('member_id', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                    ->orderBy('first_name')->limit(15)->get(['id', 'member_id', 'first_name', 'last_name', 'phone']);
            }
        }

        $linkedCounts = [];
        foreach ($suggestions->merge($results) as $candidate) {
            $linkedCounts[$candidate->id] = app(FuneralLinker::class)->othersLinkedTo($candidate->id, $membership->id);
        }

        return view('funeral.show', [
            'membership' => $membership->load('member'),
            'facts' => $facts->for($membership),
            'standing' => app(FuneralStanding::class)->for($membership),   // its own variable: never set on the model
            'recordsTo' => $facts->recordsTo(),
            'dues' => $membership->duesPayments()->orderByDesc('period')->orderByDesc('id')->limit(60)->get(),
            'levies' => $membership->levyPayments()->with('event')->get()->sortByDesc(fn ($l) => $l->event?->date_recorded),
            'changes' => FuneralChange::where('funeral_membership_id', $membership->id)->orderByDesc('id')->limit(50)->get(),
            'suggestions' => $suggestions, 'results' => $results, 'search' => $search, 'linkedCounts' => $linkedCounts,
            'levyPreview' => $request->user()->can('manage funeral') ? app(FuneralLiabilityBackfill::class)->previewFor($membership->id) : null,
        ] + $this->counts());
    }

    public function link(Request $request, FuneralMembership $membership, FuneralLinker $linker): RedirectResponse
    {
        $data = $request->validate(['member_id' => ['required', 'integer'], 'confirm_existing' => ['nullable', 'boolean']]);

        if ($linker->othersLinkedTo((int) $data['member_id'], $membership->id) > 0 && ! $request->boolean('confirm_existing')) {
            return back()->with('error', 'That member already has a funeral membership linked. Tick the box to link this one as well.');
        }

        try {
            $linker->link($membership->id, (int) $data['member_id'], $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('funeral.show', $membership)->with('success', 'Linked.');
    }

    public function unlink(Request $request, FuneralMembership $membership, FuneralLinker $linker): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);

        try {
            $linker->unlink($membership->id, $request->user(), $data['note']);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('funeral.show', $membership)->with('success', 'Unlinked. It is back in the "Not yet linked" list.');
    }

    public function withdraw(Request $request, FuneralMembership $membership, FuneralMembershipActions $actions): RedirectResponse
    {
        return $this->changed($request, $membership, 'Withdrawal recorded.',
            fn () => $actions->withdraw($membership->id, $this->text($request, 'date'), $this->text($request, 'reason'), $request->user()));
    }

    public function reinstate(Request $request, FuneralMembership $membership, FuneralMembershipActions $actions): RedirectResponse
    {
        $keep = $this->text($request, 'start_choice') === 'keep';
        $message = match (true) {
            $keep && $membership->withdrawal_date !== null => 'Reinstated. Keeping the old start month ('.$membership->dues_start.') means the months since they left will show as owed.',
            $keep => 'Marked active. The dues start month stays at '.$membership->dues_start.'.',
            default => 'Reinstated.',
        };

        return $this->changed($request, $membership, $message, function () use ($request, $membership, $actions, $keep) {
            $choice = $this->text($request, 'start_choice');
            if (! in_array($choice, ['keep', 'new'], true)) {
                throw new InvalidArgumentException('Choose whether to keep the old start month or give a new one.');
            }

            return $actions->reinstate($membership->id, $keep ? null : $this->text($request, 'start_month'), $this->text($request, 'reason'), $request->user());
        });
    }

    public function setStart(Request $request, FuneralMembership $membership, FuneralMembershipActions $actions): RedirectResponse
    {
        return $this->changed($request, $membership, 'Dues start month saved.',
            fn () => $actions->setStart($membership->id, $this->text($request, 'month'), $this->text($request, 'reason'), $request->user()));
    }

    /** What adding the missing levies would do, before anything is written. */
    public function leviesPreview(FuneralMembership $membership, FuneralLiabilityBackfill $backfill): View
    {
        return view('funeral.levies', ['membership' => $membership, 'preview' => $backfill->previewFor($membership->id)] + $this->counts());
    }

    /** Insert the missing levy rows. Existing rows are never changed. */
    public function leviesConfirm(Request $request, FuneralMembership $membership, FuneralLiabilityBackfill $backfill): RedirectResponse
    {
        $result = $backfill->applyFor($membership->id, $request->user());

        return redirect()->route('funeral.show', $membership)->with('success', $result['added'] === 0
            ? 'Nothing to add: every levy this member owes is already on record.'
            : 'Added '.$result['added'].' '.($result['added'] === 1 ? 'levy' : 'levies').' totalling GH₵ '.number_format($result['cents'] / 100, 2).'.');
    }

    /** Run a change; a refusal goes back to the form with what was typed. Afterwards say what it means for the levies. */
    private function changed(Request $request, FuneralMembership $membership, string $message, callable $do): RedirectResponse
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $levies = app(FuneralLiabilityBackfill::class)->previewFor($membership->id);
        if ($levies['to_add'] > 0) {
            return redirect()->route('funeral.levies.preview', $membership)->with('success', $message.' Some levies need adding: check them below.');
        }
        if ($levies['kept'] > 0) {
            $message .= ' '.($levies['kept'] === 1 ? '1 levy already on record is kept and still counts.' : $levies['kept'].' levies already on record are kept and still count.');
        }

        return redirect()->route('funeral.show', $membership)->with('success', $message);
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    /** Rhema members whose name or phone matches this funeral member. */
    private function suggestions(FuneralMembership $membership)
    {
        $words = NameMatcher::words($membership->full_name);
        $phone = PhoneNumber::normalise($membership->phone);

        $candidates = Member::query()
            ->where(function ($w) use ($words, $phone) {
                foreach ($words as $word) {
                    $w->orWhere('first_name', 'like', "%{$word}%")->orWhere('last_name', 'like', "%{$word}%");
                }
                if ($phone) {
                    $w->orWhere('phone', $phone)->orWhere('alt_phone', $phone);
                }
            })
            ->limit(200)->get();

        return $candidates
            ->filter(fn (Member $m) => NameMatcher::matchesMember($m, $membership->full_name)
                || ($phone && in_array($phone, [PhoneNumber::normalise($m->phone), PhoneNumber::normalise($m->alt_phone)], true)))
            ->take(8)->values();
    }

    private function counts(): array
    {
        return [
            'linkedCount' => FuneralMembership::whereNotNull('member_id')->count(),
            'holdingCount' => FuneralMembership::whereNull('member_id')->count(),
        ];
    }
}
