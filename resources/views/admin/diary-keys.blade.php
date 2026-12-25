@extends('layouts.app')
@section('title', $title)
@section('sections')
<section class="tm-section-2 my-5 py-4">
    <a href="{{ route('adminDashboard') }}">Zpět do administrace</a>
    <h2>{{ $title }}</h2>
    <p>Každé aplikaci vytvořte vlastní klíč. Umožňuje zjistit otevřená kola a kategorie a odesílat deníky.
        <a href="https://github.com/Podly27/CB-soutez-4RO/blob/main/docs/diary-api.md">Návod pro vývojáře</a></p>
    @php($csrf = Utilities::getCsrfToken())
    <form method="post" action="{{ route('adminDiaryKeyStore') }}" class="mb-4">
        @csrf
        <input type="hidden" name="_csrf" value="{{ $csrf }}">
        <label for="name">Název aplikace</label>
        <div class="input-group">
            <input id="name" class="form-control" name="name" required maxlength="100">
            <button type="submit" class="btn btn-primary">Vytvořit klíč</button>
        </div>
    </form>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>ID</th><th>Aplikace</th><th>Vytvořeno</th><th>Poslední použití</th><th>Stav</th></tr></thead>
            <tbody>
            @forelse ($keys as $key)
                <tr>
                    <td>{{ $key->id }}</td><td>{{ $key->name }}</td>
                    <td>{{ $key->created_at }}</td><td>{{ $key->last_used_at ?? 'Dosud nepoužit' }}</td>
                    <td>
                    @if ($key->revoked_at)
                        Odvolán {{ $key->revoked_at }}
                    @else
                        <form method="post" action="{{ route('adminDiaryKeyRevoke', $key->id) }}">
                            @csrf
                            <input type="hidden" name="_csrf" value="{{ $csrf }}">
                            <button type="submit" class="btn btn-outline-danger" onclick="return confirm('Trvale odvolat klíč č. {{ $key->id }}?')">Odvolat</button>
                        </form>
                    @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">Zatím nemáte žádné klíče.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
