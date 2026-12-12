{{--
    The page every error answer (403, 404, 419, 429, 500, 503…) is drawn in — Laravel's own error views extend `errors::minimal`.
    Self-contained on purpose (inline styles, no build files): it must still look right when the error is the build or the app itself.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        html, body { height: 100%; margin: 0; }
        body {
            display: flex; align-items: center; justify-content: center; padding: 24px;
            font-family: 'Inter Variable', Inter, 'Segoe UI', 'Helvetica Neue', Arial, system-ui, sans-serif;
            background: #f4f6fb; color: #334155; -webkit-font-smoothing: antialiased;
        }
        .box {
            width: 100%; max-width: 440px; padding: 40px 32px; text-align: center;
            background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
            box-shadow: 0 1px 2px rgb(16 24 40 / .04), 0 12px 24px -8px rgb(16 24 40 / .1);
        }
        .code {
            display: inline-flex; align-items: center; justify-content: center; min-width: 72px; height: 40px; padding: 0 14px;
            border-radius: 999px; background: #e6f6f4; color: #04656f; font-weight: 700; font-size: 15px; letter-spacing: .04em;
            box-shadow: inset 0 0 0 1px rgb(4 122 134 / .25);
        }
        .message { margin: 18px 0 0; font-size: 20px; font-weight: 700; letter-spacing: -.01em; color: #0f172a; line-height: 1.35; }
        .actions { margin-top: 28px; display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
        a {
            display: inline-flex; align-items: center; min-height: 40px; padding: 0 18px; border-radius: 10px;
            font-size: 14px; font-weight: 600; text-decoration: none;
        }
        .primary { background: #2453e0; color: #fff; }
        .primary:hover { background: #1d43c2; }
        .secondary { border: 1px solid #cbd5e1; color: #334155; background: #fff; }
        .secondary:hover { background: #f8fafc; }
        a:focus-visible { outline: 2px solid #f97316; outline-offset: 2px; }
    </style>
</head>
<body>
    <div class="box">
        <div class="code">@yield('code')</div>
        <p class="message">@yield('message')</p>
        <div class="actions">
            <a class="secondary" href="javascript:history.back()">Go back</a>
            <a class="primary" href="{{ url('/') }}">Home</a>
        </div>
    </div>
</body>
</html>
