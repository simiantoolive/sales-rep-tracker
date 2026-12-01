<x-layout title="Sales reps">
    <h1>Sales reps</h1>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Employee code</th>
                    <th>Last ping</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($salesReps as $row)
                    <tr>
                        <td>{{ $row['model']->name }}</td>
                        <td class="muted">{{ $row['model']->employee_code }}</td>
                        <td class="muted">{{ $row['last_ping']?->format('Y-m-d H:i') ?? 'No pings yet' }}</td>
                        <td>
                            <a href="{{ route('sales-reps.day', ['salesRep' => $row['model'], 'date' => $row['last_tracked_on']]) }}">View day</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="muted">No sales reps yet. Run <code>php artisan db:seed</code> to load demo data.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-layout>
