<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Add Agent | EasyTax')</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @yield('css')

    <style>
        :root {
            --green: #1E9C5D;
            --green-dark: #157a48;
            --green-light: #EDF7F4;
            --slate: #2E3D4E;
            --slate-dark: #1f2a36;
            --slate-muted: rgba(255,255,255,.65);
            --slate-hi: #ffffff;
            --bg: #F8F9FA;
            --surface: #ffffff;
            --text: #333333;
            --text-muted: #7a8799;
            --border: #e8ecf0;
            --sidebar-w: 250px;
            --topbar-h: 72px;
            --radius: 12px;
            --shadow: 0 4px 12px rgba(0,0,0,.04);
        }

        *, *::before, *::after { box-sizing: border-box; }
        html, body {
            margin: 0; padding: 0;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 14px; background: var(--bg); color: var(--text); height: 100%;
        }
        .shell { display: flex; min-height: 100vh; }

        .sidebar {
            width: var(--sidebar-w); background: var(--slate);
            display: flex; flex-direction: column;
            position: fixed; top: 0; left: 0; bottom: 0; z-index: 1000;
            transition: transform .25s ease;
        }
        .sb-brand {
            display: flex; align-items: center; justify-content: center;
            margin: 1.5rem 1.5rem 1rem; padding: 1rem;
            background: var(--surface); border-radius: var(--radius);
            box-shadow: var(--shadow); text-decoration: none;
        }
        .sb-brand img { max-width: 100%; max-height: 56px; object-fit: contain; }
        .sb-nav { flex: 1; padding: 1rem 0; }
        .sb-section {
            padding: 1rem 1.5rem 0.5rem; font-size: 0.7rem; font-weight: 700;
            letter-spacing: 0.05em; text-transform: uppercase; color: var(--slate-muted);
        }
        .sb-item {
            display: flex; align-items: center; gap: 1rem;
            padding: 0.85rem 1.5rem; margin: 0.2rem 0;
            color: var(--slate-muted); text-decoration: none; font-size: 0.92rem; font-weight: 600;
        }
        .sb-item.active {
            background: var(--surface); color: var(--text);
            border-radius: 0 25px 25px 0; margin-right: 1.5rem;
        }
        .sb-item.active .sb-item__icon { color: var(--green); }
        .sb-item__dot {
            width: 8px; height: 8px; background: var(--green);
            border-radius: 50%; margin-left: auto;
        }

        .main { flex: 1; margin-left: var(--sidebar-w); display: flex; flex-direction: column; min-width: 0; }
        .topbar {
            height: var(--topbar-h); background: var(--surface);
            border-bottom: 1px solid var(--border);
            display: flex; align-items: center; justify-content: space-between;
            padding: 0 2rem; position: sticky; top: 0; z-index: 900;
        }
        .topbar__toggle {
            display: none; background: none; border: none;
            padding: .3rem .45rem; cursor: pointer; color: var(--text-muted);
        }
        .user-pill {
            display: flex; align-items: center; background: var(--surface);
            border: 1px solid var(--border); border-radius: 50px;
            padding: 0.3rem 0.3rem 0.3rem 1rem;
        }
        .user-pill__avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: var(--green-light); color: var(--green);
            display: flex; align-items: center; justify-content: center;
            font-weight: 800; margin-right: 0.75rem;
        }
        .user-pill__info { display: flex; flex-direction: column; margin-right: 0.75rem; }
        .user-pill__name { font-size: 0.8rem; font-weight: 800; color: var(--text); line-height: 1.2; }
        .user-pill__role { font-size: 0.65rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; }
        .user-pill__divider { width: 1px; height: 22px; background: var(--border); margin: 0 0.4rem; }
        .user-pill__logout {
            background: none; border: none; color: var(--text-muted);
            width: 36px; height: 36px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center; cursor: pointer;
        }
        .user-pill__logout:hover { background: #FEE2E2; color: #DC2626; }
        .content-body { flex: 1; padding: 2rem; }

        @media (max-width: 991px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main { margin-left: 0; }
            .topbar__toggle { display: flex; }
            .sb-overlay { display: none; position: fixed; inset: 0; background: rgba(46,61,78,.6); z-index: 999; }
            .sb-overlay.open { display: block; }
            .content-body { padding: 1rem; }
        }
    </style>
</head>
<body>
<div class="shell">
    <aside class="sidebar" id="sidebar">
        <a href="{{ route('agent-creator.dashboard') }}" class="sb-brand">
            <img src="{{ asset('assets/images/logo11.png') }}" alt="EasyTax Logo">
        </a>
        <nav class="sb-nav">
            <div class="sb-section">Menu</div>
            <a href="{{ route('agent-creator.dashboard') }}" class="sb-item active">
                <span class="sb-item__icon"><i class="fas fa-user-plus"></i></span>
                Add Agent
                <span class="sb-item__dot"></span>
            </a>
        </nav>
    </aside>

    <div class="sb-overlay" id="sb-overlay"></div>

    <div class="main">
        <header class="topbar">
            <div class="d-flex align-items-center" style="gap: 1rem;">
                <button class="topbar__toggle" id="sb-toggle" type="button">
                    <i class="fas fa-bars fa-lg"></i>
                </button>
                <h5 class="mb-0 font-weight-bold text-dark">Namaste, {{ explode(' ', Auth::user()->name ?? 'User')[0] }}!</h5>
            </div>

            <div class="user-pill">
                <div class="user-pill__avatar">
                    {{ strtoupper(substr(Auth::user()->name ?? 'A', 0, 1)) }}
                </div>
                <div class="user-pill__info">
                    <span class="user-pill__name">{{ Auth::user()->name }}</span>
                    <span class="user-pill__role">Add Agent</span>
                </div>
                <div class="user-pill__divider"></div>
                <form method="POST" action="{{ route('logout') }}" class="m-0">
                    @csrf
                    <button type="submit" class="user-pill__logout" title="Sign out">
                        <i class="fas fa-sign-out-alt"></i>
                    </button>
                </form>
            </div>
        </header>

        <div class="content-body">
            @yield('content')
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.6.4/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function() {
    var sidebar = document.getElementById('sidebar');
    var overlay = document.getElementById('sb-overlay');
    var toggle = document.getElementById('sb-toggle');
    if (toggle) {
        toggle.addEventListener('click', function() {
            sidebar.classList.toggle('open');
            overlay.classList.toggle('open');
        });
    }
    if (overlay) {
        overlay.addEventListener('click', function() {
            sidebar.classList.remove('open');
            overlay.classList.remove('open');
        });
    }
})();
</script>
@yield('js')
</body>
</html>
