@extends('layouts.app')

@section('title', $title)

@section('sections')
    <section class="tm-section-2 tm-section-mb">
        <h2>{{ $title }}</h2>
        <div class="alert alert-success" role="status">
            <strong>Test proběhl úspěšně.</strong> Server přijal a ověřil hlášení.
            Deník se neuložil a nezapočítá se do výsledků.
        </div>
        <a class="btn btn-primary" href="{{ route('submissionTest', ['import' => 1]) }}#scroll">Vyzkoušet další hlášení</a>
    </section>
@endsection
