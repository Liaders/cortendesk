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
<link rel="icon" type="image/svg+xml" href="{{ \App\Support\Asset::url('assets/images/cortendesk-sm.svg') }}">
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
<button id="brand" aria-label="StatusDesk Web"><img src="/statusdesk-web.svg" alt="StatusDesk Web" width="132" height="41"></button>
<div id="tabs"></div><button id="windows" aria-label="Окна"><i class="ri-window-2-line"></i><b></b></button>
<button id="account-menu" title="Меню профиля" aria-label="Меню профиля"><i class="ri-account-circle-line"></i></button>
</header>
<div id="home">
<aside id="sidebar">
<div id="side-brand"><img src="/statusdesk-web.svg" alt="StatusDesk Web"><img src="/statusdesk-icons/desktop.png" alt="StatusDesk"></div>
<nav id="nav" aria-label="Разделы"></nav>
<button id="customize" title="Настроить вкладки" aria-label="Настроить вкладки"><i class="ri-equalizer-line"></i><span>Настроить вкладки</span></button>
<button id="collapse"></button>
<form hidden action="{{ route('logout') }}" method="post">@csrf</form>
</aside>
<main>
<form id="connect">
<label><span>Удалённый ID</span><input aria-label="ID устройства" placeholder="Введите ID устройства" maxlength="100" required autocomplete="off"></label>
<button type="button" id="clear-id" aria-label="Очистить ID"><i class="ri-close-line"></i></button>
<button class="orange" aria-label="Подключиться"><span>Подключиться</span><i class="ri-arrow-right-line"></i></button>
<button type="button" id="profile"><span class="avatar">{{ mb_strtoupper(mb_substr($operator->displayName(),0,1)) }}</span>
<span>{{ $operator->displayName() }}<small>{{ request()->getHost() }}</small></span><i class="ri-arrow-down-s-line"></i></button>
</form>
<section id="tools">
<h1 id="title"></h1><span id="count"></span>
<button id="toggle-search" aria-label="Поиск устройств" aria-expanded="false"><i class="ri-search-line"></i></button>
<button id="refresh" title="Обновить" aria-label="Обновить"><i class="ri-refresh-line"></i></button>
<label id="device-search"><i class="ri-search-line"></i><input type="search" id="search" placeholder="Поиск устройств" aria-label="Поиск устройств"></label>
<button id="list-view" title="Списком" aria-label="Списком"><i class="ri-list-check"></i></button>
<button id="grid-view" title="Карточками" aria-label="Карточками"><i class="ri-layout-grid-line"></i></button>
</section>
<div id="directory">
<label><i class="ri-search-line"></i><input type="search" id="find-group" aria-label="Поиск организаций"></label>
<div id="entries"></div>
</div>
<div id="results"><button id="switch-book" hidden><span></span><i class="ri-arrow-down-s-line"></i></button><button id="back-group"><i class="ri-arrow-left-line"></i><span></span></button><div id="grid"></div><button id="more" hidden>Показать ещё</button></div>
<div id="directory-resize" class="resize-panel" role="separator" aria-controls="directory" aria-label="Ширина списка" aria-orientation="vertical" tabindex="0" title="Перетащите границу или дважды щёлкните для сброса"></div>
</main>
<footer><span id="health">Загрузка…</span><span id="summary"></span></footer>
<nav id="bottom" aria-label="Приложение">
<button id="connection"><i class="ri-computer-line"></i>Подключение</button>
<button id="switch-session"><i class="ri-window-2-line"></i>Сеансы<b hidden></b></button>
<button id="settings"><i class="ri-settings-3-line"></i>Настройки</button>
</nav>
</div>
<dialog id="preferences" aria-labelledby="pref-title">
<h2 id="pref-title">Настроить вкладки</h2>
<p>Отметьте нужные вкладки. Чтобы изменить порядок, перетащите строку за значок слева или используйте стрелки.</p>
<div id="order"></div>
<form method="dialog"><button value="cancel">Отмена</button><button class="orange" value="save">Сохранить</button></form>
</dialog>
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
