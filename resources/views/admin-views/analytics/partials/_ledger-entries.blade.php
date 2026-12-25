<details class="mt-1">
    <summary class="bo-section-link fs-12">{{ translate('View entries') }}</summary>
    <table class="table table-sm mb-0 mt-2 fs-12">
        <thead>
        <tr>
            <th>{{ translate('Who') }}</th>
            <th>{{ translate('Account') }}</th>
            <th class="text-end">{{ translate('Debit') }}</th>
            <th class="text-end">{{ translate('Credit') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach($entries as $entry)
            <tr>
                <td>{{ $entry['party'] }}</td>
                <td>{{ $entry['account'] }} <span class="bo-bar__meta">· {{ $entry['tag'] }}</span></td>
                <td class="text-end">{{ $entry['debit'] }}</td>
                <td class="text-end">{{ $entry['credit'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</details>
