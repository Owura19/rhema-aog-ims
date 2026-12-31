{{-- The standing choice in the filter bar. $standingFilter is '', arrears, good or attention. --}}
<select name="standing" class="form-control" style="width:200px; max-width:100%;" aria-label="Filter by standing">
    @foreach(['' => 'All standings', 'arrears' => 'In arrears', 'good' => 'In good standing', 'attention' => 'Needs attention'] as $value => $label)
        <option value="{{ $value }}" @selected($standingFilter === $value)>{{ $label }}</option>
    @endforeach
</select>
