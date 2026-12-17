<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $data['memo']['title'] }}</title>
    <style>
        @page { margin: 2.5cm 2.5cm 2.5cm 3cm; }
        body { font-family: 'DejaVu Serif', serif; font-size: 10.5pt; line-height: 1.5; color: #000; }
        h1 { font-size: 14pt; text-align: center; margin: 0 0 4px; text-transform: uppercase; }
        h2 { font-size: 11.5pt; margin: 18px 0 6px; }
        table { width: 100%; border-collapse: collapse; }
        .info td { padding: 2px 4px; vertical-align: top; }
        .grid th, .grid td { border: 1px solid #000; padding: 5px 7px; vertical-align: top; }
        .grid th { background: #eeeeee; text-align: center; }
        .right { text-align: right; }
        .center { text-align: center; }
        .summary p { margin: 0 0 8px; text-align: justify; }
        .summary ul, .summary ol { margin: 0 0 8px 0; padding-left: 22px; }
        .signature { margin-top: 28px; width: 55%; margin-left: 45%; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
@php
    $m = $data['memo'];
    $l = $data['letter'];
@endphp

@if ($l)
    <p class="right">{{ $l['letter_date_label'] ?? '' }}</p>

    <table class="info">
        <tr>
            <td style="width: 70px;">Nomor</td><td style="width: 10px;">:</td>
            <td>{{ $l['letter_number'] ?? '-' }}</td>
        </tr>
        <tr>
            <td>Perihal</td><td>:</td>
            <td>{{ $l['subject'] ?? '-' }}</td>
        </tr>
    </table>

    <p style="margin-top: 16px;">
        Yth.<br>
        {{ $l['recipient'] ?? '-' }}
    </p>

    @if (! empty($l['opening_paragraph']))
        <p style="text-align: justify;">{!! nl2br(e($l['opening_paragraph'])) !!}</p>
    @endif

    <div class="signature">
        {{ $l['signer_position'] ?? '' }}
        <br><br><br><br>
        <strong>{{ $l['signer_name'] ?? '' }}</strong><br>
        {{ $l['signer_rank'] ?? '' }}
    </div>

    <div class="page-break"></div>
@endif

<h1>Notulen Rapat</h1>
<p class="center" style="margin: 0 0 14px;"><strong>{{ $m['title'] }}</strong></p>

<table class="info">
    <tr><td style="width: 120px;">Hari/Tanggal</td><td style="width: 10px;">:</td><td>{{ $m['meeting_date_label'] ?? '-' }}</td></tr>
    <tr><td>Waktu</td><td>:</td><td>{{ $m['meeting_time_label'] ?? '-' }}</td></tr>
    <tr><td>Tempat</td><td>:</td><td>{{ $m['location'] ?? '-' }}</td></tr>
    <tr><td>Pimpinan Rapat</td><td>:</td><td>{{ $m['leader_name'] ?? '-' }}</td></tr>
    <tr><td>Notulis</td><td>:</td><td>{{ $m['notetaker_name'] ?? '-' }}</td></tr>
</table>
@if (! empty($m['agenda']))
    <h2>Agenda Pembahasan</h2>
    <p style="text-align: justify;">{!! nl2br(e($m['agenda'])) !!}</p>
@endif

<h2>Ringkasan Rapat</h2>
@if ($data['summary_html'] !== '')
    <div class="summary">{!! $data['summary_html'] !!}</div>
@else
    <p><em>Belum ada ringkasan.</em></p>
@endif

<h2>Daftar Hadir</h2>
<table class="grid">
    <thead>
        <tr>
            <th style="width: 35px;">No</th>
            <th>Nama</th>
            <th>Instansi / Jabatan</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($data['attendees'] as $a)
            <tr>
                <td class="center">{{ $a['no'] }}</td>
                <td>{{ $a['name'] }}</td>
                <td>{{ $a['agency_or_position'] ?? '-' }}</td>
            </tr>
        @empty
            <tr><td colspan="3" class="center">Belum ada peserta.</td></tr>
        @endforelse
    </tbody>
</table>
</body>
</html>