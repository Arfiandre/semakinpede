<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'Semakin Pede - Komunitas Futures') }}</title>

        @php
            $faviconUrl = asset('favicon.ico');
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('site_settings')) {
                    $setting = \App\Models\SiteSetting::select('logo_url')->first();
                    if (!empty($setting?->logo_url)) {
                        $faviconUrl = $setting->logo_url;
                    }
                }
            } catch (\Throwable $e) {
                // Fallback ke favicon bawaan jika database belum siap
            }
        @endphp
        <link rel="icon" id="app-favicon" href="{{ $faviconUrl }}">
        <link rel="apple-touch-icon" href="{{ $faviconUrl }}">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800;900&display=swap" rel="stylesheet">

        <!-- Scripts -->
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx'])
        @inertiaHead
    </head>
    <body class="min-h-full bg-white text-[#0A1628] antialiased">
        @inertia
    </body>
</html>
