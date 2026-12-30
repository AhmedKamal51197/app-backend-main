@php
    $ar = request()->getPreferredLanguage(['ar', 'en']) !== 'en';
    [$title, $text, $color, $icon] = match ($status) {
        'paid' => [$ar ? 'تم الدفع بنجاح' : 'Payment successful', $ar ? 'يمكنك الرجوع إلى تطبيق معاون.' : 'You can go back to the Moawen app.', '#1f9d61', 'M5 13l4 4L19 7'],
        'pending' => [$ar ? 'جارٍ تأكيد الدفع' : 'Confirming your payment', $ar ? 'سنرسل لك إشعارًا فور التأكيد. لا تدفع مرة أخرى.' : 'We will notify you once it is confirmed. Do not pay again.', '#c77700', 'M12 7v5l3 2'],
        default => [$ar ? 'لم يكتمل الدفع' : 'Payment not completed', $ar ? 'ارجع إلى تطبيق معاون وحاول مرة أخرى.' : 'Go back to the Moawen app and try again.', '#c93434', 'M7 7l10 10M17 7L7 17'],
    };
@endphp
<!DOCTYPE html>
<html lang="{{ $ar ? 'ar' : 'en' }}" dir="{{ $ar ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} - {{ $ar ? 'معاون' : 'Moawen' }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f6f3fb; color: #2b1b4d; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; text-align: center }
        main { padding: 24px; max-width: 340px }
        svg { width: 72px; height: 72px }
        h1 { font-size: 22px; margin: 20px 0 8px }
        p { font-size: 16px; line-height: 1.7; margin: 0; color: #5d5075 }
        .brand { margin-top: 36px; font-weight: 700; color: #4b2a8c }
    </style>
</head>
<body>
<main>
    <svg viewBox="0 0 24 24" fill="none" stroke="{{ $color }}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10.5"/><path d="{{ $icon }}"/></svg>
    <h1>{{ $title }}</h1>
    <p>{{ $text }}</p>
    <p class="brand">{{ $ar ? 'معاون' : 'Moawen' }}</p>
</main>
</body>
</html>
