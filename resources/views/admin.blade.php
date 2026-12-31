@extends('admin-layout')
@section('content')
<div class="desk-hero" style="--desk-image: url(/night.webp)">
    <p>CHANNEL ADMIN</p>
    <h1>Reward requests</h1>
    <span>Signed in as {{ auth()->user()->name }}</span>
</div>
<div class="tools">
    <div class="filters">
        @foreach (['pending', 'delivered', 'cancelled', 'all'] as $filter)
            <a href="{{ route('admin.index', ['status' => $filter, 'search' => $search]) }}"
               @if ($filter === $status) aria-current="page" @endif>
                {{ ucfirst($filter) }} <b>{{ $filter === 'all' ? $counts->sum() : $counts->get($filter, 0) }}</b>
            </a>
        @endforeach
    </div>
    <form class="find" action="{{ route('admin.index') }}">
        <input type="hidden" name="status" value="{{ $status }}">
        <input type="search" aria-label="Search requests" name="search" value="{{ $search }}" placeholder="ID, viewer or reward" maxlength="100">
        <button>Search</button>
    </form>
</div>
<div class="requests">
    @forelse ($claims as $claim)
        <article>
            <div>
                <small>#{{ $claim->id }} · {{ $claim->created_at->format('M j, Y · H:i') }} UTC</small>
                <h2>{{ $claim->reward_title }}</h2>
                <span>{{ $claim->user->name }} · Viewer #{{ $claim->user_id }}</span>
            </div>
            <b class="cost">{{ $claim->price }} pts</b>
            <span class="state {{ $claim->status }}">{{ ucfirst($claim->status) }}</span>
            @if ($claim->status === 'pending')
                <div class="choices">
                    <button class="reverse" data-open="cancel-{{ $claim->id }}">Cancel &amp; refund</button>
                    <button class="primary" data-open="deliver-{{ $claim->id }}">Mark delivered</button>
                </div>
                @foreach (['deliver' => 'delivered', 'cancel' => 'cancelled'] as $action => $outcome)
                    <dialog id="{{ $action }}-{{ $claim->id }}" aria-label="Resolve request #{{ $claim->id }}">
                        <form action="{{ route('admin.resolve', $claim->id) }}" method="post">
                            @csrf
                            <input type="hidden" name="status" value="{{ $outcome }}">
                            <h2>#{{ $claim->id }} · {{ $claim->reward_title }}</h2>
                            <p>{{ $claim->reward_description }} {{ $claim->reward_conditions }}</p>
                            @if ($action === 'cancel')
                                <p>Return {{ $claim->price }} points to viewer #{{ $claim->user_id }} and restore one unit to stock. This is final.</p>
                                <label>Reason for cancellation<textarea required maxlength="500" rows="3" name="reason"></textarea></label>
                            @else
                                <p>Confirm that viewer #{{ $claim->user_id }} already received this reward. This action is final and does not send the item.</p>
                            @endif
                            <div class="choices">
                                <button type="button" data-close>Go back</button>
                                <button class="{{ $action === 'cancel' ? 'reverse' : 'primary' }}">{{ $action === 'cancel' ? 'Confirm refund' : 'Confirm delivery' }}</button>
                            </div>
                        </form>
                    </dialog>
                @endforeach
            @else
                <div class="audit">
                    @if ($claim->status === 'cancelled')
                        <b>+{{ $claim->price }} pts refunded</b>
                        <p>{{ $claim->cancellation_reason }}</p>
                    @endif
                    <small>{{ $claim->resolvedBy?->name }} · {{ $claim->resolved_at?->format('M j, Y · H:i') }} UTC</small>
                </div>
            @endif
        </article>
    @empty
        <p class="empty">No requests in this view. <a href="{{ route('admin.index', ['status' => 'all']) }}">View all requests</a></p>
    @endforelse
</div>
@if ($claims->currentPage() > 1 || $claims->hasMorePages())
    <div class="pages">
        @if ($claims->previousPageUrl()) <a href="{{ $claims->previousPageUrl() }}">← Previous</a> @endif
        @if ($claims->nextPageUrl()) <a href="{{ $claims->nextPageUrl() }}">Next →</a> @endif
    </div>
@endif
@endsection
