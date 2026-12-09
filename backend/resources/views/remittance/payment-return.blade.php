<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>查看付款进度 · 筷子闪汇</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 20px; background: #f2f2f2; color: #222330; font-family: system-ui, sans-serif; }
        main { max-width: 440px; margin: 10vh auto 0; padding: 28px 24px; border-radius: 22px; background: #fff; }
        h1 { margin: 0 0 16px; font-size: 24px; }
        p { line-height: 1.6; }
        a { display: block; margin-top: 24px; padding: 14px; border-radius: 12px; background: #584ae9; color: #fff; text-align: center; text-decoration: none; }
    </style>
</head>
<body>
    <main>
        <h1>查看付款进度</h1>
        <p>请返回筷子闪汇 App 查看订单最新状态。</p>
        @if ($appLink)
            <a id="open-order" href="{{ $appLink }}">返回 App 查看订单</a>
            <script nonce="{{ $nonce }}">
                window.addEventListener('load', () => {
                    setTimeout(() => window.location.assign(document.getElementById('open-order').href), 300);
                }, { once: true });
            </script>
        @endif
    </main>
</body>
</html>
