@php
    $locale = in_array(request()->query('lang'), ['en', 'ar'], true)
        ? request()->query('lang')
        : (request()->getPreferredLanguage(['en', 'ar']) ?? 'en');
    $rtl = $locale === 'ar';
    $t = fn (string $key) => __('landing.'.$key, [], $locale);
    $scene = [
        'wordmark' => asset('images/landing/wordmark.png'),
        'screens' => array_map(fn (string $name) => asset("images/landing/{$name}-{$locale}.jpg"), ['home', 'diagnosis', 'report']),
        'parts' => $t('parts'),
        // Report cards that lift off the phone: [left, top, right, bottom] in the 1290x2796 capture.
        'cards' => $rtl ? [[46, 341, 1246, 1002], [46, 1038, 1246, 1310]] : [[46, 342, 1244, 1066], [46, 1104, 1244, 1376]],
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#086bee">
    <meta name="description" content="{{ $t('meta_description') }}">
    <title>{{ $t('page_title') }}</title>
    <link rel="icon" href="{{ asset('images/landing/mark.png') }}">
    <link rel="alternate" hreflang="en" href="{{ route('landing', ['lang' => 'en']) }}">
    <link rel="alternate" hreflang="ar" href="{{ route('landing', ['lang' => 'ar']) }}">
    <link rel="alternate" hreflang="x-default" href="{{ route('landing') }}">
    @vite(['resources/css/landing.css', 'resources/js/landing.js'])
</head>
<body>
<canvas id="gl" aria-hidden="true" data-scene="{{ json_encode($scene) }}"></canvas>
<header id="bar"><div class="glass">
 <a class="logo" href="#hero"><img src="{{ asset('images/landing/mark.png') }}" width="42" height="42" alt="">{{ $t('brand') }}</a>
 <nav aria-label="{{ $t('nav_label') }}"><a href="#signals">{{ $t('nav_how') }}</a><a href="#app">{{ $t('nav_app') }}</a><a href="#trust">{{ $t('nav_safety') }}</a></nav>
 <a class="lang" href="{{ route('landing', ['lang' => $rtl ? 'en' : 'ar']) }}" hreflang="{{ $rtl ? 'en' : 'ar' }}" lang="{{ $rtl ? 'en' : 'ar' }}">{{ $rtl ? 'English' : 'العربية' }}</a>
 <a class="get" href="#get">{{ $t('get_app') }}</a>
</div></header>
<main>
<section id="hero"><div class="pin"><div class="copy">
 <h1>{{ $t('hero_title_1') }}<br>{{ $t('hero_title_2') }}</h1>
 <p>{{ $t('hero_text') }}</p>
 <x-store-badges />
</div></div></section>

<section id="spark"><div class="pin"><div class="copy">
 <h2>{{ $t('spark_title') }}</h2>
 <p>{{ $t('spark_text') }}</p>
</div></div></section>

<section id="parts"><div class="pin"><div class="copy">
 <h2>{{ $t('parts_title') }}</h2>
 <p>{{ $t('parts_text') }}</p>
</div><div id="tags"></div></div></section>

<section id="signals"><div class="pin">
 <div class="copy"><h2>{{ $t('signals_title') }}</h2><p>{{ $t('signals_text') }}</p></div>
 <article class="card glass"><svg viewBox="0 0 200 54" preserveAspectRatio="none" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" aria-hidden="true"><path d="M200 9H60M200 27H20M200 45H110"/><path d="M98 38v14" stroke="#12cbe6"/></svg><h3>{{ $t('write_title') }}</h3><p>{{ $t('write_text') }}</p></article>
 <article class="card glass"><svg id="wave" viewBox="0 0 200 54" preserveAspectRatio="none" stroke="#fff" stroke-width="4" stroke-linecap="round" aria-hidden="true">@for ($i = 0; $i < 22; $i++)<line x1="{{ $i * 9.3 + 2 }}" x2="{{ $i * 9.3 + 2 }}" y1="{{ 27 - 5 - ($i * 7) % 17 }}" y2="{{ 27 + 5 + ($i * 7) % 17 }}"/>@endfor</svg><h3>{{ $t('sound_title') }}</h3><p>{{ $t('sound_text') }}</p></article>
 <article class="card glass"><svg viewBox="0 0 200 54" preserveAspectRatio="xMaxYMid" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" aria-hidden="true"><path d="M126 14V3h14M186 3h12v11M198 40v11h-12M140 51h-14V40"/><circle cx="162" cy="27" r="13"/><circle cx="162" cy="27" r="4" fill="#12cbe6" stroke="none"/></svg><h3>{{ $t('photo_title') }}</h3><p>{{ $t('photo_text') }}</p></article>
 <article class="card glass"><svg viewBox="0 0 200 54" preserveAspectRatio="none" fill="none" stroke="#fff" stroke-width="3" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="M0 34h50l10-26 14 42 12-28 7 12h107"/><path d="M60 8l14 42" stroke="#12cbe6"/></svg><h3>{{ $t('obd_title') }}</h3><p>{{ $t('obd_text') }}</p></article>
</div></section>

<section id="app"><div class="pin"><div class="copy">
 <h2>{{ $t('app_title') }}</h2>
 <ol id="steps">
  <li><h3>{{ $t('home_title') }}</h3><p>{{ $t('home_text') }}</p></li>
  <li><h3>{{ $t('ask_title') }}</h3><p>{{ $t('ask_text') }}</p></li>
  <li><h3>{{ $t('report_title') }}</h3><p>{{ $t('report_text') }}</p></li>
 </ol>
 <p class="note">{{ $t('sample_note') }}</p>
</div></div></section>

<section id="trust"><div class="pin">
 <h2>{{ $t('trust_title') }}</h2>
 <div class="row">
  <div class="glass"><h3>{{ $t('safety_title') }}</h3><p>{{ $t('safety_text') }}</p></div>
  <div class="glass"><h3>{{ $t('why_title') }}</h3><p>{{ $t('why_text') }}</p></div>
  <div class="glass"><h3>{{ $t('data_title') }}</h3><p>{{ $t('data_text') }}</p></div>
 </div>
 <p>{{ $t('disclaimer') }}</p>
</div></section>

<section id="get"><div class="pin">
 <div class="copy"><h2>{{ $t('cta_title') }}</h2>
 <x-store-badges /></div>
 <footer>
  <a href="{{ route('support', ['lang' => $locale]) }}">{{ $t('support') }}</a>
  <a href="{{ route('privacy', ['lang' => $locale]) }}">{{ $t('privacy') }}</a>
  <a href="{{ route('terms', ['lang' => $locale]) }}">{{ $t('terms') }}</a>
  <a href="{{ route('refunds', ['lang' => $locale]) }}">{{ $t('refunds') }}</a>
  <a href="{{ route('account-deletion.show', ['lang' => $locale]) }}">{{ $t('delete_account') }}</a>
  <a href="/admin">{{ $t('admin') }}</a>
  <span dir="ltr">© {{ date('Y') }} AutoMind</span>
 </footer>
</div></section>
</main>
<svg id="defs" width="0" height="0" style="position:absolute" aria-hidden="true"></svg>
</body>
</html>
