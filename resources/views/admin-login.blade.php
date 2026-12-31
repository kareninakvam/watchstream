@extends('admin-layout')
@section('content')
<form class="login" action="{{ route('admin.login') }}" method="post">
    @csrf
    <img src="/night.webp" alt="">
    <h1>Admin sign in</h1>
    <label>Email<input type="email" name="email" autocomplete="username" required></label>
    <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
    <button class="primary">Sign in</button>
</form>
@endsection
