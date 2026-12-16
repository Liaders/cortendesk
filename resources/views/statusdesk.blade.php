<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#101115">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="StatusDesk">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="manifest" href="/statusdesk.webmanifest">
<link rel="apple-touch-icon" sizes="180x180" href="/statusdesk-icons/apple-180.png">
<link rel="icon" type="image/png" sizes="192x192" href="/statusdesk-icons/icon-192.png">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>StatusDesk Web</title>
<link rel="stylesheet" href="/assets/vendor/remixicon/remixicon.css">
<link rel="stylesheet" href="{{ \App\Support\Asset::url('statusdesk.css') }}">
<link rel="stylesheet" href="{{ \App\Support\Asset::url('statusdesk-catalog.css') }}">
<script defer src="{{ \App\Support\Asset::url('statusdesk-catalog.js') }}"></script>
<script defer src="{{ \App\Support\Asset::url('statusdesk.js') }}"></script>
</head>
<body data-account="{{ $operator->id }}">
<div id="startup" aria-hidden="true"></div>
<header>
<button id="brand" aria-label="StatusDesk Web"><img src="/statusdesk-web.png" alt="StatusDesk Web" width="140" height="43"></button>
<div id="tabs"></div><button id="windows" aria-label="Окна"><i class="ri-window-2-line"></i><b></b></button>
<a class="avatar" href="/account" title="{{ $operator->displayName() }}">{{ mb_strtoupper(mb_substr($operator->displayName(),0,1)) }}</a>
</header>
<div id="home">
<aside>
<a href="/account" class="user"><span class="avatar">{{ mb_strtoupper(mb_substr($operator->displayName(),0,1)) }}</span><strong>{{ $operator->displayName() }}</strong></a>
<div class="server"><span id="health">Загрузка…</span><small>{{ request()->getHost() }}</small></div>
<nav id="nav"></nav>
<a href="/account"><i class="ri-settings-3-line"></i>Настройки</a>
<form action="{{ route('logout') }}" method="post">@csrf<button><i class="ri-logout-box-line"></i>Выйти</button></form>
</aside>
<main>
<form id="connect"><h2>Подключение к устройству</h2>
<label><i class="ri-computer-line"></i><input aria-label="ID устройства" placeholder="Введите ID устройства" maxlength="100" required autocomplete="off"></label>
<button class="orange" aria-label="Подключиться"><span>Подключиться</span><i class="ri-arrow-right-line"></i></button></form>
<section><h1 id="title"></h1><span id="count"></span>
<label><i class="ri-search-line"></i><input type="search" id="search" placeholder="Поиск устройств" aria-label="Поиск"></label>
<button id="refresh" title="Обновить"><i class="ri-refresh-line"></i></button>
<button id="layout" title="Изменить вид"><i class="ri-list-check"></i></button></section>
<div id="filter"></div><div id="grid"></div><button id="more" hidden>Показать ещё</button>
</main><nav id="bottom"></nav>
</div>
<div id="sessions"></div>
<dialog id="menu"></dialog>
<dialog id="editor" class="sd-dialog"></dialog>
<dialog id="work-picker"></dialog>
<dialog id="auth"><form id="verify">
<h2>Подтвердите личность</h2>
<input type="password" placeholder="Пароль учётной записи" autocomplete="current-password">
<label><input type="checkbox">Запомнить до конца дня</label>
<p role="alert"></p>
<button class="orange">Подтвердить</button>
<button type="button" id="sso">Войти через SSO</button>
<button type="button" id="cancel">Отмена</button>
</form></dialog>
<div id="toast" role="status" hidden></div>
</body></html>
