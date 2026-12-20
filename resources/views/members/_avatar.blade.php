{{-- A member's round thumbnail for those who may see member records; everyone else gets the initial letter. --}}
@if($member && $member->photo && ! $member->trashed() && auth()->user()?->can('view members'))
    <img src="{{ \App\Support\Members\MemberPhotos::url($member, 'thumb') }}" class="member-avatar" style="object-fit:cover; flex:none;" loading="lazy" alt="">
@else
    <div class="member-avatar-placeholder">{{ strtoupper(mb_substr($member->first_name ?? $name ?? '', 0, 1)) }}</div>
@endif
