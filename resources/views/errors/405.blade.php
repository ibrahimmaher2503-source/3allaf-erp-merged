<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ str_starts_with(app()->getLocale(), 'ar') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ str_starts_with(app()->getLocale(), 'ar') ? 'طريقة الطلب غير مدعومة' : 'Method Not Allowed' }} - 3allaf | علاف</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-900 dark:text-zinc-100 flex items-center justify-center p-4">
    @php
        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $requestId = \Illuminate\Support\Facades\Context::get('request_id') ?? request()->header('X-Request-ID') ?? 'REQ-UNAVAILABLE';
        $returnUrl = \App\Support\SafeErrorNavigation::returnUrl(request());
        $dashboardUrl = \App\Support\SafeErrorNavigation::dashboardUrl();
    @endphp
    <div class="max-w-md w-full bg-white dark:bg-zinc-800 rounded-xl shadow-sm border border-zinc-200 dark:border-zinc-700 p-6 text-center space-y-6">
        <div class="mx-auto w-12 h-12 rounded-full bg-amber-100 dark:bg-amber-950/50 text-amber-600 dark:text-amber-400 flex items-center justify-center" aria-hidden="true">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86l-7.1 12.28A1 1 0 004.05 17.6h15.9a1 1 0 00.86-1.46l-7.1-12.28a1 1 0 00-1.72 0z" />
            </svg>
        </div>
        <div class="space-y-2">
            <h1 class="text-xl font-bold tracking-tight">{{ $isArabic ? 'لا يمكن فتح هذا الرابط مباشرة' : 'Method not allowed' }}</h1>
            <p class="text-xs text-zinc-500 dark:text-zinc-400 uppercase tracking-widest font-semibold">{{ $isArabic ? '405' : 'Method not allowed (405)' }}</p>
        </div>
        <p class="text-sm text-zinc-600 dark:text-zinc-300 leading-relaxed">
            {{ $isArabic ? 'هذا العنوان مخصص لإرسال البيانات من داخل النظام ولا يمكن فتحه أو تحديثه مباشرة. ارجع للصفحة السابقة أو لوحة التحكم.' : 'This address handles form actions and cannot be opened or refreshed directly. Return to the previous page or the dashboard.' }}
        </p>
        <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-md bg-zinc-100 dark:bg-zinc-700/50 text-xs font-mono text-zinc-600 dark:text-zinc-300 border border-zinc-200 dark:border-zinc-600 max-w-full truncate">
            <span class="text-zinc-400 dark:text-zinc-500 select-none">ID:</span>
            <span class="truncate">{{ $requestId }}</span>
        </div>
        <div class="pt-2 flex flex-col sm:flex-row items-center justify-center gap-3">
            <a href="{{ $returnUrl }}" target="_top" class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-lg bg-zinc-900 text-white dark:bg-zinc-100 dark:text-zinc-900 hover:bg-zinc-800 dark:hover:bg-white transition-colors">
                {{ $isArabic ? 'العودة للصفحة السابقة' : 'Return to previous page' }}
            </a>
            @if ($returnUrl !== $dashboardUrl)
                <a href="{{ $dashboardUrl }}" target="_top" class="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium rounded-lg bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 hover:bg-zinc-200 dark:hover:bg-zinc-700 transition-colors border border-zinc-200 dark:border-zinc-700">
                    {{ $isArabic ? 'لوحة التحكم' : 'Dashboard' }}
                </a>
            @endif
        </div>
    </div>
</body>
</html>
