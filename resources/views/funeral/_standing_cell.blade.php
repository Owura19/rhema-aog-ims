{{-- The Standing column cell. $st = ['verdict' => ..., 'owed' => ?string] from the standings map, or null when nothing is imported. --}}
<td class="standing-cell">@include('funeral._standing_badge', ['verdict' => $st['verdict'] ?? 'no_records'])@if(! empty($st['owed']))<div style="font-size:12px; color:#991b1b; margin-top:2px;">GH₵ {{ $st['owed'] }} owed</div>@endif</td>
