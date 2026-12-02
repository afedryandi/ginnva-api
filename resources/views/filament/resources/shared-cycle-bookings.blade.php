@include('filament.partials.plain-ui')

<div class="pu pu-stack">
    <p class="pu-muted" style="margin: 0;">
        {{ $cycle->material?->name }}: dibuka {{ $cycle->opened_at->translatedFormat('d M Y') }},
        {{ $cycle->closed_at ? 'habis ' . $cycle->closed_at->translatedFormat('d M Y') : 'masih dipakai' }}.
        @if ($cycle->costPerBooking() !== null && $showCost)
            Biaya per booking Rp{{ number_format($cycle->costPerBooking(), 0, ',', '.') }}.
        @endif
    </p>

    @if ($bookings->isEmpty())
        <p class="pu-muted" style="margin: 0;">Belum ada booking yang ditautkan ke siklus ini. Installer menautkannya dari SPK.</p>
    @else
        <div class="pu-scroll">
            <table class="pu-table is-dense">
                <thead>
                    <tr>
                        <th>No Booking</th>
                        <th>Pelanggan</th>
                        <th>Kendaraan</th>
                        <th>Tanggal</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($bookings as $booking)
                        <tr>
                            <td>
                                @if ($booking->canOpen)
                                    <a class="pu-link" href="{{ \App\Filament\Resources\BookingResource::getUrl('view', ['record' => $booking->id]) }}">{{ $booking->booking_number }}</a>
                                @else
                                    {{ $booking->booking_number }}
                                @endif
                            </td>
                            <td>{{ $booking->customer_name ?: '—' }}</td>
                            <td>{{ trim(($booking->vehicle_brand ?? '') . ' ' . ($booking->vehicle_model ?? '') . ' ' . ($booking->vehicle_plate ? '(' . $booking->vehicle_plate . ')' : '')) ?: '—' }}</td>
                            <td>{{ $booking->preferred_date?->translatedFormat('d M Y') ?? '—' }}</td>
                            <td>{{ ucfirst(str_replace('_', ' ', (string) $booking->status)) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
