<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }}</title>
    <link rel="stylesheet" href="/app.css?v={{ filemtime(public_path('app.css')) }}">
</head>
<body>
    <header>
        <a class="brand" href="{{ route('chat') }}">Northbeam <span>Coffee</span></a>
        @auth
            <nav>
                @can('staff')
                    <a href="{{ route('refunds') }}" @class(['active' => request()->routeIs('refunds')])>Refunds</a>
                    <a href="{{ route('conversations') }}" @class(['active' => request()->routeIs('conversation*')])>Conversations</a>
                    <a href="{{ route('articles') }}" @class(['active' => request()->routeIs('articles')])>Help articles</a>
                @endcan
            </nav>
            <form method="post" action="{{ route('logout') }}">
                @csrf
                <span>{{ auth()->user()->name }}</span>
                <button class="link">Log out</button>
            </form>
        @endauth
    </header>
    @if (config('app.demo') && ! config('assistant.api_key'))
        <p class="banner">No API key is set, so the assistant follows a few fixed rules instead of a language model.</p>
    @endif
    <main>{{ $slot }}</main>
</body>
</html>
