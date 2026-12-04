<div class="space-y-4">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-gray-500 dark:text-gray-400">
                <th class="py-1 pr-4">Belépés</th>
                <th class="py-1 pr-4">Kilépés</th>
                <th class="py-1 pr-4">Jelleg</th>
                <th class="py-1">Órák</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($segments as $segment)
                <tr class="border-t border-gray-100 dark:border-gray-700">
                    <td class="py-1 pr-4">{{ $segment->start_time ? $segment->start_time->format('H:i') : '—' }}</td>
                    <td class="py-1 pr-4">{{ $segment->end_time ? $segment->end_time->format('H:i') : '—' }}</td>
                    <td class="py-1 pr-4">{{ $segment->entry_method === 'card' ? 'Kártya' : 'Irodai' }}</td>
                    <td class="py-1">{{ $segment->hours !== null ? number_format((float) $segment->hours, 2) : '—' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="py-2 text-gray-500">Nincs mai bejegyzés.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="text-sm font-medium">
        Távollét összesen (szakaszok között): {{ $gap ?? '—' }}
    </div>
</div>
