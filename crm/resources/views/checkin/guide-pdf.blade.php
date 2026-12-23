@php
    use App\Services\CheckIn\ParticipantRecord;
    use App\Services\CheckIn\TripRoster;

    $mealNames = ['traditional' => 'Tradicional', 'vegetarian' => 'Vegetariana', 'vegan' => 'Vegana'];
    $when = collect([
        $trip->event_date?->locale('es')->translatedFormat('l j \d\e F \d\e Y'),
        $trip->start_time ? substr($trip->start_time, 0, 5) : null,
        $trip->destination,
    ])->filter()->implode(' · ');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Hoja del guía · {{ $trip->name }}</title>
<style>
    @font-face { font-family: 'Inter'; font-weight: normal; src: url('{{ $fonts }}/Inter-Regular.ttf'); }
    @font-face { font-family: 'Inter'; font-weight: bold; src: url('{{ $fonts }}/Inter-SemiBold.ttf'); }
    @page { margin: 12mm 10mm 14mm; }
    body { font-family: 'Inter', sans-serif; font-size: 9pt; color: #1C1A17; }
    h1 { font-size: 16pt; margin: 0 0 2mm; }
    p { margin: 0 0 2mm; }
    table { width: 100%; border-collapse: collapse; margin-top: 4mm; }
    thead { display: table-header-group; }
    th { text-align: left; font-size: 8pt; border-bottom: 1.5pt solid #1C1A17; padding: 1.5mm; }
    td { border-bottom: 0.5pt solid #8A857C; padding: 2mm 1.5mm; vertical-align: top; }
    tr { page-break-inside: avoid; }
    .box { width: 5mm; height: 5mm; border: 1pt solid #1C1A17; }
    .muted { color: #57524A; font-size: 8pt; }
    .alert { font-weight: bold; }
    footer { position: fixed; bottom: -9mm; left: 0; right: 0; font-size: 7.5pt; color: #57524A; }
</style>
</head>
<body>
    <footer>Datos personales de los inscritos. Destruye esta hoja al terminar la salida. Impresa el {{ now('America/Bogota')->locale('es')->translatedFormat('j \d\e F, H:i') }}.</footer>
    <h1>{{ $trip->name }}</h1>
    <p>{{ $when }}</p>
    <p><strong>{{ $people->count() }} personas.</strong> Alimentación: {{ collect($meals)->map(fn ($n, $m) => "{$n} ".mb_strtolower($m))->implode(', ') ?: 'sin datos' }}.</p>
    <table>
        <thead>
            <tr>
                <th style="width:9mm;">Llegó</th>
                <th style="width:62mm;">Nombre</th>
                <th style="width:36mm;">WhatsApp</th>
                <th style="width:24mm;">Comida</th>
                <th>Alergias</th>
                <th style="width:62mm;">En una emergencia llamar a</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($people as $seat)
                @php($p = $seat->participant)
                @php($allergies = TripRoster::allergies($p->allergies))
                <tr>
                    <td><div class="box"></div></td>
                    <td><strong>{{ $p->full_name }}</strong><br><span class="muted">{{ trim((ParticipantRecord::DOCUMENT_TYPES[strtolower((string) $p->document_type)] ?? $p->document_type).' '.$p->document_number) }}</span></td>
                    <td>{{ $p->whatsapp }}</td>
                    <td>{{ $mealNames[$p->meal_type] ?? '' }}</td>
                    <td class="{{ $allergies ? 'alert' : '' }}">{{ $allergies ?? 'Ninguna' }}</td>
                    <td>@if ($p->emergency_phone){{ $p->emergency_name }}<br>{{ $p->emergency_phone }}@else<span class="muted">Preguntar: ______________________</span>@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
