@extends('goodman.layout')

@section('title', '404 — Страница не найдена · Jogos')

@section('content')
    <span class="brand">Ошибка 404</span>
    <h1>Страница не найдена</h1>
    <p class="lead">Запрошенный адрес не существует, был удалён или перемещён.</p>
    <a href="{{ url('/') }}" class="primary">На главную</a>
@endsection
