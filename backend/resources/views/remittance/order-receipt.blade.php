<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <title>{{ $receipt['title'] }}</title>
    <style>
        @font-face {
            font-family: Receipt;
            src: url('data:font/ttf;base64,{{ $font }}') format('truetype');
        }
        @page { margin: 52pt 52pt 48pt; }
        body { margin: 0; color: #20212b; font: 11pt Receipt, sans-serif; }
        h1 { margin: 0 0 14pt; font-size: 24pt; font-weight: normal; }
        .header { margin-bottom: 20pt; padding: 15pt 0 16pt; border-top: 3pt solid #584ae9; border-bottom: 1pt solid #dadbea; }
        .status { color: #237459; font-size: 12pt; }
        table { border-collapse: collapse; width: 100%; }
        tr { page-break-inside: avoid; }
        th, td { padding: 10pt 0; border-bottom: 1pt solid #e2e3ec; vertical-align: top; }
        th { color: #505367; width: 35%; text-align: left; font-weight: normal; }
        td { text-align: right; }
        .issuer { color: #505367; margin: 23pt 0 0; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $receipt['title'] }}</h1>
        <div class="status">{{ $receipt['status'] }}</div>
    </div>
    <table>
        @foreach ($receipt['fields'] as $label => $value)
            <tr><th scope="row">{{ $label }}</th><td>{{ $value }}</td></tr>
        @endforeach
    </table>
    <p class="issuer">出具方　筷子闪汇</p>
</body>
</html>
