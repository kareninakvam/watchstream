<?php

namespace App\Http\Controllers;

use App\Actions\Rewards\ResolveRedemption;
use App\Models\Redemption;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        if (! Auth::attempt($credentials + ['is_admin' => true])) {
            return back()->withErrors(['email' => 'Check your administrator credentials.']);
        }
        $request->session()->regenerate();

        return to_route('admin.index');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => 'sometimes|in:all,pending,delivered,cancelled',
            'search' => 'nullable|string|max:100',
        ]);
        $status = $filters['status'] ?? 'pending';
        $search = trim($filters['search'] ?? '');
        $base = Redemption::query();
        if ($search !== '') {
            $base->where(function ($query) use ($search) {
                $query->where('reward_title', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$search}%"));
                if (ctype_digit(ltrim($search, '#'))) {
                    $query->orWhere('id', ltrim($search, '#'));
                }
            });
        }
        $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $claims = $base->with(['user:id,name', 'resolvedBy:id,name'])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderBy('id', $status === 'pending' ? 'asc' : 'desc')->paginate(12)->withQueryString();

        return view('admin', compact('claims', 'counts', 'status', 'search'));
    }

    public function resolve(Request $request, int $id, ResolveRedemption $resolve): RedirectResponse
    {
        $input = $request->validate([
            'status' => 'required|in:delivered,cancelled',
            'reason' => 'required_if:status,cancelled|nullable|string|max:500',
        ]);
        try {
            $claim = $resolve->execute($request->user(), $id, $input['status'], $input['reason'] ?? null);
        } catch (DomainException $error) {
            return back()->withErrors(['status' => $error->getMessage()]);
        }

        $result = $claim->status === 'cancelled' ? "cancelled · {$claim->price} points refunded" : 'marked as delivered';

        return back()->with('success', "Request #{$id} {$result}.");
    }
}
