<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | 4RO</title>
    <style>
        body { margin: 4rem auto; padding: 1rem; max-width: 46rem; font: 1rem/1.6 system-ui, sans-serif; color: #233344; }
        input { width: 100%; padding: 1rem; box-sizing: border-box; margin-bottom: 1rem; }
    </style>
</head>
<body>
    <h1>{{ $title }} č. {{ $id }}</h1>
    <p>Klíč se zobrazí jen jednou. Zkopírujte ho do bezpečného úložiště aplikace.</p>
    <input aria-label="Nový API klíč" readonly value="{{ $token }}" onclick="this.select()">
    <a href="{{ route('adminDiaryKeys') }}">Zpět na seznam klíčů</a>
</body>
</html>
