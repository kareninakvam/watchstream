<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Watchstream · Reward desk</title>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @endif
</head>
<body>
<header>
    <nav class="desk-nav">
        @include('brand')
        <span class="mode">Admin</span>
        <a class="admin-link" href="/">Simulator</a>
        @can('access-admin')
            <form method="post" action="{{ route('admin.logout') }}">
                @csrf
                <button>Sign out</button>
            </form>
        @endcan
    </nav>
</header>
<main class="desk">
    @if ($errors->any())
        <p role="alert" class="flash bad">{{ $errors->first() }}</p>
    @elseif (session('success'))
        <p role="status" class="flash">{{ session('success') }}</p>
    @endif
    @yield('content')
</main>
</body>
</html>
