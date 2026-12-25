<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} - {{ config('app.name') }}</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-800">
    <flux:header container class="border-b border-zinc-200 bg-white">
        <flux:brand :href="route('chat')" name="Northbeam Coffee">
            <flux:icon.coffee class="text-accent" />
        </flux:brand>
        @auth
            @php
                $pages = Gate::allows('staff')
                    ? ['refunds' => 'Refunds', 'conversations' => 'Conversations', 'articles' => 'Help articles']
                    : [];
            @endphp
            <flux:navbar class="max-md:hidden">
                @foreach ($pages as $route => $name)
                    <flux:navbar.item :href="route($route)" :current="request()->routeIs($route.'*')">{{ $name }}</flux:navbar.item>
                @endforeach
            </flux:navbar>
            <flux:spacer />
            <flux:dropdown align="end" class="min-w-0">
                <flux:profile :name="auth()->user()->name" />
                <flux:menu>
                    @foreach ($pages as $route => $name)
                        <flux:menu.item :href="route($route)" class="md:hidden">{{ $name }}</flux:menu.item>
                    @endforeach
                    <form method="post" action="{{ route('logout') }}">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle">Log out</flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        @endauth
    </flux:header>
    <flux:main container role="main" class="max-w-6xl space-y-6">
        @if (isset(app(App\Assistant\Assistant::class)->models()['demo']))
            <flux:callout icon="information-circle" variant="secondary" inline
                heading="No API key is set, so the assistant follows a few fixed rules instead of a language model." />
        @endif
        {{ $slot }}
    </flux:main>
    <flux:toast />
    @fluxScripts
</body>
</html>
