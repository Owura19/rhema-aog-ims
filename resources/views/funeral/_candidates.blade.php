{{-- Church members that this funeral membership could be linked to. --}}
<table class="table">
    <thead><tr><th>Member</th><th>Member ID</th><th>Phone</th><th></th></tr></thead>
    <tbody>
        @foreach($candidates as $c)
        @php($others = $linkedCounts[$c->id] ?? 0)
        <tr>
            <td style="font-weight:600;">{{ trim($c->first_name.' '.$c->last_name) }}</td>
            <td>{{ $c->member_id }}</td>
            <td>{{ \App\Support\PhoneNumber::display(\App\Support\PhoneNumber::normalise($c->phone)) ?? '—' }}</td>
            <td>
                <form method="POST" action="{{ route('funeral.link', $membership) }}" style="display:flex; gap:8px; align-items:center;">
                    @csrf
                    <input type="hidden" name="member_id" value="{{ $c->id }}">
                    @if($others > 0)
                        <label style="font-size:12px; color:#b45309;"><input type="checkbox" name="confirm_existing" value="1"> Already has {{ $others }} linked; link this too</label>
                    @endif
                    <button type="submit" class="btn-primary btn-sm">Link</button>
                </form>
            </td>
        </tr>
        @endforeach
    </tbody>
</table>
