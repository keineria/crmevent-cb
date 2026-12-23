@extends('public.layout')

@push('head')
    <style>
        .top { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .lang { font-size: 14px; }
        label { display: block; font-weight: 600; margin: 0 0 6px; }
        input { width: 100%; min-height: 48px; padding: 10px 12px; margin: 0 0 16px; border: 1px solid var(--border); border-radius: 8px; background: var(--card); color: var(--text); font: inherit; }
        input:focus-visible { outline: 3px solid var(--primary); outline-offset: 1px; }
        .error { color: #B42318; font-size: 14px; margin: -8px 0 16px; }
        .ok { border: 1px solid var(--primary); border-radius: 8px; padding: 12px; color: var(--text); }
        @media (prefers-color-scheme: dark) { .error { color: #FDA29B; } }
    </style>
@endpush

@section('content')
    <h1>{{ $t['title'] }}</h1>
    <p style="margin-bottom:12px;">{{ $t['for'] }} <strong style="color:var(--text);">{{ $participant->full_name }}</strong></p>
    @if (session('saved'))
        <p class="ok" role="status">{{ $t['saved'] }}</p>
    @else
        <p>{{ $t['intro'] }}</p>
        @if ($participant->emergency_name)
            <p>{{ str_replace(':name', \Illuminate\Support\Str::of($participant->emergency_name)->before(' '), $t['have']) }}</p>
        @endif
        <form method="POST" novalidate>
            @csrf
            <label for="emergency_name">{{ $t['name'] }}</label>
            <input id="emergency_name" name="emergency_name" value="{{ old('emergency_name') }}" maxlength="120" autocomplete="off" required @error('emergency_name') aria-invalid="true" aria-describedby="err-name" @enderror>
            @error('emergency_name')<p class="error" id="err-name" role="alert">{{ $message }}</p>@enderror
            <label for="emergency_phone">{{ $t['phone'] }}</label>
            <input id="emergency_phone" name="emergency_phone" type="tel" value="{{ old('emergency_phone') }}" maxlength="40" autocomplete="off" placeholder="+57 300 123 4567" required @error('emergency_phone') aria-invalid="true" aria-describedby="err-phone" @enderror>
            @error('emergency_phone')<p class="error" id="err-phone" role="alert">{{ $message }}</p>@enderror
            <button type="submit">{{ $t['save'] }}</button>
        </form>
    @endif
    <p class="lang" style="margin:20px 0 0;"><a href="?idioma={{ $lang === 'es' ? 'en' : 'es' }}" lang="{{ $lang === 'es' ? 'en' : 'es' }}">{{ $lang === 'es' ? 'English' : 'Español' }}</a></p>
@endsection
