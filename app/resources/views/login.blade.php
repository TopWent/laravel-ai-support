<x-layouts::app title="Log in">
    <flux:card class="mx-auto max-w-sm space-y-6">
        <flux:heading size="lg" level="1">Log in</flux:heading>
        <form method="post" action="{{ route('login') }}" class="space-y-6">
            @csrf
            <flux:input type="email" name="email" label="Email" :value="old('email')" autocomplete="username" required autofocus />
            <flux:input type="password" name="password" label="Password" autocomplete="current-password" required />
            <flux:button type="submit" variant="primary" class="w-full">Log in</flux:button>
        </form>
        @if (count($demoUsers))
            <flux:separator text="Demo accounts" />
            <div class="space-y-2">
                @foreach ($demoUsers as $user)
                    <form method="post" action="{{ route('login') }}">
                        @csrf
                        <input type="hidden" name="email" value="{{ $user->email }}">
                        <input type="hidden" name="password" value="password">
                        <flux:button type="submit" class="w-full">
                            {{ $user->name }} <flux:badge size="sm">{{ $user->isStaff() ? 'support team' : 'customer' }}</flux:badge>
                        </flux:button>
                    </form>
                @endforeach
            </div>
        @endif
    </flux:card>
</x-layouts::app>
