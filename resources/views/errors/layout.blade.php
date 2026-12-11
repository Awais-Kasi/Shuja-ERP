<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @hasSection('refresh')
        <meta http-equiv="refresh" content="@yield('refresh')">
    @endif
    <title>@yield('title') — Shuja ERP</title>
    {{-- Self-contained on purpose (no Vite assets): these pages must still show
         while the app is down for an update or its build is being replaced. --}}
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px; color: #0f172a; background: linear-gradient(135deg, #eef2ff, #faf5ff);
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
        }
        .card {
            width: 100%; max-width: 440px; padding: 32px 28px; text-align: center; background: #fff;
            border-radius: 24px; box-shadow: 0 30px 80px -30px rgba(49, 46, 129, .45);
        }
        .icon {
            width: 64px; height: 64px; margin: 0 auto 16px; border-radius: 18px; font-size: 30px;
            display: flex; align-items: center; justify-content: center;
            background: linear-gradient(135deg, #e0e7ff, #f3e8ff);
        }
        h1 { margin: 0 0 10px; font-size: 24px; }
        p { margin: 0 0 24px; font-size: 16px; line-height: 1.65; color: #475569; }
        .btns { display: flex; flex-direction: column; gap: 10px; }
        .btn {
            display: block; padding: 14px 18px; border: 0; border-radius: 14px; cursor: pointer;
            font: inherit; font-size: 16px; font-weight: 600; text-decoration: none;
        }
        .primary { color: #fff; background: linear-gradient(90deg, #4f46e5, #7c3aed); }
        .ghost { color: #334155; background: #f1f5f9; }
        .code { margin-top: 20px; font-size: 12px; color: #94a3b8; }
    </style>
</head>
<body>
    <main class="card">
        <div class="icon" aria-hidden="true">@yield('icon')</div>
        <h1>@yield('title')</h1>
        <p>@yield('message')</p>
        <div class="btns">
            @hasSection('back')
                {{-- Inside the in-app pop-up (an iframe) "back" means: reload the screen underneath. --}}
                <button type="button" class="btn ghost"
                    onclick="if (window.top !== window.self) { window.top.location.reload(); } else { history.back(); }">
                    Wapas jayein
                </button>
            @endif
            <a class="btn primary" href="{{ url('/dashboard') }}" target="_top">Ghar (Home) jayein</a>
        </div>
        <div class="code">Shuja ERP · @yield('code')</div>
    </main>
</body>
</html>
