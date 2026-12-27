<!DOCTYPE html>
<html lang="{{ \App::getLocale() }}" dir="{{ htmldir() }}">
  <head>
    <base href="{{ url('/') }}/" />
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="x-ua-compatible" content="IE=edge,chrome=1">
    <title>{{ trans('app.application_title') }}</title>

    <link rel="stylesheet" href="{{ asset(mix('css/app-'.htmldir().'.css')) }}">
    {{-- 분석 단말 디자인 --}}
    <link rel="stylesheet" href="analyst/fonts/fonts.css">
    <link rel="stylesheet" href="analyst/theme.css?v={{ filemtime(public_path('analyst/theme.css')) }}">
    <script src="analyst/fx.js?v={{ filemtime(public_path('analyst/fx.js')) }}"></script>
    <meta name="description" content="{{ trans('app.application_description') }}">
    <link rel="author" href="@djaiss">
    <meta property="og:title" content="{{ trans('app.application_og_title') }}" />
    <link rel="shortcut icon" href="img/favicon.png">
  </head>

  @yield('content')

</html>
