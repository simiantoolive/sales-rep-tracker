<x-layout title="Sign in">
    @push('head')
        <style>
            .login { max-width: 380px; margin: 48px auto; padding: 24px; }
            .login label { display: block; font-size: 14px; margin: 12px 0 4px; }
            .login input[type=email], .login input[type=password] { width: 100%; font: inherit; padding: 8px 10px; border: 1px solid var(--line); border-radius: 6px; }
            .login button { margin-top: 16px; width: 100%; font: inherit; padding: 9px; border: 0; border-radius: 6px; background: var(--accent); color: #fff; cursor: pointer; }
            .error { color: var(--stop); font-size: 14px; margin-top: 6px; }
        </style>
    @endpush

    <div class="card login">
        <h1 style="margin-top:0">Manager sign in</h1>
        <form method="POST" action="{{ route('login.store') }}">
            @csrf
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
            @error('email')
                <div class="error">{{ $message }}</div>
            @enderror

            <label for="password">Password</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">
            @error('password')
                <div class="error">{{ $message }}</div>
            @enderror

            <label><input type="checkbox" name="remember" value="1"> Remember me</label>
            <button type="submit">Sign in</button>
        </form>
    </div>
</x-layout>
