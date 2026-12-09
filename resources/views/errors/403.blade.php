@extends('goodman.layout')

@section('title', '403 — Доступ запрещён · Jogos')

@section('content')
    <span class="brand">Ошибка 403</span>
    <h1>Доступ запрещён</h1>
    <p class="lead">У вас нет прав для просмотра этой страницы или ресурса.</p>
    <a href="{{ url('/') }}" class="primary">На главную</a>
@endsection
