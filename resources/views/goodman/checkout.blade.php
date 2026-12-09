<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · Jogos</title>
    <style>
        :root { color-scheme: light; color: #17272a; background: #f2f6f4; font: 100%/1.55 system-ui, sans-serif; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: clamp(1rem, 8vw, 5rem) 1rem; }
        main { max-width: 39rem; margin: auto; padding: clamp(1.25rem, 5vw, 3.5rem); background: #fff;
               border: 1px solid #d5e1dc; border-radius: 1.25rem; }
        h1 { margin: 0 0 1.25rem; font-size: clamp(1.7rem, 6vw, 2.65rem); line-height: 1.12; overflow-wrap: anywhere; }
        p { margin: 0 0 1.25rem; overflow-wrap: anywhere; }
        dl { margin: 1.5rem 0; display: grid; grid-template-columns: auto 1fr; column-gap: 1.1rem; row-gap: .35rem; }
        dt { color: #47706a; }
        dd { margin: 0; font-weight: 650; }
        a { color: #175e55; }
        .terms { display: block; margin-bottom: 1.4rem; }
        .actions { display: flex; flex-wrap: wrap; gap: .65rem 1rem; align-items: center; }
        button, .primary { font: inherit; font-weight: 650; color: #fff; background: #14584f;
                           border: 0; border-radius: .6rem; padding: .7rem 1.1rem; text-decoration: none; cursor: pointer; }
        button:hover, .primary:hover { background: #0e463e; }
        nav { display: flex; flex-wrap: wrap; gap: .35rem .8rem; margin: .5rem 0 1rem; }
        summary { cursor: pointer; }
        :focus-visible { outline: 3px solid #aa5b21; outline-offset: .2rem; }
    </style>
</head>
<body><main>
    @if ($languages !== [])
        <details>
            <summary>{{ $languageLabel }}</summary>
            <nav aria-label="{{ $languageLabel }}">
                @foreach ($languages as $code => $language)
                    <a href="{{ $language['url'] }}" lang="{{ $code }}" hreflang="{{ $code }}" @if ($code === $locale) aria-current="true" @endif>{{ $language['name'] }}</a>
                @endforeach
            </nav>
        </details>
    @endif
    <h1>{{ $title }}</h1>
    {!! $content !!}
</main></body>
</html>
