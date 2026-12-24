@use(Ejonasson\SlackMock\RichText)
@php
    $isData = $block['type'] === 'data_table';
    $header = $block['rows'][0] ?? [];
    $rows = array_slice($block['rows'] ?? [], 1);
    $pageSize = $isData ? $block['page_size'] ?? 5 : count($rows);
    $rowHeader = $isData ? $block['row_header_column_index'] ?? 0 : null;
    $column = fn (int $index): array => $block['column_settings'][$index] ?? [];
    $isNumeric = fn (int $index): bool => $rows !== [] && collect($rows)->every(fn (array $row): bool => ($row[$index]['type'] ?? null) === 'raw_number');
    $align = fn (int $index): string => in_array($column($index)['align'] ?? null, ['center', 'right'], true) ? $column($index)['align'] : ($isData && $isNumeric($index) ? 'right' : 'left');
@endphp
<div class="block table-block" @if ($isData) data-page-size="{{ $pageSize }}" @endif>
    <div class="scroll">
        <table>
            @isset($block['caption'])
                <caption>{{ $block['caption'] }}</caption>
            @endisset
            <thead>
                <tr>
                    @foreach ($header as $index => $cell)
                        <th scope="col" style="text-align: {{ $align($index) }}">
                            @if ($isData)
                                <button type="button" data-sort="{{ $index }}" @if ($isNumeric($index)) data-numeric @endif>{{ $cell['text'] ?? $cell['value'] ?? '' }}</button>
                            @elseif ($cell['type'] === 'rich_text')
                                <div class="rich-text">{{ RichText::html($cell) }}</div>
                            @else
                                {{ $cell['text'] ?? $cell['value'] ?? '' }}
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $number => $row)
                    <tr @if ($number >= $pageSize) hidden @endif>
                        @foreach ($row as $index => $cell)
                            <{{ $index === $rowHeader ? 'th scope=row' : 'td' }} @class(['wrap' => $column($index)['is_wrapped'] ?? false]) style="text-align: {{ $align($index) }}" @isset($cell['value']) data-value="{{ $cell['value'] }}" @endisset>
                                @if ($cell['type'] === 'rich_text')
                                    <div class="rich-text">{{ RichText::html($cell) }}</div>
                                @elseif ($cell['type'] === 'action_cell')
                                    @include('slack-mock::element', ['element' => $cell['element']])
                                @else
                                    {{ $cell['text'] ?? $cell['value'] ?? '' }}
                                @endif
                            </{{ $index === $rowHeader ? 'th' : 'td' }}>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if (count($rows) > $pageSize)
        <div class="pager muted">
            <span data-range>1–{{ $pageSize }} of {{ count($rows) }}</span>
            <button type="button" class="button" data-page="-1" disabled>Previous</button>
            <button type="button" class="button" data-page="1">Next</button>
        </div>
    @endif
</div>
