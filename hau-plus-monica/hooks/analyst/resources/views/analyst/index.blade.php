@php($late = $nodes->filter(fn ($n) => ! $n['partial'] && ($n['days'] === null || $n['days'] > 30))->count())
<!DOCTYPE html>
<html lang="ko">
  <head>
    <base href="{{ url('/') }}/" />
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#04090c">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>관계도 | Monica</title>
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="shortcut icon" href="img/favicon.png">
    <link rel="stylesheet" href="analyst/fonts/fonts.css">
    <link rel="stylesheet" href="analyst/home.css?v={{ filemtime(public_path('analyst/home.css')) }}">
    <script src="analyst/fx.js?v={{ filemtime(public_path('analyst/fx.js')) }}"></script>
  </head>
  <body>
    {{-- 한 번 접속할 때 한 번만 나오는 장면. 스크립트가 멈춰도 CSS가 알아서 걷는다. --}}
    <script>try{if(!FX.still&&!sessionStorage.getItem('an-in'))document.body.className='booting'}catch(e){}</script>
    @include('partials.header', ['standalone' => true])
    <main class="an-main">
      <canvas id="sky" aria-hidden="true"></canvas>
      <div id="graph" class="an-graph"><div id="world"></div></div>
      <div class="an-title hud">
        <h1>관계도</h1>
        <p>
          @if ($nodes->isEmpty())
            아직 인물이 없어요
          @else
            인물 {{ $nodes->count() }}명@if ($hidden > 0) (최근에 연락한 순서)@endif<span>·</span>적어 둔 관계 {{ $edges->count() }}개
          @endif
        </p>
        @if ($late > 0)
          <button type="button" id="late" aria-pressed="false">한 달 넘게 연락 없는 {{ $late }}명 찾기</button>
        @endif
      </div>
      <div class="an-zoom hud">
        <button type="button" id="zoom-out" aria-label="축소">−</button>
        <button type="button" id="zoom-in" aria-label="확대">+</button>
        <button type="button" id="zoom-fit">전체 보기</button>
      </div>
      <section id="person" class="an-person an-corner hud" aria-label="선택한 인물"></section>
      <aside class="an-ai hud" aria-label="전용 AI">
        <div class="an-ai-head">
          <h2>전용 AI</h2>
          <p id="ai-state">{{ $aiOn ? '서버 안에서만 돌아요' : '정해진 명령만 알아들어요' }}</p>
          <canvas id="wave" aria-hidden="true"></canvas>
        </div>
        <div id="log" class="an-log" role="log" aria-live="polite"></div>
        <form id="ask" class="an-ask">
          <input id="ask-text" aria-label="AI 명령 입력" placeholder="명령을 적어 주세요" maxlength="500" autocomplete="off">
          <button type="submit">보내기</button>
        </form>
      </aside>
      <div class="an-boot" aria-hidden="true">
        <svg viewBox="0 0 200 200"><circle cx="100" cy="100" r="92"/><circle cx="100" cy="100" r="78"/><path d="M100 0v22M100 178v22M0 100h22M178 100h22"/></svg>
        <div><b>{{ trim(auth()->user()->first_name) ?: 'Monica' }}</b><p>신원 확인</p><p>인물 {{ $nodes->count() }}명 불러오기</p><p>관계 {{ $edges->count() }}개 연결</p>@if ($aiOn)<p>전용 AI 준비</p>@endif</div>
      </div>
      <p id="say" class="an-sr" role="status"></p>
    </main>
    <script type="application/json" id="data">{!! json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
    <script src="analyst/home.js?v={{ filemtime(public_path('analyst/home.js')) }}"></script>
  </body>
</html>
