@if (($anonymity['mode'] ?? 'disuse') === 'choose')
    <div class="comment_form_option">
        <label><input type="checkbox" name="allow_anonymity" value="1"> {{ xe_trans('board::anonymity') }}</label>
    </div>
@elseif (($anonymity['mode'] ?? 'disuse') === 'use')
    <input type="hidden" name="allow_anonymity" value="1">
    <div class="comment_form_option">{{ xe_trans('board::anonymity') }}: {{ $anonymity['name'] }}</div>
@endif
