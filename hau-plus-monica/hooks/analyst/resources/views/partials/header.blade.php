{{-- 분석 단말의 왼쪽 메뉴. 관계도 화면은 Vue 없이 뜨므로 거기서는 자체 찾기 칸을 쓴다. --}}
@php
  $here = Route::currentRouteName() ?? '';
  $items = [
    ['관계도', route('dashboard.index'), $here === 'dashboard.index', 'M12 12 4.5 6M12 12l7-5M12 12l4 7M12 14.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM4 7a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM20 8a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM16.500 21a1.500 1.500 0 1 0 0-3 1.500 1.500 0 0 0 0 3z'],
    ['인물', route('people.index'), Str::startsWith($here, 'people.'), 'M3 7V3h4M17 3h4v4M21 17v4h-4M7 21H3v-4M12 12a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM6.500 18c.8-2.600 2.900-3.800 5.500-3.800s4.700 1.200 5.500 3.800'],
    ['알림·할 일', route('dashboard.classic'), $here === 'dashboard.classic', 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3.500 2.500'],
    ['일지', route('journal.index'), Str::startsWith($here, 'journal.'), 'M5 3h11l3 3v15H5zM8.500 9h7M8.500 13h7M8.500 17h4'],
    ['설정', route('settings.index'), Str::startsWith($here, 'settings.'), 'M4 7h9M17 7h3M4 17h3M11 17h9M15 9.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5zM9 19.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5z'],
  ];
@endphp
<header class="an-top">
  <a href="{{ route('dashboard.index') }}" class="an-logo">
    <svg width="34" height="34" viewBox="0 0 34 34" aria-hidden="true"><g class="spin"><path d="M17 17V2a15 15 0 0 1 13 7.500z"/></g><circle cx="17" cy="17" r="15"/><circle cx="17" cy="17" r="7"/><path d="M17 0v5M17 29v5M0 17h5M29 17h5"/></svg>
    Monica
  </a>
  <div class="an-clock" aria-hidden="true"><b data-clock>&nbsp;</b><span data-date>&nbsp;</span></div>
  @if (empty($standalone))
    <div class="an-find header-search">
      <contact-search placeholder="이름으로 찾기" form-name-order="{{ App\Helpers\FormHelper::getNameOrderForForms(auth()->user()) }}"></contact-search>
    </div>
  @else
    <form class="an-find" id="find"><input id="find-text" aria-label="관계도에서 이름 찾기" placeholder="이름으로 찾기" autocomplete="off"></form>
  @endif
  <nav class="an-nav" aria-label="주 메뉴">
    @foreach ($items as [$name, $url, $on, $icon])
      <a href="{{ $url }}" @if ($on) class="on" aria-current="page" @endif><svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icon }}"/></svg><span>{{ $name }}</span></a>
    @endforeach
  </nav>
  <div class="an-tools">
    <a href="{{ route('people.create') }}" class="an-add">인물 추가</a>
    <button type="button" data-motion>움직임 끄기</button>
    <a href="logout" class="an-out" data-cy="header-link-logout">로그아웃</a>
  </div>
</header>
