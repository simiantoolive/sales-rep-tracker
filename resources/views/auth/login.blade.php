<x-layout title="Admin Sign In">
    <div style="max-width: 420px; margin: 4rem auto;">
        <div class="card">
            <h1 style="margin: 0 0 0.35rem; font-size: 1.35rem;">Admin Sign In</h1>
            <p class="muted" style="margin: 0 0 1.25rem;">
                Sign in with an administrator account to access Stop Report and Zone Report.
            </p>

            @if ($errors->any())
                <div class="alert alert-error" role="alert">
                    {{ $errors->first() }}
                </div>
            @endif

            <form method="POST" action="{{ route('login.store') }}">
                @csrf
                <div class="field" style="margin-bottom: 0.9rem;">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                </div>

                <div class="field" style="margin-bottom: 1.15rem;">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" required autocomplete="current-password">
                </div>

                <button type="submit" class="btn btn-primary" style="width: 100%;">Sign In</button>
            </form>
        </div>
    </div>
</x-layout>
