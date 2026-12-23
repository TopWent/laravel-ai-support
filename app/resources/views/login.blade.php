<x-layouts::app>
    <section class="card narrow">
        <h1>Log in</h1>
        <form method="post" action="{{ route('login') }}">
            @csrf
            <label>Email <input type="email" name="email" value="{{ old('email') }}" required autofocus></label>
            <label>Password <input type="password" name="password" required></label>
            @error('email') <p class="error">{{ $message }}</p> @enderror
            <button>Log in</button>
        </form>
        @if (count($demoUsers))
            <h2>Demo accounts</h2>
            @foreach ($demoUsers as $user)
                <form method="post" action="{{ route('login') }}">
                    @csrf
                    <input type="hidden" name="email" value="{{ $user->email }}">
                    <input type="hidden" name="password" value="password">
                    <button class="secondary wide">{{ $user->name }} <small>{{ $user->isStaff() ? 'support team' : 'customer' }}</small></button>
                </form>
            @endforeach
        @endif
    </section>
</x-layouts::app>
